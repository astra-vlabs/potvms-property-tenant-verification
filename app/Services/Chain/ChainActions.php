<?php

declare(strict_types=1);

namespace App\Services\Chain;

/**
 * The vocabulary of chain_anchors.action (VARCHAR 24): one intended chain write, the contract function
 * that performs it, the event that confirms it, the record type it concerns and who signs it
 * (CHAIN-ARCHITECTURE.md §6: A = the person's wallet through MetaMask, B = the system through the
 * bridge). The indexer settles an anchor from contract_name / function_name / record_key, so these
 * names are for PHP and the UI; ChainSyncService maps a confirmed action to its domain effect.
 *
 * Record types follow the chk_chain_anchors_type constraint. Registry-wide operations (role grants and
 * sealImports) are recorded against the 'account' whose wallet they concern (the admin's for the seal),
 * with record_key = that address as a 32-byte word (the event carries no record key for them).
 */
final class ChainActions
{
    public const COMMIT_INSTITUTION = 'commit_institution';
    public const GRANT_ROLE = 'grant_role';
    public const REVOKE_ROLE = 'revoke_role';
    public const SEAL_IMPORTS = 'seal_imports';
    public const ANCHOR_PROPERTY = 'anchor_property';
    public const IMPORT_PROPERTY = 'import_property';
    public const ENDORSE_PROPERTY = 'endorse_property';
    public const RECOMMIT_PROPERTY = 'recommit_property';
    public const TRANSFER_MANAGEMENT = 'transfer_management';
    public const PROPOSE_TENANCY = 'propose_tenancy';
    public const CONFIRM_TENANCY = 'confirm_tenancy';
    public const REJECT_TENANCY = 'reject_tenancy';
    public const END_TENANCY = 'end_tenancy';
    public const RENEW_TENANCY = 'renew_tenancy';
    public const IMPORT_TENANCY = 'import_tenancy';
    public const ISSUE_CERTIFICATE = 'issue_certificate';
    public const REVOKE_CERTIFICATE = 'revoke_certificate';
    public const IMPORT_CERTIFICATE = 'import_certificate';
    public const ANCHOR_AUDIT_BATCH = 'anchor_audit_batch';
    public const REQUEST_ACCESS = 'request_access';
    public const DECIDE_ACCESS = 'decide_access';
    public const EXTEND_ACCESS = 'extend_access';
    public const REVOKE_ACCESS = 'revoke_access';
    public const EXPIRE_ACCESS = 'expire_access';

    /**
     * action => [contract, function, confirming event, record type, signing path].
     */
    public const MAP = [
        self::COMMIT_INSTITUTION => ['POTVMSRegistry', 'commitInstitution', 'InstitutionCommitted', 'institution', 'B'],
        self::GRANT_ROLE => ['POTVMSRegistry', 'grantRole', 'RoleGranted', 'account', 'B'],
        self::REVOKE_ROLE => ['POTVMSRegistry', 'revokeRole', 'RoleRevoked', 'account', 'B'],
        self::SEAL_IMPORTS => ['POTVMSRegistry', 'sealImports', 'ImportsSealed', 'account', 'B'],
        self::ANCHOR_PROPERTY => ['PropertyAnchor', 'anchorProperty', 'PropertyAnchored', 'property', 'A'],
        self::IMPORT_PROPERTY => ['PropertyAnchor', 'importProperty', 'PropertyImported', 'property', 'B'],
        self::ENDORSE_PROPERTY => ['PropertyAnchor', 'endorseProperty', 'PropertyEndorsed', 'property', 'A'],
        self::RECOMMIT_PROPERTY => ['PropertyAnchor', 'recommit', 'PropertyRecommitted', 'property', 'A'],
        self::TRANSFER_MANAGEMENT => ['PropertyAnchor', 'transferManagement', 'ManagementTransferred', 'property', 'A'],
        self::PROPOSE_TENANCY => ['TenancyAttestation', 'proposeTenancy', 'TenancyProposed', 'tenancy', 'A'],
        self::CONFIRM_TENANCY => ['TenancyAttestation', 'confirmTenancy', 'TenancyConfirmed', 'tenancy', 'A'],
        self::REJECT_TENANCY => ['TenancyAttestation', 'rejectTenancy', 'TenancyRejected', 'tenancy', 'A'],
        self::END_TENANCY => ['TenancyAttestation', 'endTenancy', 'TenancyEnded', 'tenancy', 'A'],
        self::RENEW_TENANCY => ['TenancyAttestation', 'recommit', 'TenancyRecommitted', 'tenancy', 'A'],
        self::IMPORT_TENANCY => ['TenancyAttestation', 'importTenancy', 'TenancyImported', 'tenancy', 'B'],
        self::ISSUE_CERTIFICATE => ['CertificateRegistry', 'issueCertificate', 'CertificateIssued', 'certificate', 'B'],
        self::REVOKE_CERTIFICATE => ['CertificateRegistry', 'revokeCertificate', 'CertificateRevoked', 'certificate', 'B'],
        self::IMPORT_CERTIFICATE => ['CertificateRegistry', 'importCertificate', 'CertificateImported', 'certificate', 'B'],
        self::ANCHOR_AUDIT_BATCH => ['AuditAnchor', 'anchorBatch', 'BatchAnchored', 'audit_batch', 'B'],
        self::REQUEST_ACCESS => ['InvestigativeAccess', 'requestAccess', 'AccessRequested', 'zrp_request', 'A'],
        self::DECIDE_ACCESS => ['InvestigativeAccess', 'decide', 'AccessDecided', 'zrp_request', 'A'],
        self::EXTEND_ACCESS => ['InvestigativeAccess', 'extend', 'AccessExtended', 'zrp_request', 'A'],
        self::REVOKE_ACCESS => ['InvestigativeAccess', 'revoke', 'AccessRevoked', 'zrp_request', 'A'],
        self::EXPIRE_ACCESS => ['InvestigativeAccess', 'expire', 'AccessExpired', 'zrp_request', 'B'],
    ];

    /**
     * @return array{contract: string, function: string, event: string, record_type: string, signing_path: string}
     */
    public static function describe(string $action): array
    {
        if (!isset(self::MAP[$action])) {
            throw new \InvalidArgumentException('Unknown chain action "' . $action . '".');
        }
        [$contract, $function, $event, $recordType, $path] = self::MAP[$action];

        return ['contract' => $contract, 'function' => $function, 'event' => $event, 'record_type' => $recordType, 'signing_path' => $path];
    }

    /**
     * The 32-byte word of an address (left-padded), used as record_key for account-level anchors.
     */
    public static function addressKey(string $address): string
    {
        return '0x' . str_repeat('0', 24) . substr(Abi::normaliseAddress($address), 2);
    }
}
