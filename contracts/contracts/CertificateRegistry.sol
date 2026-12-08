// SPDX-License-Identifier: UNLICENSED
pragma solidity ^0.8.20;

import {POTVMSRegistry} from "./POTVMSRegistry.sol";
import {TenancyAttestation} from "./TenancyAttestation.sol";
import {RegistryClient} from "./base/RegistryClient.sol";

/**
 * @title CertificateRegistry
 * @author POTVMS
 * @notice Issuance, revocation and free public verification of proof-of-residence certificates
 *         (docs/CHAIN-ARCHITECTURE.md §5.4, POTVMS.md §5.6 and §5.8).
 *
 * @dev A certificate's key is `keccak256("potvms:certificate:" ‖ verify_token)` (§2 C2). The QR
 *      token is what a bank officer holds, so they can compute the key themselves and call
 *      {verify} with a plain `eth_call`: no POTVMS session, no wallet and no gas (TC31). The token
 *      is 256-bit random, so keys cannot be enumerated. The certificate content (holder name,
 *      certified address) is committed by a salted hash only.
 *
 *      Status is DERIVED at call time from `block.timestamp` (§2 C11), so nothing needs a
 *      transaction to lapse:
 *      - UNKNOWN: never issued under this key;
 *      - REVOKED: explicitly revoked, or its tenancy ended (explicitly, or by lapsing) while the
 *        certificate was still within its validity window;
 *      - EXPIRED: `block.timestamp >= expiresAt`, and it expired before (or when) its tenancy ended;
 *      - VALID: otherwise.
 *      A revoked or expired certificate can never become valid again (POTVMS.md §5.6): a tenancy's
 *      term can only be kept or extended while it has not lapsed, and an end is permanent.
 *
 *      Provenance: {verify} answers validity; {provenanceOf} answers who attested it. A certificate
 *      is TWO_PARTY only when it was issued (not imported) on a tenancy its named tenant confirmed on
 *      chain; anything resting on the admin's pre-chain imports reads IMPORTED. The imports close
 *      for good once the registry seals them (`POTVMSRegistry.sealImports`).
 *
 *      {revokeCertificate} stays available while the registry is paused: a revocation only ever
 *      withdraws a claim, and an incident is exactly when one may be needed.
 */
contract CertificateRegistry is RegistryClient {
    /// @notice Public verification status.
    enum Status {
        UNKNOWN,
        VALID,
        EXPIRED,
        REVOKED
    }

    /// @notice Who attested a certificate: never anchored, both parties on chain, or admin imports.
    enum Provenance {
        UNKNOWN,
        TWO_PARTY,
        IMPORTED
    }

    /// @notice One certificate.
    /// @param tenancyKey The tenancy it certifies.
    /// @param contentHash Salted content commitment frozen at issue (certificates are never re-committed).
    /// @param issuedAt Issue time (unix seconds, from the certificate record).
    /// @param expiresAt Expiry time; the certificate is EXPIRED from this instant.
    /// @param revokedAt Time of an explicit revocation; zero if none.
    /// @param revokeReason Reason code of the explicit revocation (contracts/REASON-CODES.md).
    /// @param imported True when brought on chain by {importCertificate}.
    /// @param blockNumber The block in which it was anchored (issued or imported).
    struct Certificate {
        bytes32 tenancyKey;
        bytes32 contentHash;
        uint64 issuedAt;
        uint64 expiresAt;
        uint64 revokedAt;
        uint8 revokeReason;
        bool imported;
        uint256 blockNumber;
    }

    /// @notice The tenancy contract (activity and end checks).
    TenancyAttestation public immutable tenancies;

    mapping(bytes32 certificateKey => Certificate certificate) private _certificates;

    /// @notice A certificate was issued on an ACTIVE tenancy.
    /// @param key The certificate key.
    /// @param tenancyKey The tenancy key.
    /// @param contentHash The content commitment.
    /// @param issuedAt Issue time.
    /// @param expiresAt Expiry time.
    event CertificateIssued(
        bytes32 indexed key, bytes32 indexed tenancyKey, bytes32 contentHash, uint64 issuedAt, uint64 expiresAt
    );

    /// @notice A valid certificate was revoked explicitly.
    /// @param key The certificate key.
    /// @param reasonCode The revocation reason code.
    /// @param by The issuer or admin that revoked it.
    event CertificateRevoked(bytes32 indexed key, uint8 reasonCode, address indexed by);

    /// @notice The admin imported a pre-chain certificate.
    /// @param key The certificate key.
    /// @param tenancyKey The tenancy key.
    /// @param contentHash The content commitment.
    /// @param issuedAt Issue time.
    /// @param expiresAt Expiry time.
    /// @param revokedAt Historical revocation time, or zero.
    /// @param revokeReason Historical revocation reason code, or zero.
    event CertificateImported(
        bytes32 indexed key,
        bytes32 indexed tenancyKey,
        bytes32 contentHash,
        uint64 issuedAt,
        uint64 expiresAt,
        uint64 revokedAt,
        uint8 revokeReason
    );

    /// @notice The certificate key is already used.
    /// @param key The certificate key.
    error CertificateExists(bytes32 key);

    /// @notice The tenancy is not a current residence (ACTIVE, started and not lapsed).
    /// @param tenancyKey The tenancy key.
    error TenancyNotActive(bytes32 tenancyKey);

    /// @notice An import names a tenancy that is neither ACTIVE nor ENDED.
    /// @param tenancyKey The tenancy key.
    error TenancyNotAttested(bytes32 tenancyKey);

    /// @notice The validity window is invalid: zero or future issue time, expiry not after issue, or
    ///         already expired.
    /// @param issuedAt The issue time given.
    /// @param expiresAt The expiry time given.
    error InvalidValidity(uint64 issuedAt, uint64 expiresAt);

    /// @notice The certificate would outlive its tenancy's agreed term (POTVMS.md §5.6).
    /// @param expiresAt The expiry time given.
    /// @param tenancyEnd The end of the agreed term (last day + 1 day; max when open-ended).
    error CertificateOutlivesTenancy(uint64 expiresAt, uint64 tenancyEnd);

    /// @notice The issue time precedes the first day of the tenancy it certifies.
    /// @param issuedAt The issue time given.
    /// @param startDate The tenancy's first day.
    error IssuedBeforeTenancy(uint64 issuedAt, uint64 startDate);

    /// @notice Only a VALID certificate can be revoked.
    /// @param key The certificate key.
    /// @param status Its current status.
    error CertificateNotValid(bytes32 key, Status status);

    /// @notice A reason code is missing or undefined where one is required, or given where none is allowed.
    /// @param reasonCode The rejected code.
    error InvalidReasonCode(uint8 reasonCode);

    /// @notice An imported revocation time is outside [issuedAt, expiresAt) or in the future.
    /// @param revokedAt The rejected time.
    error InvalidRevocation(uint64 revokedAt);

    /// @notice Binds the contract to the registry and the tenancy contract.
    /// @param registry_ The deployed {POTVMSRegistry}.
    /// @param tenancies_ The deployed {TenancyAttestation}, which must use the same registry.
    constructor(POTVMSRegistry registry_, TenancyAttestation tenancies_) RegistryClient(registry_) {
        if (address(tenancies_) == address(0)) revert ZeroAddress();
        if (tenancies_.registry() != registry_) revert RegistryMismatch(address(tenancies_));
        tenancies = tenancies_;
    }

    // ------------------------------------------------------------------ writes

    /**
     * @notice Issues a certificate on a current (ACTIVE, started, not lapsed) tenancy. ISSUER or
     *         PLATFORM_ADMIN; blocked while paused.
     * @param key The certificate key.
     * @param tenancyKey The tenancy key.
     * @param contentHash The salted content commitment of the certificate record.
     * @param issuedAt Issue time: not in the future, and not before the tenancy's first day.
     * @param expiresAt Expiry time: after `issuedAt`, in the future, and not after the tenancy's end.
     */
    function issueCertificate(bytes32 key, bytes32 tenancyKey, bytes32 contentHash, uint64 issuedAt, uint64 expiresAt)
        external
        whenNotPaused
        onlyIssuer
    {
        _requireNonZero(key);
        _requireNonZero(contentHash);
        if (_certificates[key].blockNumber != 0) revert CertificateExists(key);
        if (!tenancies.isActive(tenancyKey)) revert TenancyNotActive(tenancyKey);
        if (expiresAt <= block.timestamp) revert InvalidValidity(issuedAt, expiresAt);
        _checkWindow(tenancyKey, issuedAt, expiresAt);

        Certificate storage c = _certificates[key];
        c.tenancyKey = tenancyKey;
        c.contentHash = contentHash;
        c.issuedAt = issuedAt;
        c.expiresAt = expiresAt;
        c.blockNumber = block.number;

        emit CertificateIssued(key, tenancyKey, contentHash, issuedAt, expiresAt);
    }

    /**
     * @notice Revokes a VALID certificate. ISSUER or PLATFORM_ADMIN; allowed while paused. A
     *         certificate whose tenancy has ended already reads REVOKED and needs no transaction.
     * @param key The certificate key.
     * @param reasonCode A defined revocation reason code (contracts/REASON-CODES.md: 1, 2, 3 or 255);
     *        the free-text reason stays off chain.
     */
    function revokeCertificate(bytes32 key, uint8 reasonCode) external onlyIssuer {
        if (!_validRevokeReason(reasonCode)) revert InvalidReasonCode(reasonCode);
        Certificate storage c = _certificates[key];
        Status status = _status(c);
        if (status != Status.VALID) revert CertificateNotValid(key, status);
        c.revokedAt = uint64(block.timestamp);
        c.revokeReason = reasonCode;
        emit CertificateRevoked(key, reasonCode, msg.sender);
    }

    /**
     * @notice Imports a pre-chain certificate (§2 C10). Admin only; blocked while paused and, for
     *         good, once the registry has sealed imports. Its tenancy must be ACTIVE or ENDED on chain
     *         and the window rules of {issueCertificate} still apply (issued in the past, not before
     *         the tenancy's first day, not outliving its term), except that an imported certificate
     *         may already be expired or revoked. {provenanceOf} reports it as IMPORTED.
     * @param key The certificate key.
     * @param tenancyKey The tenancy key.
     * @param contentHash The salted content commitment.
     * @param issuedAt Historical issue time.
     * @param expiresAt Historical expiry time.
     * @param revokedAt Historical revocation time, or zero if it was never revoked.
     * @param revokeReason Revocation reason code (a defined one exactly when `revokedAt` is set).
     */
    function importCertificate(
        bytes32 key,
        bytes32 tenancyKey,
        bytes32 contentHash,
        uint64 issuedAt,
        uint64 expiresAt,
        uint64 revokedAt,
        uint8 revokeReason
    ) external whenNotPaused whenImportsOpen onlyAdmin {
        _requireNonZero(key);
        _requireNonZero(contentHash);
        if (_certificates[key].blockNumber != 0) revert CertificateExists(key);
        TenancyAttestation.Status tenancyStatus = tenancies.statusOf(tenancyKey);
        if (tenancyStatus != TenancyAttestation.Status.ACTIVE && tenancyStatus != TenancyAttestation.Status.ENDED) {
            revert TenancyNotAttested(tenancyKey);
        }
        // Checked against the agreed term, not an early end: a certificate cut short by an early
        // end was valid when issued, and reads REVOKED from that end onwards.
        _checkWindow(tenancyKey, issuedAt, expiresAt);
        if (revokedAt == 0) {
            if (revokeReason != 0) revert InvalidReasonCode(revokeReason);
        } else {
            if (!_validRevokeReason(revokeReason)) revert InvalidReasonCode(revokeReason);
            if (revokedAt < issuedAt || revokedAt >= expiresAt || revokedAt > block.timestamp) {
                revert InvalidRevocation(revokedAt);
            }
        }

        Certificate storage c = _certificates[key];
        c.tenancyKey = tenancyKey;
        c.contentHash = contentHash;
        c.issuedAt = issuedAt;
        c.expiresAt = expiresAt;
        c.revokedAt = revokedAt;
        c.revokeReason = revokeReason;
        c.imported = true;
        c.blockNumber = block.number;

        emit CertificateImported(key, tenancyKey, contentHash, issuedAt, expiresAt, revokedAt, revokeReason);
    }

    // ------------------------------------------------------------------- views

    /**
     * @notice Public verification: a free `view` call, no gas, no wallet. This is what the QR
     *         verification page (and any sceptical verifier) calls.
     * @param key The certificate key `keccak256("potvms:certificate:" ‖ verify_token)`.
     * @return status The derived status (UNKNOWN for an unknown key).
     * @return issuedAt Issue time (0 if unknown).
     * @return expiresAt Expiry time (0 if unknown).
     * @return blockNumber The block in which it was anchored (0 if unknown).
     */
    function verify(bytes32 key)
        external
        view
        returns (Status status, uint64 issuedAt, uint64 expiresAt, uint256 blockNumber)
    {
        Certificate storage c = _certificates[key];
        return (_status(c), c.issuedAt, c.expiresAt, c.blockNumber);
    }

    /**
     * @notice Who attested the certificate, for the public verification page next to {verify}:
     *         TWO_PARTY when it was issued (not imported) on a tenancy that its named tenant confirmed
     *         on chain; IMPORTED when the certificate or its tenancy is pre-chain history the admin
     *         imported; UNKNOWN when never anchored. A free view call.
     * @param key The certificate key.
     * @return The provenance.
     */
    function provenanceOf(bytes32 key) external view returns (Provenance) {
        Certificate storage c = _certificates[key];
        if (c.blockNumber == 0) return Provenance.UNKNOWN;
        if (c.imported || !tenancies.isTwoPartyAttested(c.tenancyKey)) return Provenance.IMPORTED;
        return Provenance.TWO_PARTY;
    }

    /// @notice The derived status of a certificate.
    /// @param key The certificate key.
    /// @return The status.
    function statusOf(bytes32 key) external view returns (Status) {
        return _status(_certificates[key]);
    }

    /// @notice The committed content and tenancy of a certificate, for integrity checks.
    /// @param key The certificate key.
    /// @return contentHash The content commitment (zero if unknown).
    /// @return tenancyKey The tenancy key (zero if unknown).
    function recordOf(bytes32 key) external view returns (bytes32 contentHash, bytes32 tenancyKey) {
        Certificate storage c = _certificates[key];
        return (c.contentHash, c.tenancyKey);
    }

    /// @notice The full stored record of a certificate (all zero if unknown).
    /// @param key The certificate key.
    /// @return The certificate record.
    function certificateOf(bytes32 key) external view returns (Certificate memory) {
        return _certificates[key];
    }

    // ---------------------------------------------------------------- internal

    /**
     * @notice Derives the status of a certificate at this block (§2 C11).
     * @param c The certificate.
     * @return The status.
     */
    function _status(Certificate storage c) private view returns (Status) {
        if (c.blockNumber == 0) return Status.UNKNOWN;
        if (c.revokedAt != 0) return Status.REVOKED;
        (, uint64 until) = tenancies.coverageEnd(c.tenancyKey);
        // Valid until the earlier of its own expiry and the instant its tenancy stops counting.
        uint64 validUntil = c.expiresAt < until ? c.expiresAt : until;
        if (block.timestamp < validUntil) return Status.VALID;
        // It expired before (or when) its tenancy stopped counting: a plain expiry. Otherwise the
        // tenancy's end came first and revoked it.
        return c.expiresAt <= until ? Status.EXPIRED : Status.REVOKED;
    }

    /**
     * @notice Reverts unless `issuedAt` is set and not in the future, not before the tenancy's first
     *         day, and `expiresAt` is after it and not after the end of the tenancy's agreed term.
     * @param tenancyKey The tenancy key.
     * @param issuedAt Issue time.
     * @param expiresAt Expiry time.
     */
    function _checkWindow(bytes32 tenancyKey, uint64 issuedAt, uint64 expiresAt) private view {
        if (issuedAt == 0 || issuedAt > block.timestamp || expiresAt <= issuedAt) {
            revert InvalidValidity(issuedAt, expiresAt);
        }
        uint64 startDate = tenancies.startDateOf(tenancyKey);
        if (issuedAt < startDate) revert IssuedBeforeTenancy(issuedAt, startDate);
        uint64 termEnd = tenancies.termEnd(tenancyKey);
        if (expiresAt > termEnd) revert CertificateOutlivesTenancy(expiresAt, termEnd);
    }

    /// @notice Whether `code` is a defined revocation reason (contracts/REASON-CODES.md).
    /// @param code The reason code.
    /// @return True for 1 TENANCY_ENDED, 2 ADDRESS_CHANGED, 3 ADMIN_REVOKED or 255 OTHER.
    function _validRevokeReason(uint8 code) private pure returns (bool) {
        return code == 1 || code == 2 || code == 3 || code == 255;
    }
}
