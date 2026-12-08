// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

import {POTVMSRegistry} from "./POTVMSRegistry.sol";
import {RegistryClient} from "./base/RegistryClient.sol";

/**
 * @title PropertyAnchor
 * @author POTVMS
 * @notice Anchors properties, their council endorsement and their management
 *         (docs/CHAIN-ARCHITECTURE.md §5.2). The on-chain equivalent of the property register's
 *         endorsement status in POTVMS.md §5.3.
 *
 * @dev A property is identified by its stable key `keccak256("potvms:property:" ‖ id)` and carries a
 *      salted content commitment (`keccak256` of its RCS-1 `property` record). A legitimate edit
 *      re-commits under the same key with {recommit}, so endorsements and tenancies stay attached
 *      and the history lives in the event log. Nothing is ever deleted.
 *
 *      `standHash` is an opaque, DETERMINISTIC 32-byte stand identifier, so that duplicate stands are
 *      rejected on chain (§2 C4: `keccak256("potvms:stand:" ‖ normalised stand number)`). The contract
 *      never sees the stand number. Stand numbers are low-entropy and public, so a plain hash can be
 *      reversed by dictionary, which turns a property key into a location, and it lets any landlord
 *      pre-register another landlord's stand. A KEYED hash that only POTVMS can compute
 *      (`keccak256("potvms:stand:" ‖ HMAC(server key, normalised stand))`) keeps on-chain duplicate
 *      detection and removes both; it must then be re-committed if the key is rotated.
 *
 *      Rules mirrored from the PHP `PropertyService`:
 *      - a stand number can be corrected until the property is endorsed, then it is locked;
 *      - changing the address or city of an endorsed property resets its endorsement (the caller
 *        says so with `resetEndorsement`, because the chain sees only hashes);
 *      - the endorsement survives a management transfer.
 *      On chain, once a property is endorsed only the admin (the system signer, applying the PHP
 *      rules above) may re-commit it: a manager cannot re-word an address the council vouched for.
 *
 *      The council's endorsement pins exactly what it reviewed: {endorseProperty} takes the stand
 *      hash and content commitment the council was shown, and reverts if the manager re-committed
 *      in between. Admin powers here are visible, never silent: {recommit} (announced by
 *      {PropertyRecommitted}), {transferManagement}, and {importProperty} until the registry seals
 *      imports (`POTVMSRegistry.sealImports`).
 */
contract PropertyAnchor is RegistryClient {
    /// @notice One anchored property.
    /// @param standHash Unsalted stand hash (unique across all properties).
    /// @param contentHash Current salted content commitment.
    /// @param manager Current managing landlord address (zero for an imported property with no wallet).
    /// @param anchoredAt Block time of the anchor or import.
    /// @param imported True when brought on chain by {importProperty} (pre-chain history).
    /// @param endorsedBy The council address that endorsed it (zero for an imported endorsement).
    /// @param endorsedAt Block time of the endorsement; zero when not endorsed.
    struct Property {
        bytes32 standHash;
        bytes32 contentHash;
        address manager;
        uint64 anchoredAt;
        bool imported;
        address endorsedBy;
        uint64 endorsedAt;
    }

    mapping(bytes32 propertyKey => Property property) private _properties;
    mapping(bytes32 standHash => bytes32 propertyKey) private _propertyOfStand;

    /// @notice A landlord anchored a new property and became its manager.
    /// @param key The property key.
    /// @param standHash The stand hash.
    /// @param contentHash The content commitment.
    /// @param manager The landlord that anchored it.
    event PropertyAnchored(bytes32 indexed key, bytes32 indexed standHash, bytes32 contentHash, address indexed manager);

    /// @notice A council endorsed a property.
    /// @param key The property key.
    /// @param council The endorsing council address.
    /// @param contentHash The content commitment the council endorsed.
    event PropertyEndorsed(bytes32 indexed key, address indexed council, bytes32 contentHash);

    /// @notice Management of a property moved to another landlord. History is the event log.
    /// @param key The property key.
    /// @param previousManager The former manager (zero for an unmanaged imported property).
    /// @param newManager The new manager.
    event ManagementTransferred(bytes32 indexed key, address indexed previousManager, address indexed newManager);

    /// @notice A property's commitment (and possibly its stand hash) changed under the same key.
    /// @param key The property key.
    /// @param previousContentHash The commitment replaced.
    /// @param contentHash The new commitment.
    /// @param previousStandHash The stand hash replaced (equal to `standHash` if unchanged).
    /// @param standHash The stand hash now registered.
    /// @param endorsementReset True if the edit returned the property to "not endorsed".
    event PropertyRecommitted(
        bytes32 indexed key,
        bytes32 previousContentHash,
        bytes32 contentHash,
        bytes32 previousStandHash,
        bytes32 standHash,
        bool endorsementReset
    );

    /// @notice The admin imported a pre-chain property (not a landlord attestation).
    /// @param key The property key.
    /// @param standHash The stand hash.
    /// @param contentHash The content commitment.
    /// @param manager The managing landlord address, or zero if its landlord holds no wallet.
    /// @param endorsed True if it was already endorsed off chain.
    event PropertyImported(
        bytes32 indexed key, bytes32 indexed standHash, bytes32 contentHash, address indexed manager, bool endorsed
    );

    /// @notice The property key is already anchored.
    /// @param key The property key.
    error PropertyExists(bytes32 key);

    /// @notice No property is anchored under this key.
    /// @param key The property key.
    error PropertyNotFound(bytes32 key);

    /// @notice The stand is already registered to a property.
    /// @param standHash The stand hash.
    /// @param propertyKey The property holding it.
    error StandAlreadyRegistered(bytes32 standHash, bytes32 propertyKey);

    /// @notice The stand of an endorsed property cannot change: the endorsement vouches for it.
    /// @param key The property key.
    error StandLocked(bytes32 key);

    /// @notice The caller is not the property's current manager (with the LANDLORD role) nor the admin.
    /// @param key The property key.
    /// @param caller The caller.
    error NotManager(bytes32 key, address caller);

    /// @notice The property is already endorsed.
    /// @param key The property key.
    error AlreadyEndorsed(bytes32 key);

    /// @notice The address cannot manage properties (it lacks the LANDLORD role, or already manages this one).
    /// @param manager The rejected address.
    error InvalidManager(address manager);

    /// @notice An endorsed property can only be re-committed by the admin.
    /// @param key The property key.
    error EndorsedPropertyLocked(bytes32 key);

    /// @notice The property on chain is not the one the council reviewed (it was re-committed since).
    /// @param key The property key.
    /// @param standHash The stand hash on chain.
    /// @param contentHash The content commitment on chain.
    error EndorsementMismatch(bytes32 key, bytes32 standHash, bytes32 contentHash);

    /// @notice Binds the contract to the registry.
    /// @param registry_ The deployed {POTVMSRegistry}.
    constructor(POTVMSRegistry registry_) RegistryClient(registry_) {}

    // ------------------------------------------------------------------ writes

    /**
     * @notice Anchors a new property; the calling LANDLORD becomes its manager. Blocked while paused.
     * @param key The property key.
     * @param standHash The unsalted stand hash; it must not be registered already.
     * @param contentHash The salted content commitment.
     */
    function anchorProperty(bytes32 key, bytes32 standHash, bytes32 contentHash)
        external
        whenNotPaused
        onlyRole(POTVMSRegistry.Role.LANDLORD)
    {
        _requireNonZero(key);
        _requireNonZero(standHash);
        _requireNonZero(contentHash);
        _requireNew(key, standHash);

        Property storage p = _properties[key];
        p.standHash = standHash;
        p.contentHash = contentHash;
        p.manager = msg.sender;
        p.anchoredAt = uint64(block.timestamp);
        _propertyOfStand[standHash] = key;

        emit PropertyAnchored(key, standHash, contentHash, msg.sender);
    }

    /**
     * @notice Endorses a property. COUNCIL only; blocked while paused. The council pins the stand hash
     *         and content commitment it reviewed, so a re-commit between its review and its
     *         transaction makes the endorsement revert instead of vouching for unseen content.
     * @param key The property key; it must exist and not be endorsed.
     * @param expectedStandHash The stand hash the council reviewed (computed by POTVMS from the register).
     * @param expectedContentHash The content commitment the council reviewed.
     */
    function endorseProperty(bytes32 key, bytes32 expectedStandHash, bytes32 expectedContentHash)
        external
        whenNotPaused
        onlyRole(POTVMSRegistry.Role.COUNCIL)
    {
        Property storage p = _existing(key);
        if (p.endorsedAt != 0) revert AlreadyEndorsed(key);
        if (p.standHash != expectedStandHash || p.contentHash != expectedContentHash) {
            revert EndorsementMismatch(key, p.standHash, p.contentHash);
        }
        p.endorsedAt = uint64(block.timestamp);
        p.endorsedBy = msg.sender;
        emit PropertyEndorsed(key, msg.sender, p.contentHash);
    }

    /**
     * @notice Moves management to another LANDLORD. Current manager or admin; blocked while paused.
     *         The endorsement is kept: it concerns the stand, not the manager.
     * @param key The property key.
     * @param newManager The new manager; it must hold the LANDLORD role and differ from the current one.
     */
    function transferManagement(bytes32 key, address newManager) external whenNotPaused {
        Property storage p = _existing(key);
        if (!registry.isAdmin(msg.sender) && !_isManager(p, msg.sender)) revert NotManager(key, msg.sender);
        if (newManager == p.manager || registry.roleOf(newManager) != POTVMSRegistry.Role.LANDLORD) {
            revert InvalidManager(newManager);
        }
        address previous = p.manager;
        p.manager = newManager;
        emit ManagementTransferred(key, previous, newManager);
    }

    /**
     * @notice Re-commits a property's content after a legitimate edit. Blocked while paused.
     * @dev The manager may re-commit only while the property is not endorsed. The admin may always
     *      re-commit and states whether the edit resets the endorsement (PHP: an address or city
     *      change does, a locality or property-type change does not). A stand change is allowed only
     *      while the property is not endorsed, and the new stand must be free.
     * @param key The property key.
     * @param standHash The stand hash after the edit (pass the current one to keep it).
     * @param contentHash The new content commitment.
     * @param resetEndorsement True to return an endorsed property to "not endorsed".
     */
    function recommit(bytes32 key, bytes32 standHash, bytes32 contentHash, bool resetEndorsement)
        external
        whenNotPaused
    {
        Property storage p = _existing(key);
        _requireNonZero(standHash);
        _requireNonZero(contentHash);
        bool endorsed = p.endorsedAt != 0;
        if (!registry.isAdmin(msg.sender)) {
            if (!_isManager(p, msg.sender)) revert NotManager(key, msg.sender);
            if (endorsed) revert EndorsedPropertyLocked(key);
        }

        bytes32 previousStand = p.standHash;
        if (standHash != previousStand) {
            if (endorsed) revert StandLocked(key);
            bytes32 holder = _propertyOfStand[standHash];
            if (holder != bytes32(0)) revert StandAlreadyRegistered(standHash, holder);
            delete _propertyOfStand[previousStand];
            _propertyOfStand[standHash] = key;
            p.standHash = standHash;
        }

        bool reset = endorsed && resetEndorsement;
        if (reset) {
            p.endorsedAt = 0;
            p.endorsedBy = address(0);
        }

        bytes32 previousContent = p.contentHash;
        p.contentHash = contentHash;
        emit PropertyRecommitted(key, previousContent, contentHash, previousStand, standHash, reset);
    }

    /**
     * @notice Imports a pre-chain property (§2 C10). Admin only; blocked while paused and, for good,
     *         once the registry has sealed imports. The record is flagged `imported` (an imported
     *         endorsement has `endorsedBy == address(0)`); stand uniqueness is enforced exactly as
     *         for {anchorProperty}.
     * @param key The property key.
     * @param standHash The unsalted stand hash; it must be free.
     * @param contentHash The salted content commitment.
     * @param manager The managing landlord address, or zero when its landlord holds no wallet.
     * @param endorsed True if the property was endorsed off chain before the chain layer existed.
     */
    function importProperty(bytes32 key, bytes32 standHash, bytes32 contentHash, address manager, bool endorsed)
        external
        whenNotPaused
        whenImportsOpen
        onlyAdmin
    {
        _requireNonZero(key);
        _requireNonZero(standHash);
        _requireNonZero(contentHash);
        _requireNew(key, standHash);
        if (manager != address(0) && registry.roleOf(manager) != POTVMSRegistry.Role.LANDLORD) {
            revert InvalidManager(manager);
        }

        Property storage p = _properties[key];
        p.standHash = standHash;
        p.contentHash = contentHash;
        p.manager = manager;
        p.anchoredAt = uint64(block.timestamp);
        p.imported = true;
        if (endorsed) {
            p.endorsedAt = uint64(block.timestamp);
        }
        _propertyOfStand[standHash] = key;

        emit PropertyImported(key, standHash, contentHash, manager, endorsed);
    }

    // ------------------------------------------------------------------- views

    /// @notice The full record of a property (all zero if unknown).
    /// @param key The property key.
    /// @return The property record.
    function propertyOf(bytes32 key) external view returns (Property memory) {
        return _properties[key];
    }

    /// @notice The property registered for a stand (duplicate detection, §2 C4).
    /// @param standHash The unsalted stand hash.
    /// @return The property key, or zero if the stand is free.
    function propertyOfStand(bytes32 standHash) external view returns (bytes32) {
        return _propertyOfStand[standHash];
    }

    /// @notice Whether a property is anchored under `key`.
    /// @param key The property key.
    /// @return True if it exists.
    function exists(bytes32 key) external view returns (bool) {
        return _properties[key].anchoredAt != 0;
    }

    /// @notice Whether the property is currently endorsed.
    /// @param key The property key.
    /// @return True if endorsed.
    function isEndorsed(bytes32 key) external view returns (bool) {
        return _properties[key].endorsedAt != 0;
    }

    /// @notice The property's current manager (zero if unknown or unmanaged).
    /// @param key The property key.
    /// @return The manager address.
    function managerOf(bytes32 key) external view returns (address) {
        return _properties[key].manager;
    }

    /// @notice Whether `account` is the property's current manager and still holds the LANDLORD role.
    /// @param key The property key.
    /// @param account The address to check.
    /// @return True if `account` may act as the manager.
    function isManager(bytes32 key, address account) external view returns (bool) {
        return _isManager(_properties[key], account);
    }

    // ---------------------------------------------------------------- internal

    /// @notice Loads an existing property or reverts with {PropertyNotFound}.
    /// @param key The property key.
    /// @return p The storage record.
    function _existing(bytes32 key) private view returns (Property storage p) {
        p = _properties[key];
        if (p.anchoredAt == 0) revert PropertyNotFound(key);
    }

    /// @notice Reverts unless `key` is unused and `standHash` is free.
    /// @param key The property key.
    /// @param standHash The stand hash.
    function _requireNew(bytes32 key, bytes32 standHash) private view {
        if (_properties[key].anchoredAt != 0) revert PropertyExists(key);
        bytes32 holder = _propertyOfStand[standHash];
        if (holder != bytes32(0)) revert StandAlreadyRegistered(standHash, holder);
    }

    /// @notice Whether `account` manages `p` and still holds the LANDLORD role.
    /// @param p The property record.
    /// @param account The address to check.
    /// @return True if it may act as manager.
    function _isManager(Property storage p, address account) private view returns (bool) {
        return account != address(0) && p.manager == account
            && registry.roleOf(account) == POTVMSRegistry.Role.LANDLORD;
    }
}
