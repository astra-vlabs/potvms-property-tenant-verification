// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

import {POTVMSRegistry} from "./POTVMSRegistry.sol";
import {RegistryClient} from "./base/RegistryClient.sol";

/**
 * @title InvestigativeAccess
 * @author POTVMS
 * @notice Supervised, scoped, time-limited police access, enforced by code
 *         (docs/CHAIN-ARCHITECTURE.md §5.6; POTVMS.md §5.9; FR13-FR16).
 *
 * @dev Separation of duties is enforced by the chain, not by a policy class:
 *      - only a ZRP_OFFICER can request access;
 *      - only a ZRP_SUPERVISOR of the SAME institution (`registry.institutionOf`) can decide,
 *        extend or revoke it, and the requesting officer's address never can, even if it is later
 *        re-granted the supervisor role (TC32);
 *      - the supervisor approves exactly the request it reviewed: {decide} takes the digest of the
 *        request (officer, docket commitment, scope and expiry asked for, see {requestDigest}) that
 *        POTVMS computed from its own record, so a request squatted under the same key by another
 *        officer cannot be approved in its place;
 *      - a grant never runs more than 30 days from the moment it is requested, decided or extended;
 *      - a grant is only active while its officer still holds the ZRP_OFFICER role in the same
 *        institution: revoking an officer's key suspends every grant it holds, and no request of a
 *        revoked officer can be approved.
 *
 *      The PHP application calls {isAccessActive} before releasing any tenancy data to an officer.
 *      Expiry is derived from `block.timestamp`: an expired grant stops answering `true` with no
 *      transaction and no background job. {expire} only announces it with {AccessExpired} for the
 *      indexer (§2 C13).
 *
 *      Emergency pause: {isAccessActive} FAILS CLOSED (answers false) while the registry is paused,
 *      so no investigative data is released during an incident. {revoke} stays available while
 *      paused, and the platform admin may revoke any grant (it can never request, approve or extend
 *      one), so a grant held under a compromised key can be cut off even when no supervisor of that
 *      institution is left.
 *
 *      No personal data: the request key is `keccak256("potvms:zrp_request:" ‖ id)`, and the docket
 *      reference is committed only as a salted hash; the lawful purpose and the subjects stay off chain.
 *      Scope bits: 1 = identity_summary, 2 = current_residence, 4 = tenancy_history.
 */
contract InvestigativeAccess is RegistryClient {
    /// @notice Grant states. EXPIRED is never stored: {statusOf} derives it from `expiresAt`.
    enum Status {
        NONE,
        PENDING,
        APPROVED,
        DENIED,
        REVOKED,
        EXPIRED
    }

    /// @notice One access request and, once decided, its grant.
    /// @param docketHash Salted commitment of the docket reference.
    /// @param institutionKey The requesting officer's institution (captured at request time).
    /// @param officer The requesting officer.
    /// @param requestedExpiresAt The expiry the officer asked for.
    /// @param decidedBy The deciding supervisor (zero while pending).
    /// @param expiresAt The expiry in force (zero until approved).
    /// @param requestedAt Block time of the request.
    /// @param decidedAt Block time of the decision.
    /// @param revokedAt Block time of a revocation (zero if none).
    /// @param requestedScope The scope bits requested.
    /// @param scope The scope bits approved (zero unless approved).
    /// @param status Stored state (never EXPIRED).
    /// @param expiryAnnounced True once {expire} has emitted {AccessExpired}.
    struct Grant {
        bytes32 docketHash;
        bytes32 institutionKey;
        address officer;
        uint64 requestedExpiresAt;
        address decidedBy;
        uint64 expiresAt;
        uint64 requestedAt;
        uint64 decidedAt;
        uint64 revokedAt;
        uint8 requestedScope;
        uint8 scope;
        Status status;
        bool expiryAnnounced;
    }

    /// @notice Scope bit: identity summary.
    uint8 public constant SCOPE_IDENTITY_SUMMARY = 1;
    /// @notice Scope bit: current residence.
    uint8 public constant SCOPE_CURRENT_RESIDENCE = 2;
    /// @notice Scope bit: tenancy history.
    uint8 public constant SCOPE_TENANCY_HISTORY = 4;
    /// @notice All scope bits.
    uint8 public constant SCOPE_ALL = 7;

    /// @notice Longest a grant may run from the moment it is requested, decided or extended.
    uint256 public constant MAX_GRANT_DURATION = 30 days;

    mapping(bytes32 requestKey => Grant grant) private _grants;

    /// @notice An officer requested access.
    /// @param key The request key.
    /// @param officer The requesting officer.
    /// @param institutionKey The officer's institution.
    /// @param docketHash Salted commitment of the docket reference.
    /// @param scopeMask Requested scope bits.
    /// @param expiresAt Requested expiry.
    event AccessRequested(
        bytes32 indexed key,
        address indexed officer,
        bytes32 indexed institutionKey,
        bytes32 docketHash,
        uint8 scopeMask,
        uint64 expiresAt
    );

    /// @notice A supervisor approved (possibly narrowed) or denied a request.
    /// @param key The request key.
    /// @param supervisor The deciding supervisor.
    /// @param approved True if approved.
    /// @param scopeMask Approved scope bits (0 when denied).
    /// @param expiresAt Approved expiry (0 when denied).
    event AccessDecided(bytes32 indexed key, address indexed supervisor, bool approved, uint8 scopeMask, uint64 expiresAt);

    /// @notice A supervisor extended an active grant.
    /// @param key The request key.
    /// @param supervisor The supervisor.
    /// @param previousExpiresAt The expiry replaced.
    /// @param expiresAt The new expiry.
    event AccessExtended(bytes32 indexed key, address indexed supervisor, uint64 previousExpiresAt, uint64 expiresAt);

    /// @notice A grant was revoked before its expiry.
    /// @param key The request key.
    /// @param by The same-institution supervisor, or the platform admin (emergency revocation).
    event AccessRevoked(bytes32 indexed key, address indexed by);

    /// @notice Housekeeping announcement that an approved grant has expired (emitted once).
    /// @param key The request key.
    /// @param expiresAt The expiry that passed.
    event AccessExpired(bytes32 indexed key, uint64 expiresAt);

    /// @notice The request key is already used.
    /// @param key The request key.
    error RequestExists(bytes32 key);

    /// @notice The scope mask is empty, has unknown bits, or (when narrowing) is not a subset of the request.
    /// @param scopeMask The rejected mask.
    error InvalidScope(uint8 scopeMask);

    /// @notice The expiry is not in the future, exceeds 30 days from now, or is outside what may be approved.
    /// @param expiresAt The rejected expiry.
    error InvalidExpiry(uint64 expiresAt);

    /// @notice The request is not pending.
    /// @param key The request key.
    /// @param status Its current status.
    error NotPending(bytes32 key, Status status);

    /// @notice The requesting officer's address may never decide, extend or revoke its own request (TC32).
    /// @param key The request key.
    error SelfDecision(bytes32 key);

    /// @notice The supervisor belongs to a different institution from the requesting officer.
    /// @param key The request key.
    /// @param supervisor The caller.
    error WrongInstitution(bytes32 key, address supervisor);

    /// @notice The request on chain is not the one the supervisor reviewed (another officer, docket,
    ///         scope or expiry under this key).
    /// @param key The request key.
    /// @param digest The digest of the request actually on chain.
    error RequestMismatch(bytes32 key, bytes32 digest);

    /// @notice The requesting officer no longer holds the ZRP_OFFICER role in the request's institution.
    /// @param key The request key.
    /// @param officer The requesting officer.
    error OfficerNotActive(bytes32 key, address officer);

    /// @notice A denial carried a scope or an expiry.
    error InvalidDenial();

    /// @notice The grant is not active (not approved, revoked, expired, or its officer was revoked).
    /// @param key The request key.
    error AccessNotActive(bytes32 key);

    /// @notice {expire} was called on a grant that is not an approved, expired, unannounced grant.
    /// @param key The request key.
    error NotExpirable(bytes32 key);

    /// @notice Binds the contract to the registry.
    /// @param registry_ The deployed {POTVMSRegistry}.
    constructor(POTVMSRegistry registry_) RegistryClient(registry_) {}

    // ------------------------------------------------------------------ writes

    /**
     * @notice Requests investigative access. ZRP_OFFICER only; blocked while paused.
     * @param key The request key.
     * @param docketHash Salted commitment of the docket reference (non-zero).
     * @param scopeMask Requested scope bits: non-empty, within {SCOPE_ALL}.
     * @param expiresAt Requested expiry: in the future and at most 30 days from now.
     */
    function requestAccess(bytes32 key, bytes32 docketHash, uint8 scopeMask, uint64 expiresAt)
        external
        whenNotPaused
        onlyRole(POTVMSRegistry.Role.ZRP_OFFICER)
    {
        _requireNonZero(key);
        _requireNonZero(docketHash);
        if (_grants[key].status != Status.NONE) revert RequestExists(key);
        if (!_validScope(scopeMask)) revert InvalidScope(scopeMask);
        if (expiresAt <= block.timestamp || expiresAt > block.timestamp + MAX_GRANT_DURATION) {
            revert InvalidExpiry(expiresAt);
        }

        bytes32 institutionKey = registry.institutionOf(msg.sender);
        Grant storage g = _grants[key];
        g.docketHash = docketHash;
        g.institutionKey = institutionKey;
        g.officer = msg.sender;
        g.requestedExpiresAt = expiresAt;
        g.requestedAt = uint64(block.timestamp);
        g.requestedScope = scopeMask;
        g.status = Status.PENDING;

        emit AccessRequested(key, msg.sender, institutionKey, docketHash, scopeMask, expiresAt);
    }

    /**
     * @notice Approves (full or narrowed) or denies a pending request. A ZRP_SUPERVISOR of the
     *         requesting officer's institution, never the requesting officer (TC32), deciding exactly
     *         the request it reviewed (`expectedRequestDigest`). An approval also needs the officer to
     *         still hold its role. Blocked while paused.
     * @param key The request key.
     * @param expectedRequestDigest The {requestDigest} POTVMS computed from its own request record.
     * @param approved True to approve, false to deny.
     * @param narrowedScopeMask When approving: the approved scope, non-empty and a subset of the
     *        request. When denying: must be 0.
     * @param narrowedExpiresAt When approving: 0 to keep the requested expiry, or an earlier one that
     *        is still in the future (an expiry can only be shortened). When denying: must be 0.
     */
    function decide(
        bytes32 key,
        bytes32 expectedRequestDigest,
        bool approved,
        uint8 narrowedScopeMask,
        uint64 narrowedExpiresAt
    ) external whenNotPaused {
        Grant storage g = _grants[key];
        if (g.status != Status.PENDING) revert NotPending(key, _status(g));
        _requireSupervisorOf(key, g);
        bytes32 digest = _digestOf(g);
        if (digest != expectedRequestDigest) revert RequestMismatch(key, digest);

        if (approved) {
            if (!_officerActive(g)) revert OfficerNotActive(key, g.officer);
            if (narrowedScopeMask == 0 || (narrowedScopeMask & ~g.requestedScope) != 0) {
                revert InvalidScope(narrowedScopeMask);
            }
            uint64 expiry = narrowedExpiresAt == 0 ? g.requestedExpiresAt : narrowedExpiresAt;
            if (expiry <= block.timestamp || expiry > g.requestedExpiresAt) revert InvalidExpiry(expiry);
            g.status = Status.APPROVED;
            g.scope = narrowedScopeMask;
            g.expiresAt = expiry;
        } else {
            if (narrowedScopeMask != 0 || narrowedExpiresAt != 0) revert InvalidDenial();
            g.status = Status.DENIED;
        }
        g.decidedBy = msg.sender;
        g.decidedAt = uint64(block.timestamp);

        emit AccessDecided(key, msg.sender, approved, g.scope, g.expiresAt);
    }

    /**
     * @notice Extends an active grant. A ZRP_SUPERVISOR of the same institution, never the requesting
     *         officer. The new expiry must be later than the current one and at most 30 days from now.
     *         Blocked while paused.
     * @param key The request key.
     * @param newExpiresAt The new expiry.
     */
    function extend(bytes32 key, uint64 newExpiresAt) external whenNotPaused {
        Grant storage g = _grants[key];
        if (!_isActive(g)) revert AccessNotActive(key);
        _requireSupervisorOf(key, g);
        if (newExpiresAt <= g.expiresAt || newExpiresAt > block.timestamp + MAX_GRANT_DURATION) {
            revert InvalidExpiry(newExpiresAt);
        }
        uint64 previous = g.expiresAt;
        g.expiresAt = newExpiresAt;
        emit AccessExtended(key, msg.sender, previous, newExpiresAt);
    }

    /**
     * @notice Revokes an approved grant before its expiry (including one suspended because its
     *         officer's role was revoked, so it can never come back). A ZRP_SUPERVISOR of the same
     *         institution, never the requesting officer; or the platform admin (emergency revocation).
     *         Allowed while paused.
     * @param key The request key.
     */
    function revoke(bytes32 key) external {
        Grant storage g = _grants[key];
        if (g.status != Status.APPROVED || block.timestamp >= g.expiresAt) revert AccessNotActive(key);
        if (!registry.isAdmin(msg.sender)) {
            _requireSupervisorOf(key, g);
        }
        g.status = Status.REVOKED;
        g.revokedAt = uint64(block.timestamp);
        emit AccessRevoked(key, msg.sender);
    }

    /**
     * @notice Permissionless housekeeping: announces, once, that an approved grant has expired.
     *         Enforcement never depends on it ({isAccessActive} is already false). Blocked while paused.
     * @param key The request key.
     */
    function expire(bytes32 key) external whenNotPaused {
        Grant storage g = _grants[key];
        if (g.status != Status.APPROVED || block.timestamp < g.expiresAt || g.expiryAnnounced) {
            revert NotExpirable(key);
        }
        g.expiryAnnounced = true;
        emit AccessExpired(key, g.expiresAt);
    }

    // ------------------------------------------------------------------- views

    /**
     * @notice Whether the grant is active and covers every bit of `requiredScope`. The PHP
     *         application calls this before releasing any tenancy data to a ZRP officer. It fails
     *         closed (false) while the registry is paused.
     * @param key The request key.
     * @param requiredScope The scope bits needed (non-zero).
     * @return True if not paused, approved, not revoked, not expired, its officer still holds the
     *         ZRP_OFFICER role in the same institution, and the grant covers `requiredScope`.
     */
    function isAccessActive(bytes32 key, uint8 requiredScope) external view returns (bool) {
        Grant storage g = _grants[key];
        return requiredScope != 0 && (g.scope & requiredScope) == requiredScope && !registry.paused()
            && _isActive(g);
    }

    /**
     * @notice The digest a supervisor decides on (the second argument of {decide}):
     *         `keccak256(abi.encode(officer, docketHash, scopeMask, expiresAt))`, the request as asked.
     *         POTVMS computes it from its own request record (every value is one 32-byte ABI word).
     * @param officer The requesting officer's address.
     * @param docketHash Salted commitment of the docket reference.
     * @param scopeMask Requested scope bits.
     * @param expiresAt Requested expiry.
     * @return The request digest.
     */
    function requestDigest(address officer, bytes32 docketHash, uint8 scopeMask, uint64 expiresAt)
        public
        pure
        returns (bytes32)
    {
        return keccak256(abi.encode(officer, docketHash, scopeMask, expiresAt));
    }

    /// @notice The {requestDigest} of the request stored under `key` (zero if unknown).
    /// @param key The request key.
    /// @return The digest of the stored request.
    function requestDigestOf(bytes32 key) external view returns (bytes32) {
        Grant storage g = _grants[key];
        return g.status == Status.NONE ? bytes32(0) : _digestOf(g);
    }

    /// @notice The derived status of a request (EXPIRED once an approved grant is past its expiry).
    /// @param key The request key.
    /// @return The status.
    function statusOf(bytes32 key) external view returns (Status) {
        return _status(_grants[key]);
    }

    /// @notice The full stored record of a request (all zero if unknown).
    /// @param key The request key.
    /// @return The grant record.
    function grantOf(bytes32 key) external view returns (Grant memory) {
        return _grants[key];
    }

    // ---------------------------------------------------------------- internal

    /**
     * @notice Reverts unless the caller may act as supervisor on `g`: never the requesting officer
     *         (checked first, TC32), then the ZRP_SUPERVISOR role, then the same institution.
     * @param key The request key.
     * @param g The grant.
     */
    function _requireSupervisorOf(bytes32 key, Grant storage g) private view {
        if (msg.sender == g.officer) revert SelfDecision(key);
        if (registry.roleOf(msg.sender) != POTVMSRegistry.Role.ZRP_SUPERVISOR) {
            revert MissingRole(msg.sender, POTVMSRegistry.Role.ZRP_SUPERVISOR);
        }
        if (registry.institutionOf(msg.sender) != g.institutionKey) revert WrongInstitution(key, msg.sender);
    }

    /// @notice The {requestDigest} of a stored request.
    /// @param g The grant.
    /// @return The digest.
    function _digestOf(Grant storage g) private view returns (bytes32) {
        return requestDigest(g.officer, g.docketHash, g.requestedScope, g.requestedExpiresAt);
    }

    /// @notice Whether the grant's officer still holds the ZRP_OFFICER role in the request's institution.
    /// @param g The grant.
    /// @return True if the officer may still hold access.
    function _officerActive(Grant storage g) private view returns (bool) {
        return registry.roleOf(g.officer) == POTVMSRegistry.Role.ZRP_OFFICER
            && registry.institutionOf(g.officer) == g.institutionKey;
    }

    /// @notice Whether the grant is approved, not yet expired, and its officer still holds its role.
    /// @param g The grant.
    /// @return True if active.
    function _isActive(Grant storage g) private view returns (bool) {
        return g.status == Status.APPROVED && block.timestamp < g.expiresAt && _officerActive(g);
    }

    /// @notice The derived status of a grant.
    /// @param g The grant.
    /// @return The status.
    function _status(Grant storage g) private view returns (Status) {
        if (g.status == Status.APPROVED && block.timestamp >= g.expiresAt) return Status.EXPIRED;
        return g.status;
    }

    /// @notice Whether `mask` is a non-empty subset of {SCOPE_ALL}.
    /// @param mask The scope bits.
    /// @return True if valid.
    function _validScope(uint8 mask) private pure returns (bool) {
        return mask != 0 && (mask & ~SCOPE_ALL) == 0;
    }
}
