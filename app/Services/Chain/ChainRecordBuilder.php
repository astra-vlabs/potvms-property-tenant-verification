<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Crypto;
use App\Core\Keccak;

/**
 * Turns stored POTVMS rows into the RCS-1 records the chain commits to (CHAIN-ARCHITECTURE.md §3, §4),
 * derives their on-chain keys and values, and computes the §12 attestation digests. No DB access: the
 * caller passes rows as a repository returned them (SELECT * of the table is enough; see each method).
 *
 *   $record = $builder->tenancy($tenancyRow, $salt);           // decrypted, validated, salted record
 *   $commit = ChainRecordBuilder::commit($record);              // ['record', 'canonical', 'content_hash']
 *   $builder->encryptCanonical($commit['canonical']);           // what chain_anchors.canonical_encrypted keeps
 *   ChainRecordBuilder::proposalDigest(...)                     // what the tenant's confirmTenancy pins
 *
 * Rules carried from §4 and §12:
 *   - encrypted columns are DECRYPTED first (the Crypto keyring reads every current and previous key), so
 *     a key rotation never changes a commitment; HMAC lookup hashes are never part of a record;
 *   - values are committed exactly as stored (ids must already be lowercase UUIDs, RCS-1 rule 10; a row
 *     that breaks a schema rule throws ChainEncodingException and must be fixed, never coerced here);
 *   - status columns are not part of any commitment;
 *   - keys come from ids, and a certificate's from its verify token (C2), never from personal data.
 */
final class ChainRecordBuilder
{
    public function __construct(private readonly Crypto $crypto)
    {
    }

    // ------------------------------------------------------------------ records

    /**
     * @param array<string, mixed> $row properties: id, stand_number, address_encrypted, city, locality,
     *                                   property_type, occupancy_type, managed_by_institution_id
     * @return array<string, mixed>
     */
    public function property(array $row, string $salt): array
    {
        return RecordCanonicaliser::forProperty([
            'id' => self::value($row, 'id'),
            'stand' => self::value($row, 'stand_number'),
            'address' => $this->crypto->decrypt((string) self::value($row, 'address_encrypted')),
            'city' => self::value($row, 'city'),
            'locality' => self::value($row, 'locality'),
            'property_type' => self::value($row, 'property_type'),
            'occupancy_type' => self::value($row, 'occupancy_type'),
            'managed_by' => self::value($row, 'managed_by_institution_id'),
        ], $salt);
    }

    /**
     * @param array<string, mixed> $row tenancies: id, reference, property_id, unit_id, tenant_profile_id,
     *                                   landlord_institution_id, start_date, end_date
     * @return array<string, mixed>
     */
    public function tenancy(array $row, string $salt): array
    {
        return RecordCanonicaliser::forTenancy([
            'id' => self::value($row, 'id'),
            'reference' => self::value($row, 'reference'),
            'property_id' => self::value($row, 'property_id'),
            'unit_id' => self::value($row, 'unit_id'),
            'tenant_profile_id' => self::value($row, 'tenant_profile_id'),
            'landlord_institution_id' => self::value($row, 'landlord_institution_id'),
            'start_date' => self::value($row, 'start_date'),
            'end_date' => self::value($row, 'end_date'),
        ], $salt);
    }

    /**
     * What the certificate froze at issue (migration 132), never the live property or profile.
     *
     * @param array<string, mixed> $row certificates: id, reference, tenancy_id, tenant_profile_id,
     *        holder_name_encrypted, certified_address_encrypted, certified_city, certified_unit_label,
     *        disclose_address, issued_at, expires_at
     * @return array<string, mixed>
     */
    public function certificate(array $row, string $salt): array
    {
        return RecordCanonicaliser::forCertificate([
            'id' => self::value($row, 'id'),
            'reference' => self::value($row, 'reference'),
            'tenancy_id' => self::value($row, 'tenancy_id'),
            'tenant_profile_id' => self::value($row, 'tenant_profile_id'),
            'holder_name' => $this->decryptNullable(self::value($row, 'holder_name_encrypted')),
            'certified_address' => $this->decryptNullable(self::value($row, 'certified_address_encrypted')),
            'certified_city' => self::value($row, 'certified_city'),
            'certified_unit_label' => self::value($row, 'certified_unit_label'),
            'disclose_address' => self::value($row, 'disclose_address'),
            'issued_at' => self::value($row, 'issued_at'),
            'expires_at' => self::value($row, 'expires_at'),
        ], $salt);
    }

    /**
     * A zrp_request v2 record (CHAIN-ARCHITECTURE.md §18): the request and the people it covers, so the chain
     * pins who a grant is about, not only what it is for. Subjects are committed as "<kind>:<normalised
     * identifier>" from the encrypted identifier (never the lookup hash, which a pepper rotation changes),
     * whatever their status: the set the officer asked for. A subject without its encrypted identifier cannot
     * be committed ("field_type").
     *
     * @param array<string, mixed> $row investigative_access_requests: id, reference, officer_user_id,
     *        institution_id, docket_reference_encrypted, lawful_purpose_encrypted, requested_scope,
     *        requested_expires_at; and subjects (ChainRecordRepository::zrpSubjects: kind, identifier_encrypted)
     * @return array<string, mixed>
     */
    public function zrpRequest(array $row, string $salt): array
    {
        return RecordCanonicaliser::forZrpRequest([
            'id' => self::value($row, 'id'),
            'reference' => self::value($row, 'reference'),
            'officer_user_id' => self::value($row, 'officer_user_id'),
            'institution_id' => self::value($row, 'institution_id'),
            'docket_reference' => $this->crypto->decrypt((string) self::value($row, 'docket_reference_encrypted')),
            'lawful_purpose' => $this->crypto->decrypt((string) self::value($row, 'lawful_purpose_encrypted')),
            'requested_scope' => self::value($row, 'requested_scope'),
            'requested_expires_at' => self::value($row, 'requested_expires_at'),
            'subjects' => $this->zrpSubjects(self::value($row, 'subjects')),
        ], $salt);
    }

    /**
     * The commitment a zrp_request had under schema v1 (before §18): the same fields without `subjects`, "v": 1.
     * Only for re-checking anchors made before the schema changed (IntegrityChecker); nothing new is committed
     * under v1, and no attestation pins one (AnchorCalls refuses 'schema_superseded'). Built with the generic
     * RCS-1 canonicaliser, which writes exactly the bytes the v1 schema's canonicaliseRecord() wrote.
     *
     * @param array<string, mixed> $row as for zrpRequest() (subjects are ignored)
     */
    public function zrpRequestV1Commitment(array $row, string $salt): string
    {
        $record = $this->zrpRequest(['subjects' => []] + $row, $salt);
        unset($record['subjects']);
        $record['v'] = 1;

        return '0x' . Keccak::hash(RecordCanonicaliser::canonicalise($record));
    }

    /**
     * The committed form of a request's subject rows: "<kind>:<normalised identifier>".
     *
     * @return list<string>
     */
    public function zrpSubjects(mixed $subjects): array
    {
        if (!is_array($subjects)) {
            throw new ChainEncodingException('field_type', 'Field "subjects" is not a list of subject rows.');
        }
        $out = [];
        foreach ($subjects as $subject) {
            $kind = is_array($subject) ? ($subject['kind'] ?? null) : null;
            $encrypted = is_array($subject) ? ($subject['identifier_encrypted'] ?? null) : null;
            if (!in_array($kind, ['national_id', 'passport'], true) || !is_string($encrypted) || $encrypted === '') {
                throw new ChainEncodingException('field_type', 'Field "subjects" holds a subject without its identifier.');
            }
            $out[] = $kind . ':' . $this->crypto->decrypt($encrypted);
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $row institutions: id, code, type, access_level
     * @return array<string, mixed>
     */
    public function institution(array $row, string $salt): array
    {
        return RecordCanonicaliser::forInstitution([
            'id' => self::value($row, 'id'),
            'code' => self::value($row, 'code'),
            'type' => self::value($row, 'type'),
            'access_level' => self::value($row, 'access_level'),
        ], $salt);
    }

    /**
     * An audit_logs row, every column as stored (unsalted: only a batch's Merkle root goes on chain). Read
     * the row as bytes; stored text that is not UTF-8 is committed as {"bytes": hex} (§12, RCS-1).
     *
     * @param array<string, mixed> $row audit_logs: all 14 columns
     * @return array<string, mixed>
     */
    public function auditEntry(array $row): array
    {
        $fields = [];
        foreach (RecordCanonicaliser::fields(RecordCanonicaliser::TYPE_AUDIT_ENTRY) as $field) {
            $fields[$field] = self::value($row, $field);
        }

        return RecordCanonicaliser::forAuditEntry($fields);
    }

    /**
     * A record's canonical text and commitment.
     *
     * @param array<string, mixed> $record
     * @return array{record: array<string, mixed>, canonical: string, content_hash: string}
     */
    public static function commit(array $record): array
    {
        $canonical = RecordCanonicaliser::canonicaliseRecord($record);

        return [
            'record' => $record,
            'canonical' => $canonical,
            'content_hash' => RecordCanonicaliser::hashRecord($record),
        ];
    }

    /**
     * The canonical JSON as chain_anchors.canonical_encrypted keeps it (it holds personal data in clear).
     */
    public function encryptCanonical(string $canonical): string
    {
        return $this->crypto->encrypt($canonical);
    }

    /**
     * The canonical JSON back from chain_anchors.canonical_encrypted (for the advisory field diff, §9).
     */
    public function decryptCanonical(string $encrypted): string
    {
        return $this->crypto->decrypt($encrypted);
    }

    // ------------------------------------------------------------------ keys and on-chain values

    /**
     * keccak256("potvms:certificate:" ‖ verify token) from certificates.token_encrypted (C2).
     *
     * @param array<string, mixed> $row certificates: token_encrypted
     */
    public function certificateKey(array $row): string
    {
        return ChainKeys::certificateKey($this->crypto->decrypt((string) self::value($row, 'token_encrypted')));
    }

    /**
     * The occupancy space of a tenancy (C5): its unit, or the whole property.
     *
     * @param array<string, mixed> $row tenancies: property_id, unit_id
     */
    public static function spaceKey(array $row): string
    {
        $unit = self::value($row, 'unit_id');

        return ChainKeys::spaceKey((string) self::value($row, 'property_id'), $unit === null ? null : (string) $unit);
    }

    /**
     * [startDate, endDate] of a tenancy as the contract takes them: 00:00 Africa/Harare, 0 when open-ended.
     *
     * @param array<string, mixed> $row tenancies: start_date, end_date
     * @return array{0: int, 1: int}
     */
    public static function tenancyDates(array $row): array
    {
        $end = self::value($row, 'end_date');

        return [ChainKeys::dateToChain((string) self::value($row, 'start_date')), ChainKeys::dateToChain($end === null ? null : (string) $end)];
    }

    /**
     * [issuedAt, expiresAt] of a certificate in unix seconds (the stored Harare wall-clock times).
     *
     * @param array<string, mixed> $row certificates: issued_at, expires_at
     * @return array{0: int, 1: int}
     */
    public static function certificateWindow(array $row): array
    {
        return [
            ChainKeys::datetimeToChain((string) self::value($row, 'issued_at')),
            ChainKeys::datetimeToChain((string) self::value($row, 'expires_at')),
        ];
    }

    // ------------------------------------------------------------------ §12 attestation digests

    /**
     * TenancyAttestation.proposalDigest: keccak256(abi.encode(propertyKey, spaceKey, tenant, contentHash,
     * startDate, endDate)). The tenant's confirmTenancy(key, digest) pins exactly this proposal.
     */
    public static function proposalDigest(
        string $propertyKey,
        string $spaceKey,
        string $tenantAddress,
        string $contentHash,
        int $startDate,
        int $endDate,
    ): string {
        return Abi::keccakEncoded(
            ['bytes32', 'bytes32', 'address', 'bytes32', 'uint64', 'uint64'],
            [$propertyKey, $spaceKey, $tenantAddress, $contentHash, $startDate, $endDate],
        );
    }

    /**
     * The proposal digest of a tenancy row as POTVMS holds it (its own keys, dates and commitment).
     *
     * @param array<string, mixed> $row tenancies: property_id, unit_id, start_date, end_date
     */
    public static function tenancyProposalDigest(array $row, string $tenantAddress, string $contentHash): string
    {
        [$start, $end] = self::tenancyDates($row);

        return self::proposalDigest(
            ChainKeys::propertyKey((string) self::value($row, 'property_id')),
            self::spaceKey($row),
            $tenantAddress,
            $contentHash,
            $start,
            $end,
        );
    }

    /**
     * InvestigativeAccess.requestDigest: keccak256(abi.encode(officer, docketHash, scopeMask, expiresAt)),
     * the request as asked. The supervisor's decide(key, digest, …) pins exactly this request.
     */
    public static function requestDigest(string $officerAddress, string $docketHash, int $scopeMask, int $expiresAt): string
    {
        return Abi::keccakEncoded(['address', 'bytes32', 'uint8', 'uint64'], [$officerAddress, $docketHash, $scopeMask, $expiresAt]);
    }

    /**
     * The request digest of an investigative_access_requests row. $docketHash is the request's salted
     * content commitment (the zrp_request record hash), which requestAccess takes as its docketHash.
     *
     * @param array<string, mixed> $row investigative_access_requests: requested_scope, requested_expires_at
     */
    public static function zrpRequestDigest(array $row, string $officerAddress, string $docketHash): string
    {
        return self::requestDigest(
            $officerAddress,
            $docketHash,
            ChainKeys::scopeMask((string) self::value($row, 'requested_scope')),
            ChainKeys::datetimeToChain((string) self::value($row, 'requested_expires_at')),
        );
    }

    // ------------------------------------------------------------------ internals

    /**
     * @param array<string, mixed> $row
     */
    private static function value(array $row, string $column): mixed
    {
        if (!array_key_exists($column, $row)) {
            throw new ChainEncodingException('missing_field', 'The row has no column "' . $column . '".');
        }

        return $row[$column];
    }

    private function decryptNullable(mixed $payload): ?string
    {
        return $payload === null ? null : $this->crypto->decrypt((string) $payload);
    }
}
