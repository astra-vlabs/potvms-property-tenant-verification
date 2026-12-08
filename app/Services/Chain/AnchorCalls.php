<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Repositories\ChainAccountRepository;
use App\Repositories\ChainAnchorRepository;
use App\Repositories\ChainRecordRepository;

/**
 * What each chain action writes (docs/CHAIN-ARCHITECTURE.md §5, §12, §15, §16): from a stored POTVMS row, the
 * record key, the salted commitment (when the action commits content), the attestation digest a signer pins,
 * and the contract call's arguments in ABI order. AnchorService::prepare() turns the result into a
 * chain_anchors row with the PHP-encoded calldata (review F5); this class never writes.
 *
 * Rows are re-read here through ChainRecordRepository by the id the caller passes, inside the caller's
 * transaction, so a commitment always hashes the stored columns (a caller's partial or stale array cannot
 * change what is committed). Account-level actions take the chain_accounts row itself (id, address).
 *
 * Pinned commitments (§12 F1: the signer signs what the page showed): an endorsement, a tenancy
 * confirmation and a ZRP decision pin the commitment already CONFIRMED on chain for that record. It is
 * recomputed from the row as stored now with that commitment's salt; if the row no longer hashes to it,
 * the record changed since it was anchored (a legitimate edit needs a recommit first) and nothing is prepared.
 *
 * $opts per action (anything else is ignored):
 *   grant_role          role (int, ReasonCodes::ROLE_*, not NONE/PLATFORM_ADMIN), institution_id (?string),
 *                       access_level (int)
 *   import_property     manager (?address), endorsed (bool)
 *   recommit_property   reset_endorsement (bool, default false)
 *   transfer_management new_manager (address)
 *   reject_tenancy      reason_hash (?bytes32, default zero: the reason text stays off chain)
 *   end_tenancy         reason_code (ReasonCodes::TENANCY_END)
 *   import_tenancy      tenant (?address), ended_at (unix, default 0), end_reason (int, default 0)
 *   revoke_certificate  reason_code (ReasonCodes::CERTIFICATE_REVOKE)
 *   import_certificate  revoked_at (unix, default 0), revoke_reason (int, default 0)
 *   decide_access       approved (bool), approved_scope (list|string, when approved), expires_at ('Y-m-d H:i:s',
 *                       when approved: an earlier expiry than requested narrows it)
 *   extend_access       expires_at ('Y-m-d H:i:s')
 */
final class AnchorCalls
{
    public const ZERO_BYTES32 = '0x0000000000000000000000000000000000000000000000000000000000000000';
    public const ZERO_ADDRESS = '0x0000000000000000000000000000000000000000';

    /** The actions that put a record's content commitment on chain, per record type. */
    public const COMMITTING = [
        'institution' => [ChainActions::COMMIT_INSTITUTION],
        'property' => [ChainActions::ANCHOR_PROPERTY, ChainActions::IMPORT_PROPERTY, ChainActions::RECOMMIT_PROPERTY],
        'tenancy' => [ChainActions::PROPOSE_TENANCY, ChainActions::IMPORT_TENANCY, ChainActions::RENEW_TENANCY],
        'certificate' => [ChainActions::ISSUE_CERTIFICATE, ChainActions::IMPORT_CERTIFICATE],
        'zrp_request' => [ChainActions::REQUEST_ACCESS],
    ];

    public function __construct(
        private readonly ChainRecordRepository $records,
        private readonly ChainRecordBuilder $builder,
        private readonly ChainAnchorRepository $anchors,
        private readonly ChainAccountRepository $accounts,
        private readonly StandHasher $stands,
    ) {
    }

    /**
     * @param array<string, mixed> $recordRow the record (at least its id; account actions: the binding row)
     * @param string|null $actorWallet the acting user's linked wallet (lowercase), required for Path A
     * @param array<string, mixed> $opts see the class comment
     * @return array{record_type: string, record_id: string, record_key: string, content_hash: string|null,
     *     salt: string|null, canonical: string|null, expected_digest: string|null, args: array<int, mixed>}
     * @throws AnchorRefusedException
     */
    public function build(string $action, array $recordRow, ?string $actorWallet, array $opts = []): array
    {
        $spec = ChainActions::describe($action);
        if ($spec['signing_path'] === 'A' && $actorWallet === null) {
            throw new AnchorRefusedException('wallet_unbound');
        }
        try {
            return match ($spec['record_type']) {
                'account' => $this->account($action, $recordRow, $opts),
                'institution' => $this->institution($action, $this->row('institution', $recordRow)),
                'property' => $this->property($action, $this->row('property', $recordRow), $opts),
                'tenancy' => $this->tenancy($action, $this->row('tenancy', $recordRow), (string) $actorWallet, $opts),
                'certificate' => $this->certificate($action, $this->row('certificate', $recordRow), $opts),
                'zrp_request' => $this->zrp($action, $this->row('zrp_request', $recordRow), (string) $actorWallet, $opts),
                default => throw new AnchorRefusedException('unsupported', 'Audit batches are anchored by AuditBatchService.'),
            };
        } catch (ChainEncodingException $e) {
            throw new AnchorRefusedException('unencodable', 'The record cannot be encoded for the chain (' . $e->reason . ').');
        }
    }

    // ------------------------------------------------------------------ per record type

    /**
     * @param array<string, mixed> $row chain_accounts: id, address
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function account(string $action, array $row, array $opts): array
    {
        $address = strtolower((string) ($row['address'] ?? ''));
        $id = (string) ($row['id'] ?? '');
        if (!Abi::isAddress($address) || $id === '') {
            throw new AnchorRefusedException('record_missing', 'An account action needs the binding row (id, address).');
        }
        $args = match ($action) {
            ChainActions::GRANT_ROLE => $this->grantArgs($address, $opts),
            ChainActions::REVOKE_ROLE => [$address],
            ChainActions::SEAL_IMPORTS => [],
            default => throw new AnchorRefusedException('unsupported'),
        };

        return self::draft('account', $id, ChainActions::addressKey($address), $args);
    }

    /**
     * @param array<string, mixed> $opts
     * @return array<int, mixed>
     */
    private function grantArgs(string $address, array $opts): array
    {
        $role = $opts['role'] ?? null;
        if (!is_int($role) || $role <= ReasonCodes::ROLE_PLATFORM_ADMIN || !isset(ReasonCodes::ROLES[$role])) {
            throw new AnchorRefusedException('invalid_option', 'A role grant needs a role other than NONE and PLATFORM_ADMIN.');
        }
        $institution = $opts['institution_id'] ?? null;
        $level = $opts['access_level'] ?? 0;
        if (($institution !== null && !is_string($institution)) || !is_int($level) || $level < 0 || $level > 4) {
            throw new AnchorRefusedException('invalid_option', 'A role grant needs an institution id (or none) and an access level 0-4.');
        }

        return [$address, $role, $institution === null ? self::ZERO_BYTES32 : ChainKeys::institutionKey($institution), $level];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function institution(string $action, array $row): array
    {
        $key = ChainKeys::institutionKey((string) $row['id']);
        $commit = ChainRecordBuilder::commit($this->builder->institution($row, RecordCanonicaliser::newSalt()));

        return self::draft('institution', (string) $row['id'], $key, [$key, $commit['content_hash']], $commit);
    }

    /**
     * @param array<string, mixed> $row ChainRecordRepository::property
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function property(string $action, array $row, array $opts): array
    {
        $id = (string) $row['id'];
        $key = ChainKeys::propertyKey($id);
        $stand = $this->stands->forRow($row);
        $fresh = fn (): array => ChainRecordBuilder::commit($this->builder->property($row, RecordCanonicaliser::newSalt()));

        switch ($action) {
            case ChainActions::ANCHOR_PROPERTY:
                $commit = $fresh();

                return self::draft('property', $id, $key, [$key, $stand, $commit['content_hash']], $commit);
            case ChainActions::IMPORT_PROPERTY:
                $commit = $fresh();
                $manager = self::optionalAddress($opts['manager'] ?? null, 'manager');

                return self::draft('property', $id, $key, [
                    $key, $stand, $commit['content_hash'], $manager ?? self::ZERO_ADDRESS, (bool) ($opts['endorsed'] ?? false),
                ], $commit);
            case ChainActions::RECOMMIT_PROPERTY:
                $commit = $fresh();

                return self::draft('property', $id, $key, [
                    $key, $stand, $commit['content_hash'], (bool) ($opts['reset_endorsement'] ?? false),
                ], $commit);
            case ChainActions::ENDORSE_PROPERTY:
                // The council pins the stand hash and the commitment the chain holds (§12 F1).
                $pinned = $this->pinned('property', $id, fn (string $salt): array => $this->builder->property($row, $salt));
                $content = (string) $pinned['content_hash'];

                return self::draft('property', $id, $key, [$key, $stand, $content], null, ['content_hash' => $content]);
            case ChainActions::TRANSFER_MANAGEMENT:
                $manager = self::optionalAddress($opts['new_manager'] ?? null, 'new_manager');
                if ($manager === null) {
                    throw new AnchorRefusedException('invalid_option', 'A management transfer needs the new manager\'s wallet.');
                }

                return self::draft('property', $id, $key, [$key, $manager]);
        }

        throw new AnchorRefusedException('unsupported');
    }

    /**
     * @param array<string, mixed> $row ChainRecordRepository::tenancy (with tenant_user_id)
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function tenancy(string $action, array $row, string $actorWallet, array $opts): array
    {
        $id = (string) $row['id'];
        $key = ChainKeys::tenancyKey($id);
        $propertyKey = ChainKeys::propertyKey((string) $row['property_id']);
        $space = ChainRecordBuilder::spaceKey($row);
        [$start, $end] = ChainRecordBuilder::tenancyDates($row);
        $fresh = fn (): array => ChainRecordBuilder::commit($this->builder->tenancy($row, RecordCanonicaliser::newSalt()));

        switch ($action) {
            case ChainActions::PROPOSE_TENANCY:
                $tenant = $this->counterpartyWallet($row['tenant_user_id'] ?? null, ReasonCodes::ROLE_TENANT);
                $commit = $fresh();
                $digest = ChainRecordBuilder::proposalDigest($propertyKey, $space, $tenant, $commit['content_hash'], $start, $end);

                return self::draft('tenancy', $id, $key, [$key, $propertyKey, $space, $tenant, $commit['content_hash'], $start, $end], $commit, [
                    'expected_digest' => $digest,
                ]);
            case ChainActions::CONFIRM_TENANCY:
                // The tenant pins the proposal exactly as POTVMS holds it now, naming their own wallet (§12 F1).
                $proposal = $this->pinned(
                    'tenancy',
                    $id,
                    fn (string $salt): array => $this->builder->tenancy($row, $salt),
                    [ChainActions::PROPOSE_TENANCY],
                );
                $content = (string) $proposal['content_hash'];
                $digest = ChainRecordBuilder::tenancyProposalDigest($row, $actorWallet, $content);
                if ($proposal['expected_digest'] !== null && $digest !== strtolower((string) $proposal['expected_digest'])) {
                    throw new AnchorRefusedException('proposal_mismatch');
                }

                return self::draft('tenancy', $id, $key, [$key, $digest], null, ['content_hash' => $content, 'expected_digest' => $digest]);
            case ChainActions::REJECT_TENANCY:
                $reason = $opts['reason_hash'] ?? self::ZERO_BYTES32;
                if (!is_string($reason) || !Abi::isBytes32($reason)) {
                    throw new AnchorRefusedException('invalid_option', 'A rejection reason hash is 32 bytes of hex.');
                }

                return self::draft('tenancy', $id, $key, [$key, strtolower($reason)]);
            case ChainActions::END_TENANCY:
                $code = $opts['reason_code'] ?? null;
                if (!is_int($code) || !ReasonCodes::isTenancyEndReason($code)) {
                    throw new AnchorRefusedException('invalid_option', 'Ending a tenancy needs a defined reason code.');
                }

                return self::draft('tenancy', $id, $key, [$key, $code]);
            case ChainActions::RENEW_TENANCY:
                $commit = $fresh();

                return self::draft('tenancy', $id, $key, [$key, $commit['content_hash'], $end], $commit);
            case ChainActions::IMPORT_TENANCY:
                $commit = $fresh();
                $tenant = self::optionalAddress($opts['tenant'] ?? null, 'tenant');
                $endedAt = $opts['ended_at'] ?? 0;
                $reason = $opts['end_reason'] ?? 0;
                if (!is_int($endedAt) || $endedAt < 0 || !is_int($reason) || ($reason !== 0 && !ReasonCodes::isTenancyEndReason($reason))) {
                    throw new AnchorRefusedException('invalid_option', 'An imported end needs a time and a defined reason code.');
                }

                return self::draft('tenancy', $id, $key, [[
                    'key' => $key, 'propertyKey' => $propertyKey, 'spaceKey' => $space, 'tenant' => $tenant ?? self::ZERO_ADDRESS,
                    'contentHash' => $commit['content_hash'], 'startDate' => $start, 'endDate' => $end, 'endedAt' => $endedAt,
                    'endReason' => $reason,
                ]], $commit);
        }

        throw new AnchorRefusedException('unsupported');
    }

    /**
     * @param array<string, mixed> $row ChainRecordRepository::certificate (with token_encrypted)
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function certificate(string $action, array $row, array $opts): array
    {
        $id = (string) $row['id'];
        $key = $this->builder->certificateKey($row);
        $tenancyKey = ChainKeys::tenancyKey((string) $row['tenancy_id']);

        switch ($action) {
            case ChainActions::ISSUE_CERTIFICATE:
                $commit = ChainRecordBuilder::commit($this->builder->certificate($row, RecordCanonicaliser::newSalt()));
                [$issuedAt, $expiresAt] = ChainRecordBuilder::certificateWindow($row);

                return self::draft('certificate', $id, $key, [$key, $tenancyKey, $commit['content_hash'], $issuedAt, $expiresAt], $commit);
            case ChainActions::REVOKE_CERTIFICATE:
                $code = $opts['reason_code'] ?? null;
                if (!is_int($code) || !ReasonCodes::isCertificateRevokeReason($code)) {
                    throw new AnchorRefusedException('invalid_option', 'Revoking a certificate needs a defined reason code.');
                }

                return self::draft('certificate', $id, $key, [$key, $code]);
            case ChainActions::IMPORT_CERTIFICATE:
                $commit = ChainRecordBuilder::commit($this->builder->certificate($row, RecordCanonicaliser::newSalt()));
                [$issuedAt, $expiresAt] = ChainRecordBuilder::certificateWindow($row);
                $revokedAt = $opts['revoked_at'] ?? 0;
                $reason = $opts['revoke_reason'] ?? 0;
                $validReason = is_int($reason) && ($reason === 0 || ReasonCodes::isCertificateRevokeReason($reason));
                if (!is_int($revokedAt) || $revokedAt < 0 || !$validReason) {
                    throw new AnchorRefusedException('invalid_option', 'An imported revocation needs a time and a defined reason code.');
                }

                return self::draft('certificate', $id, $key, [
                    $key, $tenancyKey, $commit['content_hash'], $issuedAt, $expiresAt, $revokedAt, $reason,
                ], $commit);
        }

        throw new AnchorRefusedException('unsupported');
    }

    /**
     * @param array<string, mixed> $row ChainRecordRepository::zrpRequest
     * @param array<string, mixed> $opts
     * @return array<string, mixed>
     */
    private function zrp(string $action, array $row, string $actorWallet, array $opts): array
    {
        $id = (string) $row['id'];
        $key = ChainKeys::zrpRequestKey($id);

        switch ($action) {
            case ChainActions::REQUEST_ACCESS:
                // The docket commitment is the request's salted record hash (§4): the docket number never leaves MySQL.
                $commit = ChainRecordBuilder::commit($this->builder->zrpRequest($row, RecordCanonicaliser::newSalt()));
                $scope = ChainKeys::scopeMask((string) $row['requested_scope']);
                $expiry = ChainKeys::datetimeToChain((string) $row['requested_expires_at']);
                $digest = ChainRecordBuilder::requestDigest($actorWallet, $commit['content_hash'], $scope, $expiry);

                return self::draft('zrp_request', $id, $key, [$key, $commit['content_hash'], $scope, $expiry], $commit, [
                    'expected_digest' => $digest,
                ]);
            case ChainActions::DECIDE_ACCESS:
                // The supervisor pins the request as the officer made it (§12 F1: requestDigestOf on chain).
                $request = $this->pinned('zrp_request', $id, fn (string $salt): array => $this->builder->zrpRequest($row, $salt));
                $digest = strtolower((string) $request['expected_digest']);
                if (!Abi::isBytes32($digest)) {
                    throw new AnchorRefusedException('not_on_chain');
                }
                $approved = $opts['approved'] ?? null;
                if (!is_bool($approved)) {
                    throw new AnchorRefusedException('invalid_option', 'A decision is an approval or a denial.');
                }
                if (!$approved) {
                    return self::draft('zrp_request', $id, $key, [$key, $digest, false, 0, 0], null, ['expected_digest' => $digest]);
                }
                $requested = ChainKeys::scopeMask((string) $row['requested_scope']);
                $scope = $opts['approved_scope'] ?? null;
                $mask = is_string($scope) || is_array($scope) ? ChainKeys::scopeMask($scope) : 0;
                if ($mask === 0 || ($mask & ~$requested) !== 0) {
                    throw new AnchorRefusedException('invalid_option', 'The approved scope must be a non-empty part of the requested scope.');
                }
                $requestedExpiry = ChainKeys::datetimeToChain((string) $row['requested_expires_at']);
                $expiry = $this->datetimeOption($opts['expires_at'] ?? null);
                $narrowed = $expiry !== null && $expiry < $requestedExpiry ? $expiry : 0;

                return self::draft('zrp_request', $id, $key, [$key, $digest, true, $mask, $narrowed], null, ['expected_digest' => $digest]);
            case ChainActions::EXTEND_ACCESS:
                $expiry = $this->datetimeOption($opts['expires_at'] ?? null);
                if ($expiry === null) {
                    throw new AnchorRefusedException('invalid_option', 'An extension needs the new expiry.');
                }

                return self::draft('zrp_request', $id, $key, [$key, $expiry]);
            case ChainActions::REVOKE_ACCESS:
            case ChainActions::EXPIRE_ACCESS:
                return self::draft('zrp_request', $id, $key, [$key]);
        }

        throw new AnchorRefusedException('unsupported');
    }

    // ------------------------------------------------------------------ helpers

    /**
     * The stored row of a record type, by the id the caller passed.
     *
     * @param array<string, mixed> $given
     * @return array<string, mixed>
     */
    private function row(string $type, array $given): array
    {
        $id = $given['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new AnchorRefusedException('record_missing', 'The record row needs its id.');
        }
        $row = match ($type) {
            'institution' => $this->records->institution($id),
            'property' => $this->records->property($id),
            'tenancy' => $this->records->tenancy($id),
            'certificate' => $this->records->certificate($id),
            'zrp_request' => $this->records->zrpRequest($id),
        };
        if ($row === null) {
            throw new AnchorRefusedException('record_missing');
        }

        return $row;
    }

    /**
     * The confirmed commitment of a record that the current row still hashes to (§12 F1).
     *
     * @param callable(string): array<string, mixed> $rebuild the record with a given salt
     * @param list<string>|null $actions the committing actions to consider (default: every one of the type)
     * @return array<string, mixed> the commitment's anchor row
     */
    private function pinned(string $type, string $id, callable $rebuild, ?array $actions = null): array
    {
        $anchor = $this->anchors->latestConfirmedCommitmentOf($type, $id, $actions ?? self::COMMITTING[$type]);
        if ($anchor === null) {
            throw new AnchorRefusedException('not_on_chain');
        }
        // A commitment under an older schema pins less than an attestation must (a zrp_request v1 never pinned its
        // subjects, CHAIN-ARCHITECTURE.md §18): nobody attests to it any more.
        if ((int) ($anchor['schema_version'] ?? 1) < RecordCanonicaliser::versionOf($type)) {
            throw new AnchorRefusedException('schema_superseded');
        }
        try {
            $recomputed = ChainRecordBuilder::commit($rebuild((string) $anchor['salt']))['content_hash'];
        } catch (ChainEncodingException) {
            throw new AnchorRefusedException('record_changed');
        }
        if ($recomputed !== strtolower((string) $anchor['content_hash'])) {
            throw new AnchorRefusedException('record_changed');
        }

        return $anchor;
    }

    /**
     * The linked wallet of the other party a call names, which must already hold $role on chain.
     */
    private function counterpartyWallet(mixed $userId, int $role): string
    {
        $binding = is_string($userId) ? $this->accounts->findByUser($userId) : null;
        if ($binding === null) {
            throw new AnchorRefusedException('counterparty_unbound');
        }
        if ((int) $binding['chain_role'] !== $role) {
            throw new AnchorRefusedException('counterparty_role_pending');
        }

        return strtolower((string) $binding['address']);
    }

    private static function optionalAddress(mixed $value, string $name): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || !Abi::isAddress($value)) {
            throw new AnchorRefusedException('invalid_option', '"' . $name . '" must be a wallet address.');
        }

        return strtolower($value);
    }

    private function datetimeOption(mixed $value): ?int
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || ChainKeys::parseDatetime($value) === null) {
            throw new AnchorRefusedException('invalid_option', 'An expiry is a "Y-m-d H:i:s" time.');
        }

        return ChainKeys::datetimeToChain($value);
    }

    /**
     * @param array<int, mixed> $args
     * @param array{record: array<string, mixed>, canonical: string, content_hash: string}|null $commit
     * @param array{content_hash?: string, expected_digest?: string} $extra a pinned commitment or a digest
     * @return array{record_type: string, record_id: string, record_key: string, content_hash: string|null,
     *     salt: string|null, canonical: string|null, expected_digest: string|null, args: array<int, mixed>}
     */
    private static function draft(string $type, string $id, string $key, array $args, ?array $commit = null, array $extra = []): array
    {
        return array_replace([
            'record_type' => $type,
            'record_id' => $id,
            'record_key' => strtolower($key),
            'content_hash' => $commit['content_hash'] ?? null,
            'salt' => $commit === null ? null : (string) $commit['record']['salt'],
            'canonical' => $commit['canonical'] ?? null,
            'expected_digest' => null,
            'args' => $args,
        ], $extra);
    }
}
