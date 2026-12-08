// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

/**
 * @title POTVMSRegistry
 * @author POTVMS
 * @notice The on-chain access-control root of POTVMS (docs/CHAIN-ARCHITECTURE.md §5.1). It maps an
 *         address to exactly one POTVMS role, records the access level (§4.3 of POTVMS.md) and the
 *         institution of institution-bound addresses, and holds the emergency pause that every
 *         other POTVMS contract obeys.
 *
 * @dev No personal data is stored. An address is pseudonymous; the map from an address to a real
 *      user lives only in MySQL (`chain_accounts`). An institution is identified by an opaque
 *      32-byte key (the stable key `keccak256("potvms:institution:" ‖ id)` is recommended, see
 *      {grantRole}); its salted content commitment can be anchored with {commitInstitution}. No
 *      name, code or registration number is ever written here.
 *
 *      Roles mirror `InstitutionService::roleFits` in the PHP application:
 *      - INSTITUTION (a verifier) has access level 1 (validity) or 2 (confirmation);
 *      - ZRP_OFFICER and ZRP_SUPERVISOR have access level 3 (investigative);
 *      - AUDITOR has access level 4 (oversight);
 *      - every other role has no access level (0).
 *      Every role except TENANT and ISSUER belongs to an institution.
 *
 *      There is exactly one PLATFORM_ADMIN, the registry admin. It starts as the deployer and moves
 *      only by the two-step {transferAdmin} / {acceptAdmin}. The admin carries ISSUER rights
 *      ({isIssuer}), because one address holds one role and the system signer must be able to
 *      issue certificates and anchor audit batches.
 *
 *      Pause semantics: {grantRole} and {commitInstitution} are blocked while paused, like every
 *      write in the other five contracts that creates or extends a record. {revokeRole}, the admin
 *      hand-over, {sealImports} and {unpause} stay available, because they are what an incident
 *      response needs: revoking a compromised key before unpausing, rotating a suspect admin key,
 *      and shutting the import door. The other contracts likewise keep their protective writes
 *      (revoking a certificate or a ZRP grant, ending a tenancy, voiding a rogue audit batch)
 *      available while paused.
 *
 *      Imports (§2 C10): pre-chain history is brought on chain by the admin's `import*` functions,
 *      which bypass the two-party handshake and the council endorsement. {sealImports} closes that
 *      door for good once the history is loaded; from then on every residence record on chain
 *      needs the signatures of its own parties.
 */
contract POTVMSRegistry {
    /// @notice The POTVMS roles an address can hold (one per address).
    enum Role {
        NONE,
        PLATFORM_ADMIN,
        ISSUER,
        COUNCIL,
        LANDLORD,
        TENANT,
        INSTITUTION,
        ZRP_OFFICER,
        ZRP_SUPERVISOR,
        AUDITOR
    }

    /// @notice One address's membership: its role, access level and institution key.
    /// @param role The role held.
    /// @param accessLevel 0 none, 1 validity, 2 confirmation, 3 investigative, 4 oversight.
    /// @param institutionKey Opaque institution identifier; zero for TENANT, ISSUER and the admin.
    struct Member {
        Role role;
        uint8 accessLevel;
        bytes32 institutionKey;
    }

    /// @notice Access level of an address without one (landlords, tenants, council, issuer).
    uint8 public constant LEVEL_NONE = 0;
    /// @notice §4.3 level 1: certificate validity only.
    uint8 public constant LEVEL_VALIDITY = 1;
    /// @notice §4.3 level 2: validity plus consented residence confirmation.
    uint8 public constant LEVEL_CONFIRMATION = 2;
    /// @notice §4.3 level 3: investigative (ZRP), data only through a supervised grant.
    uint8 public constant LEVEL_INVESTIGATIVE = 3;
    /// @notice §4.3 oversight: audit bodies, no personal record content.
    uint8 public constant LEVEL_OVERSIGHT = 4;

    /// @notice The registry admin, the only PLATFORM_ADMIN.
    address public admin;

    /// @notice The address nominated by {transferAdmin}, until it calls {acceptAdmin}.
    address public pendingAdmin;

    /// @notice True while the whole POTVMS contract suite is paused.
    bool public paused;

    /// @notice True once {sealImports} has closed the admin import functions of the suite (one-way).
    bool public importsSealed;

    mapping(bytes32 institutionKey => bytes32 commitment) private _institutionCommitments;

    mapping(address account => Member member) private _members;

    /// @notice A role was granted.
    /// @param account The address that received the role.
    /// @param role The role granted.
    /// @param institutionKey The institution the address acts for (zero if none).
    /// @param accessLevel The access level granted (0 if none).
    event RoleGranted(address indexed account, Role indexed role, bytes32 indexed institutionKey, uint8 accessLevel);

    /// @notice A role was revoked (including the old admin's role on an admin hand-over).
    /// @param account The address that lost the role.
    /// @param role The role it held.
    /// @param institutionKey The institution it acted for (zero if none).
    event RoleRevoked(address indexed account, Role indexed role, bytes32 indexed institutionKey);

    /// @notice The admin nominated a successor (or cleared the nomination with the zero address).
    /// @param currentAdmin The admin making the nomination.
    /// @param nominee The nominated address, or zero when a nomination is cancelled.
    event AdminTransferStarted(address indexed currentAdmin, address indexed nominee);

    /// @notice The admin role moved (the deployer's appointment is `previousAdmin == address(0)`).
    /// @param previousAdmin The former admin.
    /// @param newAdmin The new admin.
    event AdminTransferred(address indexed previousAdmin, address indexed newAdmin);

    /// @notice The suite was paused.
    /// @param by The admin that paused it.
    event RegistryPaused(address indexed by);

    /// @notice The suite was unpaused.
    /// @param by The admin that unpaused it.
    event RegistryUnpaused(address indexed by);

    /// @notice The admin closed the import functions of the suite for good ({sealImports}).
    /// @param by The admin that sealed them.
    event ImportsSealed(address indexed by);

    /// @notice An institution's content commitment was anchored or re-committed.
    /// @param institutionKey The institution key.
    /// @param previousCommitment The commitment it replaces (zero on first anchor).
    /// @param commitment The new commitment.
    event InstitutionCommitted(bytes32 indexed institutionKey, bytes32 previousCommitment, bytes32 commitment);

    /// @notice The registry is paused (or {pause} was called while already paused).
    error Paused();

    /// @notice {unpause} was called while the registry is not paused.
    error NotPaused();

    /// @notice The caller is not the admin.
    /// @param caller The address that attempted the call.
    error NotAdmin(address caller);

    /// @notice The caller is not the nominated admin.
    /// @param caller The address that attempted the call.
    error NotPendingAdmin(address caller);

    /// @notice The zero address was given where an account is required.
    error ZeroAddress();

    /// @notice The role cannot be granted this way (NONE, or PLATFORM_ADMIN, which moves only by hand-over).
    /// @param role The rejected role.
    error InvalidRole(Role role);

    /// @notice The account already holds a role; revoke it first (one role per address).
    /// @param account The account.
    /// @param current The role it holds.
    error RoleAlreadyAssigned(address account, Role current);

    /// @notice The account holds no role.
    /// @param account The account.
    error NoRoleAssigned(address account);

    /// @notice The access level does not fit the role.
    /// @param role The role being granted.
    /// @param accessLevel The rejected access level.
    error InvalidAccessLevel(Role role, uint8 accessLevel);

    /// @notice The institution key does not fit the role (missing, or given where none is allowed).
    /// @param role The role being granted.
    /// @param institutionKey The rejected institution key.
    error InvalidInstitution(Role role, bytes32 institutionKey);

    /// @notice The admin's own role cannot be revoked; hand it over with {transferAdmin} instead.
    /// @param account The admin address.
    error CannotRevokeAdmin(address account);

    /// @notice The nominee is not acceptable (it is the current admin).
    /// @param nominee The rejected nominee.
    error InvalidNominee(address nominee);

    /// @notice A key or commitment argument was zero.
    error ZeroValue();

    /// @notice {sealImports} was called after the imports were already sealed.
    error AlreadySealed();

    /// @notice Restricts a function to the admin.
    modifier onlyAdmin() {
        if (msg.sender != admin) revert NotAdmin(msg.sender);
        _;
    }

    /// @notice Blocks a function while the registry is paused.
    modifier whenNotPaused() {
        if (paused) revert Paused();
        _;
    }

    /// @notice Deploys the registry and makes the deployer the admin (PLATFORM_ADMIN).
    constructor() {
        admin = msg.sender;
        _members[msg.sender] = Member({role: Role.PLATFORM_ADMIN, accessLevel: LEVEL_NONE, institutionKey: bytes32(0)});
        emit AdminTransferred(address(0), msg.sender);
        emit RoleGranted(msg.sender, Role.PLATFORM_ADMIN, bytes32(0), LEVEL_NONE);
    }

    // ------------------------------------------------------------------ roles

    /**
     * @notice Grants `role` to `account`. Admin only; blocked while paused.
     * @dev The shape rules mirror the PHP `InstitutionService::roleFits`: see the contract notice.
     *      `institutionKey` should be the stable institution key, not a content commitment: a
     *      commitment changes when the institution record changes, which would break the
     *      same-institution checks of {InvestigativeAccess} for addresses granted at different times.
     * @param account The address receiving the role; it must hold no role.
     * @param role Any role except NONE and PLATFORM_ADMIN.
     * @param institutionKey The institution the address acts for; zero for TENANT and ISSUER.
     * @param accessLevel The §4.3 access level the role requires (0 when the role has none).
     */
    function grantRole(address account, Role role, bytes32 institutionKey, uint8 accessLevel)
        external
        whenNotPaused
        onlyAdmin
    {
        if (account == address(0)) revert ZeroAddress();
        if (role == Role.NONE || role == Role.PLATFORM_ADMIN) revert InvalidRole(role);
        Role current = _members[account].role;
        if (current != Role.NONE) revert RoleAlreadyAssigned(account, current);
        if (!_levelFits(role, accessLevel)) revert InvalidAccessLevel(role, accessLevel);
        bool needsInstitution = role != Role.TENANT && role != Role.ISSUER;
        if (needsInstitution == (institutionKey == bytes32(0))) revert InvalidInstitution(role, institutionKey);

        _members[account] = Member({role: role, accessLevel: accessLevel, institutionKey: institutionKey});
        emit RoleGranted(account, role, institutionKey, accessLevel);
    }

    /**
     * @notice Revokes whatever role `account` holds. Admin only; allowed while paused so that a
     *         compromised key can be cut off before the suite is unpaused.
     * @param account The address losing its role; it must not be the admin.
     */
    function revokeRole(address account) external onlyAdmin {
        Member memory member = _members[account];
        if (member.role == Role.NONE) revert NoRoleAssigned(account);
        if (account == admin) revert CannotRevokeAdmin(account);
        delete _members[account];
        emit RoleRevoked(account, member.role, member.institutionKey);
    }

    // ------------------------------------------------------------ admin hand-over

    /**
     * @notice Step one of the admin hand-over: nominate `nominee`, or cancel with the zero address.
     *         Admin only; allowed while paused.
     * @param nominee The proposed new admin; it must hold no role, because it will become PLATFORM_ADMIN.
     */
    function transferAdmin(address nominee) external onlyAdmin {
        if (nominee == admin) revert InvalidNominee(nominee);
        if (nominee != address(0)) {
            Role current = _members[nominee].role;
            if (current != Role.NONE) revert RoleAlreadyAssigned(nominee, current);
        }
        pendingAdmin = nominee;
        emit AdminTransferStarted(msg.sender, nominee);
    }

    /**
     * @notice Step two of the admin hand-over: the nominee accepts. The old admin loses the
     *         PLATFORM_ADMIN role and the caller gains it. Allowed while paused.
     */
    function acceptAdmin() external {
        address nominee = pendingAdmin;
        // msg.sender is never the zero address, so this also rejects every call while no one is nominated.
        if (msg.sender != nominee) revert NotPendingAdmin(msg.sender);
        Role current = _members[nominee].role;
        if (current != Role.NONE) revert RoleAlreadyAssigned(nominee, current);

        address previous = admin;
        delete _members[previous];
        _members[nominee] = Member({role: Role.PLATFORM_ADMIN, accessLevel: LEVEL_NONE, institutionKey: bytes32(0)});
        admin = nominee;
        pendingAdmin = address(0);

        emit RoleRevoked(previous, Role.PLATFORM_ADMIN, bytes32(0));
        emit RoleGranted(nominee, Role.PLATFORM_ADMIN, bytes32(0), LEVEL_NONE);
        emit AdminTransferred(previous, nominee);
    }

    // -------------------------------------------------------------------- pause

    /// @notice Pauses every state-changing function of the suite. Admin only.
    function pause() external onlyAdmin {
        if (paused) revert Paused();
        paused = true;
        emit RegistryPaused(msg.sender);
    }

    /// @notice Lifts the pause. Admin only.
    function unpause() external onlyAdmin {
        if (!paused) revert NotPaused();
        paused = false;
        emit RegistryUnpaused(msg.sender);
    }

    // ------------------------------------------------------------------ imports

    /**
     * @notice Closes the admin import functions of every POTVMS contract for good (§2 C10):
     *         `PropertyAnchor.importProperty`, `TenancyAttestation.importTenancy` and
     *         `CertificateRegistry.importCertificate` revert with `ImportsSealed` from now on.
     *         Admin only; one-way; allowed while paused. The seed step calls it once the
     *         pre-chain history is on chain, and a deployment without history can call it at once.
     */
    function sealImports() external onlyAdmin {
        if (importsSealed) revert AlreadySealed();
        importsSealed = true;
        emit ImportsSealed(msg.sender);
    }

    // ------------------------------------------------------------- institutions

    /**
     * @notice Anchors (or re-commits) an institution's salted content commitment
     *         (`keccak256` of its RCS-1 `institution` record, docs/CHAIN-ARCHITECTURE.md §4).
     *         Admin only; blocked while paused.
     * @param institutionKey The institution key.
     * @param commitment The new content commitment.
     */
    function commitInstitution(bytes32 institutionKey, bytes32 commitment) external whenNotPaused onlyAdmin {
        if (institutionKey == bytes32(0) || commitment == bytes32(0)) revert ZeroValue();
        bytes32 previous = _institutionCommitments[institutionKey];
        _institutionCommitments[institutionKey] = commitment;
        emit InstitutionCommitted(institutionKey, previous, commitment);
    }

    /// @notice The latest content commitment anchored for an institution (zero if none).
    /// @param institutionKey The institution key.
    /// @return The commitment.
    function institutionCommitment(bytes32 institutionKey) external view returns (bytes32) {
        return _institutionCommitments[institutionKey];
    }

    // -------------------------------------------------------------------- views

    /// @notice The role `account` holds (NONE if none).
    /// @param account The address to look up.
    /// @return The role.
    function roleOf(address account) external view returns (Role) {
        return _members[account].role;
    }

    /// @notice The §4.3 access level of `account` (0 if none).
    /// @param account The address to look up.
    /// @return The access level.
    function accessLevelOf(address account) external view returns (uint8) {
        return _members[account].accessLevel;
    }

    /// @notice The institution key `account` acts for (zero if none).
    /// @param account The address to look up.
    /// @return The institution key.
    function institutionOf(address account) external view returns (bytes32) {
        return _members[account].institutionKey;
    }

    /// @notice The full membership record of `account`.
    /// @param account The address to look up.
    /// @return The member record.
    function memberOf(address account) external view returns (Member memory) {
        return _members[account];
    }

    /// @notice Whether `account` holds exactly `role`.
    /// @param account The address to check.
    /// @param role The role to check for.
    /// @return True if it holds the role.
    function hasRole(address account, Role role) external view returns (bool) {
        return role != Role.NONE && _members[account].role == role;
    }

    /// @notice Whether `account` is the admin (the PLATFORM_ADMIN).
    /// @param account The address to check.
    /// @return True if it is the admin.
    function isAdmin(address account) external view returns (bool) {
        return account == admin;
    }

    /// @notice Whether `account` may act as the system issuer: an ISSUER or the PLATFORM_ADMIN.
    /// @param account The address to check.
    /// @return True if it may issue certificates and anchor audit batches.
    function isIssuer(address account) external view returns (bool) {
        Role role = _members[account].role;
        return role == Role.ISSUER || role == Role.PLATFORM_ADMIN;
    }

    // ----------------------------------------------------------------- internal

    /// @notice Whether `accessLevel` is the level `role` requires (mirrors PHP `roleFits`).
    /// @param role The role being granted.
    /// @param accessLevel The proposed access level.
    /// @return True if the level fits the role.
    function _levelFits(Role role, uint8 accessLevel) private pure returns (bool) {
        if (role == Role.INSTITUTION) {
            return accessLevel == LEVEL_VALIDITY || accessLevel == LEVEL_CONFIRMATION;
        }
        if (role == Role.ZRP_OFFICER || role == Role.ZRP_SUPERVISOR) {
            return accessLevel == LEVEL_INVESTIGATIVE;
        }
        if (role == Role.AUDITOR) {
            return accessLevel == LEVEL_OVERSIGHT;
        }
        return accessLevel == LEVEL_NONE;
    }
}
