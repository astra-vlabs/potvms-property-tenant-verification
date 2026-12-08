// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

import {POTVMSRegistry} from "./POTVMSRegistry.sol";
import {PropertyAnchor} from "./PropertyAnchor.sol";
import {RegistryClient} from "./base/RegistryClient.sol";

/**
 * @title TenancyAttestation
 * @author POTVMS
 * @notice The two-sided tenancy handshake, on chain (docs/CHAIN-ARCHITECTURE.md §5.3, POTVMS.md §5.5).
 *
 * WHY THIS CONTRACT MATTERS: THE TWO-PARTY ARGUMENT
 * -------------------------------------------------
 * A landlord acting alone cannot create a residence record here, and neither can a tenant.
 *
 *  - {proposeTenancy} can only be called by the landlord address that currently manages an
 *    endorsed property. The proposal names one tenant address and is NOT a residence record: it
 *    stays PROPOSED and {isActive} is false.
 *  - {confirmTenancy} can only be called by that named tenant address (TC29), and it pins what the
 *    tenant was shown: the tenant passes the digest of the proposal (property, space, tenant,
 *    content commitment and dates, see {proposalDigest}) that POTVMS computed from its own record,
 *    so a proposal made under the same key with other content, dates or property cannot be
 *    confirmed. Only this second, independent signature makes the tenancy ACTIVE, and only an
 *    ACTIVE tenancy can back a certificate in {CertificateRegistry}.
 *  - Neither the landlord nor the tenant can substitute for the other party: the contract checks
 *    `msg.sender`, which only the holder of that key can produce. The two keys are two people only
 *    because POTVMS binds each wallet to one identity-checked account and never binds one person's
 *    wallets to both a landlord and a tenant (an off-chain control the contract cannot see).
 *
 * The affidavit problem in Chapter 1 of the dissertation is precisely that a single party, with a
 * compliant commissioner of oaths, could produce a residence document unilaterally. With this
 * contract that is impossible: a two-party residence record exists only when two different keys,
 * bound by POTVMS to the two parties to the tenancy, have both signed for it. The rule is enforced
 * by code that the POTVMS operators cannot change, rather than by an administrative procedure they
 * run.
 *
 * WHAT THE PLATFORM ADMIN CAN AND CANNOT DO (every power is announced by an event)
 * ------------------------------------------------------------------------------
 *  - Import pre-chain history with {importTenancy}, flagged `imported` and announced by
 *    {TenancyImported}, until the registry seals imports for good (`POTVMSRegistry.sealImports`).
 *    An import never poses as a two-party attestation: {isTwoPartyAttested} is false for it, and
 *    `CertificateRegistry.provenanceOf` reports certificates on it as IMPORTED (§2 C10). Imported
 *    ACTIVE tenancies still take part in the overlap rule.
 *  - End an IMPORTED tenancy (its parties may hold no wallet), and cancel a PROPOSED one.
 *  - It can NOT confirm, create after the seal, renew, extend or re-commit a two-party tenancy:
 *    a renewal ({recommit}) is signed by the property's current manager, as `TenancyService::renew`
 *    is a landlord action, and it can only keep or extend the agreed term of a tenancy that has
 *    not lapsed, so a certificate that reads REVOKED or EXPIRED never becomes valid again.
 *
 * OVERLAP RULE (TC14, now enforced by the contract rather than by application code)
 * -------------------------------------------------------------------------------
 * Overlap is checked per SPACE (§2 C5: the whole property, or one unit), at confirmation, because
 * only a confirmed tenancy occupies a space. At every block, the non-lapsed ACTIVE tenancies of a
 * space have pairwise disjoint date ranges.
 *
 *  - A space is always taken WITHIN ITS PROPERTY: the occupancy list is keyed by
 *    `keccak256(abi.encode(propertyKey, spaceKey))`, so a tenancy on one property can never occupy,
 *    fill or block a space of another property, whatever space key its proposer supplies.
 *  - Dates are the unix time of 00:00 Africa/Harare of a calendar day (§4). Ranges are INCLUSIVE of
 *    both days, like the PHP rule ("a tenancy ending on 31 May overlaps one starting on 31 May"):
 *    a tenancy is active while `startDate <= now < endDate + 1 day`. An `endDate` of 0 is open-ended.
 *  - Each space keeps a list of its ACTIVE tenancy keys. {endTenancy} removes an entry; an entry
 *    whose fixed term has lapsed is pruned lazily by the next scan of that space. A lapsed tenancy
 *    is never compared, so the outcome does not depend on whether it was pruned yet.
 *  - GAS BOUND: the list never holds more than {MAX_OCCUPANCY_PER_SPACE} (16) entries, so one
 *    confirmation scans at most 16. Measured (solc 0.8.24, optimizer 200 runs): each compared
 *    entry adds about 5.4k gas; a confirmation against 15 current or upcoming tenancies costs
 *    193,666 gas in total, and the worst case, a confirmation that prunes 16 lapsed entries,
 *    258,881 gas (the proposal digest and the re-checked preconditions add about 13k gas). A
 *    space that already holds 16 current or upcoming tenancies rejects a 17th with {SpaceFull}
 *    until one ends or lapses.
 *
 * LAPSE AND END (§2 C11). A tenancy past its inclusive end date is lapsed at view time: no
 * transaction or cron job is needed. {endTenancy} is only for an early or explicit end, and stays
 * available while the registry is paused, because ending a tenancy only ever withdraws a claim.
 */
contract TenancyAttestation is RegistryClient {
    /// @notice Stored tenancy states. "Lapsed" is not stored: it is derived from `endDate` at view time.
    enum Status {
        NONE,
        PROPOSED,
        ACTIVE,
        REJECTED,
        ENDED
    }

    /// @notice One tenancy.
    /// @param propertyKey The property key.
    /// @param spaceKey The space key (whole property or one unit), within the property.
    /// @param contentHash Current salted content commitment.
    /// @param landlord The manager that proposed it (for an import: the manager at import time, or zero).
    /// @param startDate First day, 00:00 Africa/Harare.
    /// @param tenant The tenant address (zero for an import whose tenant holds no wallet).
    /// @param endDate Last day (inclusive), 00:00 Africa/Harare; 0 when open-ended.
    /// @param proposedAt Block time of the proposal or import.
    /// @param confirmedAt Block time of the tenant's confirmation (zero for imports).
    /// @param endedAt Block time of {endTenancy}, or the historical end of an ENDED import.
    /// @param status Stored state.
    /// @param endReason Reason code of the end (contracts/REASON-CODES.md).
    /// @param imported True when brought on chain by {importTenancy}.
    struct Tenancy {
        bytes32 propertyKey;
        bytes32 spaceKey;
        bytes32 contentHash;
        address landlord;
        uint64 startDate;
        address tenant;
        uint64 endDate;
        uint64 proposedAt;
        uint64 confirmedAt;
        uint64 endedAt;
        Status status;
        uint8 endReason;
        bool imported;
    }

    /// @notice Arguments of {importTenancy}.
    /// @param key The tenancy key.
    /// @param propertyKey The property key; the property must be anchored.
    /// @param spaceKey The space key.
    /// @param tenant The tenant address, or zero when the tenant holds no wallet.
    /// @param contentHash The salted content commitment.
    /// @param startDate First day, 00:00 Africa/Harare.
    /// @param endDate Last day (inclusive), or 0 when open-ended.
    /// @param endedAt Zero to import an ACTIVE tenancy; otherwise the historical end time of an ENDED one.
    /// @param endReason Zero for ACTIVE; otherwise the reason code of the end.
    struct TenancyImport {
        bytes32 key;
        bytes32 propertyKey;
        bytes32 spaceKey;
        address tenant;
        bytes32 contentHash;
        uint64 startDate;
        uint64 endDate;
        uint64 endedAt;
        uint8 endReason;
    }

    /// @notice Length of a calendar day: the inclusive end date stays active for this long.
    uint256 public constant DAY = 1 days;

    /// @notice Maximum number of non-lapsed ACTIVE tenancies one space can hold (bounds the overlap scan).
    uint256 public constant MAX_OCCUPANCY_PER_SPACE = 16;

    /// @notice Largest accepted end date, so that `endDate + DAY` still fits in 64 bits.
    uint64 public constant MAX_DATE = type(uint64).max - uint64(DAY);

    /// @notice The property contract (manager and endorsement checks).
    PropertyAnchor public immutable properties;

    mapping(bytes32 tenancyKey => Tenancy tenancy) private _tenancies;
    mapping(bytes32 spaceSlot => bytes32[] tenancyKeys) private _occupancy; // slot = keccak(propertyKey, spaceKey)
    mapping(bytes32 tenancyKey => uint256 slot) private _occupancySlot; // index + 1 in its space list; 0 = absent

    /// @notice A landlord proposed a tenancy. It is not a residence record until the tenant confirms.
    /// @param key The tenancy key.
    /// @param propertyKey The property key.
    /// @param spaceKey The space key.
    /// @param landlord The proposing manager.
    /// @param tenant The tenant address that must confirm.
    /// @param contentHash The content commitment.
    /// @param startDate First day.
    /// @param endDate Last day (inclusive), or 0.
    event TenancyProposed(
        bytes32 indexed key,
        bytes32 indexed propertyKey,
        bytes32 indexed spaceKey,
        address landlord,
        address tenant,
        bytes32 contentHash,
        uint64 startDate,
        uint64 endDate
    );

    /// @notice The named tenant confirmed; the tenancy is ACTIVE (the second party has signed).
    /// @param key The tenancy key.
    /// @param tenant The confirming tenant.
    /// @param contentHash The content commitment the tenant confirmed.
    event TenancyConfirmed(bytes32 indexed key, address indexed tenant, bytes32 contentHash);

    /// @notice A proposal was declined by the tenant, withdrawn by the manager or cancelled by the admin.
    /// @param key The tenancy key.
    /// @param by The tenant (declined), the manager (withdrawn) or the admin (cancelled).
    /// @param reasonHash Salted commitment of the free-text reason (zero if none); the text stays off chain.
    event TenancyRejected(bytes32 indexed key, address indexed by, bytes32 reasonHash);

    /// @notice An ACTIVE tenancy was ended explicitly.
    /// @param key The tenancy key.
    /// @param by The tenant, the manager, or the admin (imported tenancies only).
    /// @param reasonCode The end reason code.
    /// @param endedAt Block time of the end.
    event TenancyEnded(bytes32 indexed key, address indexed by, uint8 reasonCode, uint64 endedAt);

    /// @notice The property's current manager renewed an ACTIVE tenancy (its end date kept or extended).
    /// @param key The tenancy key.
    /// @param previousContentHash The commitment replaced.
    /// @param contentHash The new commitment.
    /// @param previousEndDate The end date replaced.
    /// @param endDate The new end date (0 = open-ended).
    event TenancyRecommitted(
        bytes32 indexed key, bytes32 previousContentHash, bytes32 contentHash, uint64 previousEndDate, uint64 endDate
    );

    /// @notice The admin imported a pre-chain tenancy (not a two-party attestation).
    /// @param key The tenancy key.
    /// @param propertyKey The property key.
    /// @param spaceKey The space key.
    /// @param tenant The tenant address, or zero.
    /// @param contentHash The content commitment.
    /// @param startDate First day.
    /// @param endDate Last day (inclusive), or 0.
    /// @param endedAt Zero if imported ACTIVE; otherwise its historical end.
    /// @param endReason Zero if ACTIVE; otherwise the end reason code.
    event TenancyImported(
        bytes32 indexed key,
        bytes32 indexed propertyKey,
        bytes32 indexed spaceKey,
        address tenant,
        bytes32 contentHash,
        uint64 startDate,
        uint64 endDate,
        uint64 endedAt,
        uint8 endReason
    );

    /// @notice The tenancy key is already used.
    /// @param key The tenancy key.
    error TenancyExists(bytes32 key);

    /// @notice The property is not anchored.
    /// @param propertyKey The property key.
    error UnknownProperty(bytes32 propertyKey);

    /// @notice The caller is not the property's current manager.
    /// @param propertyKey The property key.
    /// @param caller The caller.
    error NotPropertyManager(bytes32 propertyKey, address caller);

    /// @notice The property is not endorsed by a council.
    /// @param propertyKey The property key.
    error PropertyNotEndorsed(bytes32 propertyKey);

    /// @notice The address does not hold the TENANT role.
    /// @param tenant The rejected address.
    error InvalidTenant(address tenant);

    /// @notice The dates are invalid: start is zero, or a fixed end precedes the start.
    /// @param startDate The start date given.
    /// @param endDate The end date given.
    error InvalidDateRange(uint64 startDate, uint64 endDate);

    /// @notice The tenancy is not awaiting confirmation.
    /// @param key The tenancy key.
    error TenancyNotProposed(bytes32 key);

    /// @notice The tenancy is not ACTIVE.
    /// @param key The tenancy key.
    error TenancyNotActive(bytes32 key);

    /// @notice The caller is not the tenant named in the proposal (TC29).
    /// @param key The tenancy key.
    /// @param caller The caller.
    error NotTenancyTenant(bytes32 key, address caller);

    /// @notice The caller is not a party allowed to act on this tenancy.
    /// @param key The tenancy key.
    /// @param caller The caller.
    error NotTenancyParty(bytes32 key, address caller);

    /// @notice The proposal on chain is not the one the tenant was shown (other property, space,
    ///         content or dates were proposed under this key).
    /// @param key The tenancy key.
    /// @param digest The digest of the proposal actually on chain.
    error ProposalMismatch(bytes32 key, bytes32 digest);

    /// @notice The landlord that proposed no longer manages the property (management moved, or its
    ///         LANDLORD role was revoked), so its proposal can no longer be confirmed.
    /// @param key The tenancy key.
    /// @param landlord The proposing landlord.
    error ProposerNotManager(bytes32 key, address landlord);

    /// @notice The tenancy's fixed term has already lapsed, so it cannot become or stay a current occupancy.
    /// @param key The tenancy key.
    error TenancyLapsed(bytes32 key);

    /// @notice The dates overlap another ACTIVE tenancy of the same space (TC14).
    /// @param key The tenancy being confirmed, imported or renewed.
    /// @param conflictingKey The ACTIVE tenancy it overlaps.
    error TenancyOverlap(bytes32 key, bytes32 conflictingKey);

    /// @notice The space already holds {MAX_OCCUPANCY_PER_SPACE} current or upcoming tenancies.
    /// @param propertyKey The property key.
    /// @param spaceKey The space key.
    error SpaceFull(bytes32 propertyKey, bytes32 spaceKey);

    /// @notice A reason code is missing or undefined where one is required, or given where none is allowed.
    /// @param reasonCode The rejected code.
    error InvalidReasonCode(uint8 reasonCode);

    /// @notice The historical end time of an ENDED import is in the future.
    /// @param endedAt The rejected end time.
    error InvalidEndTime(uint64 endedAt);

    /// @notice A renewal must keep or extend a fixed end date (open-ended tenancies have nothing to renew).
    /// @param key The tenancy key.
    /// @param currentEndDate The end date on chain.
    /// @param endDate The rejected new end date.
    error InvalidRenewal(bytes32 key, uint64 currentEndDate, uint64 endDate);

    /// @notice Binds the contract to the registry and the property contract.
    /// @param registry_ The deployed {POTVMSRegistry}.
    /// @param properties_ The deployed {PropertyAnchor}, which must use the same registry.
    constructor(POTVMSRegistry registry_, PropertyAnchor properties_) RegistryClient(registry_) {
        if (address(properties_) == address(0)) revert ZeroAddress();
        if (properties_.registry() != registry_) revert RegistryMismatch(address(properties_));
        properties = properties_;
    }

    // ------------------------------------------------------------------ writes

    /**
     * @notice Proposes a tenancy (step one of two). Only the current manager of an endorsed
     *         property; blocked while paused.
     * @param key The tenancy key `keccak256("potvms:tenancy:" ‖ id)`.
     * @param propertyKey The property key.
     * @param spaceKey The space key `keccak256("potvms:space:" ‖ property id ‖ ":" ‖ unit id or "whole")`.
     * @param tenant The tenant address; it must hold the TENANT role.
     * @param contentHash The salted content commitment.
     * @param startDate First day, 00:00 Africa/Harare; non-zero.
     * @param endDate Last day (inclusive), or 0 for open-ended; never before `startDate`.
     */
    function proposeTenancy(
        bytes32 key,
        bytes32 propertyKey,
        bytes32 spaceKey,
        address tenant,
        bytes32 contentHash,
        uint64 startDate,
        uint64 endDate
    ) external whenNotPaused {
        _requireNonZero(key);
        _requireNonZero(spaceKey);
        _requireNonZero(contentHash);
        if (_tenancies[key].status != Status.NONE) revert TenancyExists(key);
        if (!properties.isManager(propertyKey, msg.sender)) revert NotPropertyManager(propertyKey, msg.sender);
        if (!properties.isEndorsed(propertyKey)) revert PropertyNotEndorsed(propertyKey);
        if (registry.roleOf(tenant) != POTVMSRegistry.Role.TENANT) revert InvalidTenant(tenant);
        _checkDates(startDate, endDate);

        Tenancy storage t = _tenancies[key];
        t.propertyKey = propertyKey;
        t.spaceKey = spaceKey;
        t.contentHash = contentHash;
        t.landlord = msg.sender;
        t.tenant = tenant;
        t.startDate = startDate;
        t.endDate = endDate;
        t.proposedAt = uint64(block.timestamp);
        t.status = Status.PROPOSED;

        emit TenancyProposed(key, propertyKey, spaceKey, msg.sender, tenant, contentHash, startDate, endDate);
    }

    /**
     * @notice Confirms a proposed tenancy (step two of two). ONLY the tenant named in the proposal,
     *         still holding the TENANT role (TC29), and only the proposal it was shown: the proposal
     *         must match `expectedDigest`, its proposer must still manage the property and the
     *         property must still be endorsed. Runs the per-space overlap check (TC14) and makes the
     *         tenancy ACTIVE. Blocked while paused.
     * @param key The tenancy key.
     * @param expectedDigest The {proposalDigest} POTVMS computed from its own tenancy record.
     */
    function confirmTenancy(bytes32 key, bytes32 expectedDigest) external whenNotPaused {
        Tenancy storage t = _tenancies[key];
        if (t.status != Status.PROPOSED) revert TenancyNotProposed(key);
        if (msg.sender != t.tenant) revert NotTenancyTenant(key, msg.sender);
        if (registry.roleOf(msg.sender) != POTVMSRegistry.Role.TENANT) {
            revert MissingRole(msg.sender, POTVMSRegistry.Role.TENANT);
        }
        bytes32 digest = _digestOf(t);
        if (digest != expectedDigest) revert ProposalMismatch(key, digest);
        if (!properties.isManager(t.propertyKey, t.landlord)) revert ProposerNotManager(key, t.landlord);
        if (!properties.isEndorsed(t.propertyKey)) revert PropertyNotEndorsed(t.propertyKey);
        if (_lapsed(t)) revert TenancyLapsed(key);

        _occupy(key, t);
        t.status = Status.ACTIVE;
        t.confirmedAt = uint64(block.timestamp);

        emit TenancyConfirmed(key, msg.sender, t.contentHash);
    }

    /**
     * @notice Declines (the named tenant), withdraws (the property's current manager) or cancels
     *         (the admin, e.g. a proposal made by a compromised key) a proposal. Blocked while paused.
     * @param key The tenancy key.
     * @param reasonHash Salted commitment of the free-text reason, or zero; the text stays off chain.
     */
    function rejectTenancy(bytes32 key, bytes32 reasonHash) external whenNotPaused {
        Tenancy storage t = _tenancies[key];
        if (t.status != Status.PROPOSED) revert TenancyNotProposed(key);
        if (
            !_isTenant(t, msg.sender) && !properties.isManager(t.propertyKey, msg.sender)
                && !registry.isAdmin(msg.sender)
        ) {
            revert NotTenancyParty(key, msg.sender);
        }
        t.status = Status.REJECTED;
        emit TenancyRejected(key, msg.sender, reasonHash);
    }

    /**
     * @notice Ends an ACTIVE tenancy early or explicitly. The tenant or the property's current
     *         manager; the admin only for an imported tenancy (its parties may hold no wallet).
     *         Certificates on it read REVOKED from now on (or EXPIRED if they expired first).
     *         Allowed while paused: ending a tenancy only withdraws a claim.
     * @param key The tenancy key.
     * @param reasonCode A defined end reason code (contracts/REASON-CODES.md: 1, 2, 3 or 255).
     */
    function endTenancy(bytes32 key, uint8 reasonCode) external {
        Tenancy storage t = _tenancies[key];
        if (t.status != Status.ACTIVE) revert TenancyNotActive(key);
        if (!_validEndReason(reasonCode)) revert InvalidReasonCode(reasonCode);
        bool allowed = _isTenant(t, msg.sender) || properties.isManager(t.propertyKey, msg.sender)
            || (t.imported && registry.isAdmin(msg.sender));
        if (!allowed) revert NotTenancyParty(key, msg.sender);

        _vacate(key, t);
        t.status = Status.ENDED;
        t.endedAt = uint64(block.timestamp);
        t.endReason = reasonCode;

        emit TenancyEnded(key, msg.sender, reasonCode, uint64(block.timestamp));
    }

    /**
     * @notice Renews an ACTIVE fixed-term tenancy, mirroring `TenancyService::renew`: the property's
     *         current manager keeps or extends the end date (0 converts it to open-ended) and
     *         re-commits the content. A lapsed tenancy cannot be revived, and an end date cannot be
     *         brought forward (an early end is {endTenancy}), so a derived certificate status never
     *         goes back to VALID. The overlap rule is checked again. Blocked while paused.
     * @param key The tenancy key.
     * @param contentHash The new content commitment.
     * @param endDate The end date after the renewal: 0, or not before the current one.
     */
    function recommit(bytes32 key, bytes32 contentHash, uint64 endDate) external whenNotPaused {
        Tenancy storage t = _tenancies[key];
        if (t.status != Status.ACTIVE) revert TenancyNotActive(key);
        if (!properties.isManager(t.propertyKey, msg.sender)) revert NotPropertyManager(t.propertyKey, msg.sender);
        _requireNonZero(contentHash);
        if (_lapsed(t)) revert TenancyLapsed(key);
        uint64 previousEnd = t.endDate;
        if (previousEnd == 0 || (endDate != 0 && endDate < previousEnd)) revert InvalidRenewal(key, previousEnd, endDate);
        _checkDates(t.startDate, endDate);

        bytes32 previousContent = t.contentHash;
        t.contentHash = contentHash;
        t.endDate = endDate;
        _occupy(key, t);

        emit TenancyRecommitted(key, previousContent, contentHash, previousEnd, endDate);
    }

    /**
     * @notice Imports a pre-chain tenancy (§2 C10), ACTIVE or ENDED. Admin only; blocked while paused
     *         and, for good, once the registry has sealed imports. Flagged `imported`; it never poses
     *         as a two-party attestation. An ACTIVE import obeys the same rules as a confirmation: an
     *         endorsed property, not lapsed, no overlap on its space, and it occupies the space
     *         afterwards.
     * @param r The import arguments.
     */
    function importTenancy(TenancyImport calldata r) external whenNotPaused whenImportsOpen onlyAdmin {
        _requireNonZero(r.key);
        _requireNonZero(r.spaceKey);
        _requireNonZero(r.contentHash);
        if (_tenancies[r.key].status != Status.NONE) revert TenancyExists(r.key);
        if (!properties.exists(r.propertyKey)) revert UnknownProperty(r.propertyKey);
        if (r.tenant != address(0) && registry.roleOf(r.tenant) != POTVMSRegistry.Role.TENANT) {
            revert InvalidTenant(r.tenant);
        }
        _checkDates(r.startDate, r.endDate);

        Tenancy storage t = _tenancies[r.key];
        t.propertyKey = r.propertyKey;
        t.spaceKey = r.spaceKey;
        t.contentHash = r.contentHash;
        t.landlord = properties.managerOf(r.propertyKey);
        t.tenant = r.tenant;
        t.startDate = r.startDate;
        t.endDate = r.endDate;
        t.proposedAt = uint64(block.timestamp);
        t.imported = true;

        if (r.endedAt != 0) {
            if (!_validEndReason(r.endReason)) revert InvalidReasonCode(r.endReason);
            if (r.endedAt > block.timestamp) revert InvalidEndTime(r.endedAt);
            t.status = Status.ENDED;
            t.endedAt = r.endedAt;
            t.endReason = r.endReason;
        } else {
            if (r.endReason != 0) revert InvalidReasonCode(r.endReason);
            if (!properties.isEndorsed(r.propertyKey)) revert PropertyNotEndorsed(r.propertyKey);
            if (_lapsed(t)) revert TenancyLapsed(r.key);
            _occupy(r.key, t);
            t.status = Status.ACTIVE;
        }

        emit TenancyImported(
            r.key, r.propertyKey, r.spaceKey, r.tenant, r.contentHash, r.startDate, r.endDate, r.endedAt, r.endReason
        );
    }

    // ------------------------------------------------------------------- views

    /**
     * @notice The digest a tenant confirms (the second argument of {confirmTenancy}):
     *         `keccak256(abi.encode(propertyKey, spaceKey, tenant, contentHash, startDate, endDate))`.
     *         POTVMS computes it from its own tenancy record (every value is one 32-byte ABI word).
     * @param propertyKey The property key.
     * @param spaceKey The space key.
     * @param tenant The tenant address.
     * @param contentHash The salted content commitment.
     * @param startDate First day.
     * @param endDate Last day (inclusive), or 0.
     * @return The proposal digest.
     */
    function proposalDigest(
        bytes32 propertyKey,
        bytes32 spaceKey,
        address tenant,
        bytes32 contentHash,
        uint64 startDate,
        uint64 endDate
    ) public pure returns (bytes32) {
        return keccak256(abi.encode(propertyKey, spaceKey, tenant, contentHash, startDate, endDate));
    }

    /// @notice The {proposalDigest} of the tenancy stored under `key` (zero if unknown).
    /// @param key The tenancy key.
    /// @return The digest of the stored proposal.
    function proposalDigestOf(bytes32 key) external view returns (bytes32) {
        Tenancy storage t = _tenancies[key];
        return t.status == Status.NONE ? bytes32(0) : _digestOf(t);
    }

    /// @notice The full record of a tenancy (all zero if unknown).
    /// @param key The tenancy key.
    /// @return The tenancy record.
    function tenancyOf(bytes32 key) external view returns (Tenancy memory) {
        return _tenancies[key];
    }

    /// @notice The stored state of a tenancy (NONE if unknown). Use {isActive} for "current".
    /// @param key The tenancy key.
    /// @return The stored status.
    function statusOf(bytes32 key) external view returns (Status) {
        return _tenancies[key].status;
    }

    /**
     * @notice Whether the tenancy was attested by both parties on chain: confirmed by its named
     *         tenant and not imported by the admin (§2 C10). This is provenance, not status.
     * @param key The tenancy key.
     * @return True for a two-party attestation.
     */
    function isTwoPartyAttested(bytes32 key) external view returns (bool) {
        Tenancy storage t = _tenancies[key];
        return t.confirmedAt != 0 && !t.imported;
    }

    /**
     * @notice Whether the tenancy is a current residence at this block: ACTIVE, started, and not
     *         past its inclusive end date. A confirmed tenancy that has not started yet is upcoming.
     * @param key The tenancy key.
     * @return True if current.
     */
    function isActive(bytes32 key) external view returns (bool) {
        Tenancy storage t = _tenancies[key];
        return t.status == Status.ACTIVE && block.timestamp >= t.startDate && !_lapsed(t);
    }

    /// @notice The first day of the tenancy (00:00 Africa/Harare; zero if unknown).
    /// @param key The tenancy key.
    /// @return The start date.
    function startDateOf(bytes32 key) external view returns (uint64) {
        return _tenancies[key].startDate;
    }

    /**
     * @notice The instant from which the tenancy no longer counts, for certificate derivation (§2 C11).
     * @dev ENDED: the earlier of its end time and its lapse. Otherwise: its lapse (`endDate` + 1 day),
     *      or `type(uint64).max` when open-ended.
     * @param key The tenancy key.
     * @return status The stored status.
     * @return until The exclusive end instant (unix seconds).
     */
    function coverageEnd(bytes32 key) external view returns (Status status, uint64 until) {
        Tenancy storage t = _tenancies[key];
        status = t.status;
        until = _termEnd(t);
        if (status == Status.ENDED && t.endedAt < until) {
            until = t.endedAt;
        }
    }

    /**
     * @notice The end of the tenancy's agreed term: the instant after its inclusive last day
     *         (`endDate` + 1 day), or `type(uint64).max` when open-ended. A certificate may never
     *         expire after it (POTVMS.md §5.6).
     * @param key The tenancy key.
     * @return The exclusive end of the term (unix seconds).
     */
    function termEnd(bytes32 key) external view returns (uint64) {
        return _termEnd(_tenancies[key]);
    }

    /**
     * @notice The current and upcoming ACTIVE tenancies of one space of one property (lapsed entries
     *         are left out).
     * @param propertyKey The property key.
     * @param spaceKey The space key.
     * @return keys The tenancy keys occupying the space.
     */
    function occupancyOf(bytes32 propertyKey, bytes32 spaceKey) external view returns (bytes32[] memory keys) {
        bytes32[] storage list = _occupancy[_spaceSlot(propertyKey, spaceKey)];
        keys = new bytes32[](list.length);
        uint256 n;
        for (uint256 i; i < list.length; ++i) {
            if (!_lapsed(_tenancies[list[i]])) {
                keys[n++] = list[i];
            }
        }
        // Shrink the array to the number of entries kept (n <= list.length, so memory stays valid).
        assembly ("memory-safe") {
            mstore(keys, n)
        }
    }

    // ---------------------------------------------------------------- internal

    /// @notice Reverts unless `startDate` is set and a fixed `endDate` does not precede it (and leaves
    ///         room for the one-day inclusive end in 64 bits).
    /// @param startDate First day.
    /// @param endDate Last day (inclusive), or 0.
    function _checkDates(uint64 startDate, uint64 endDate) private pure {
        if (startDate == 0 || (endDate != 0 && (endDate < startDate || endDate > MAX_DATE))) {
            revert InvalidDateRange(startDate, endDate);
        }
    }

    /// @notice Whether `code` is a defined tenancy end reason (contracts/REASON-CODES.md).
    /// @param code The reason code.
    /// @return True for 1 LEASE_COMPLETED, 2 TERMINATED_EARLY, 3 DISPUTE_ENDED or 255 OTHER.
    function _validEndReason(uint8 code) private pure returns (bool) {
        return code == 1 || code == 2 || code == 3 || code == 255;
    }

    /// @notice The {proposalDigest} of a stored tenancy.
    /// @param t The tenancy.
    /// @return The digest.
    function _digestOf(Tenancy storage t) private view returns (bytes32) {
        return proposalDigest(t.propertyKey, t.spaceKey, t.tenant, t.contentHash, t.startDate, t.endDate);
    }

    /// @notice The occupancy list slot of a space: the space within its property.
    /// @param propertyKey The property key.
    /// @param spaceKey The space key.
    /// @return The slot key.
    function _spaceSlot(bytes32 propertyKey, bytes32 spaceKey) private pure returns (bytes32) {
        return keccak256(abi.encode(propertyKey, spaceKey));
    }

    /// @notice Whether a fixed-term tenancy is past its inclusive end date.
    /// @param t The tenancy.
    /// @return True if lapsed.
    function _lapsed(Tenancy storage t) private view returns (bool) {
        return t.endDate != 0 && block.timestamp >= uint256(t.endDate) + DAY;
    }

    /// @notice The exclusive end of the agreed term (`endDate` + 1 day), or max when open-ended.
    /// @param t The tenancy.
    /// @return The term end (unix seconds).
    function _termEnd(Tenancy storage t) private view returns (uint64) {
        return t.endDate == 0 ? type(uint64).max : uint64(uint256(t.endDate) + DAY);
    }

    /// @notice Whether `account` is the tenancy's tenant and still holds the TENANT role.
    /// @param t The tenancy.
    /// @param account The address to check.
    /// @return True if it may act as the tenant.
    function _isTenant(Tenancy storage t, address account) private view returns (bool) {
        return account != address(0) && account == t.tenant
            && registry.roleOf(account) == POTVMSRegistry.Role.TENANT;
    }

    /**
     * @notice The overlap check (TC14): compares `t` with every non-lapsed ACTIVE tenancy of its
     *         space (within its property), pruning lapsed entries on the way, then adds `key` to the
     *         space if absent.
     * @dev Inclusive ranges: [s1, e1] and [s2, e2] overlap iff s1 <= e2 and s2 <= e1, with an open
     *      end treated as infinite. Bounded by {MAX_OCCUPANCY_PER_SPACE}.
     * @param key The tenancy key being confirmed, imported or renewed.
     * @param t Its record.
     */
    function _occupy(bytes32 key, Tenancy storage t) private {
        bytes32[] storage list = _occupancy[_spaceSlot(t.propertyKey, t.spaceKey)];
        uint64 start = t.startDate;
        uint64 end = t.endDate == 0 ? type(uint64).max : t.endDate;
        uint256 i;
        while (i < list.length) {
            bytes32 otherKey = list[i];
            if (otherKey != key) {
                Tenancy storage other = _tenancies[otherKey];
                if (_lapsed(other)) {
                    _removeAt(list, i);
                    continue;
                }
                uint64 otherEnd = other.endDate == 0 ? type(uint64).max : other.endDate;
                if (start <= otherEnd && other.startDate <= end) revert TenancyOverlap(key, otherKey);
            }
            unchecked {
                ++i;
            }
        }
        if (_occupancySlot[key] == 0) {
            if (list.length >= MAX_OCCUPANCY_PER_SPACE) revert SpaceFull(t.propertyKey, t.spaceKey);
            list.push(key);
            _occupancySlot[key] = list.length;
        }
    }

    /// @notice Removes `key` from its space list if it is there.
    /// @param key The tenancy key.
    /// @param t Its record.
    function _vacate(bytes32 key, Tenancy storage t) private {
        uint256 slot = _occupancySlot[key];
        if (slot != 0) {
            _removeAt(_occupancy[_spaceSlot(t.propertyKey, t.spaceKey)], slot - 1);
        }
    }

    /// @notice Swap-and-pop removal of entry `index`, keeping the slot index consistent.
    /// @param list The space list.
    /// @param index The index to remove.
    function _removeAt(bytes32[] storage list, uint256 index) private {
        bytes32 removed = list[index];
        uint256 last = list.length - 1;
        if (index != last) {
            bytes32 moved = list[last];
            list[index] = moved;
            _occupancySlot[moved] = index + 1;
        }
        list.pop();
        delete _occupancySlot[removed];
    }
}
