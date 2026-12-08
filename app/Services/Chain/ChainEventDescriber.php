<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\Chart;

/**
 * One contract event in words for the block explorer (prompt "Embedded Block Explorer"): who did what to which
 * record, e.g. "Tenant A (Tendai Moyo) confirmed tenancy TN-DEMO-0001", from the indexed event (chain_events),
 * the anchor POTVMS prepared for its transaction, the wallet's POTVMS account (chain_accounts) and the record's
 * human reference. Pure: the caller resolves wallets and references first (ChainExplorerService).
 *
 * Honest labels (docs/CHAIN-ARCHITECTURE.md §2 C10, §15 F1):
 *  - 'imported': a pre-chain record the administrator brought on chain (import*), never a two-party act;
 *  - 'demo': sent by a wallet the demo seed linked with a published development key: a demo re-enactment by
 *    whoever runs the demo, not the person's own act;
 *  - 'unprepared': a transaction POTVMS never prepared (no anchor holds its hash): an integrity anomaly, unless
 *    it is the permissionless ZRP expiry housekeeping.
 *
 * An actor is ['address', 'label', 'name', 'org', 'role', 'binding', 'system', 'text'] (actor()).
 */
final class ChainEventDescriber
{
    /** What each anchor action does, for the health dashboard's tables (chain_anchors.action). */
    public const ACTIONS = [
        ChainActions::COMMIT_INSTITUTION => 'Institution committed',
        ChainActions::GRANT_ROLE => 'Role granted',
        ChainActions::REVOKE_ROLE => 'Role revoked',
        ChainActions::SEAL_IMPORTS => 'Imports sealed',
        ChainActions::ANCHOR_PROPERTY => 'Property anchored',
        ChainActions::IMPORT_PROPERTY => 'Property imported',
        ChainActions::ENDORSE_PROPERTY => 'Council endorsement',
        ChainActions::RECOMMIT_PROPERTY => 'Property re-committed',
        ChainActions::TRANSFER_MANAGEMENT => 'Management transferred',
        ChainActions::PROPOSE_TENANCY => 'Tenancy proposed',
        ChainActions::CONFIRM_TENANCY => 'Tenancy confirmed',
        ChainActions::REJECT_TENANCY => 'Tenancy rejected',
        ChainActions::END_TENANCY => 'Tenancy ended',
        ChainActions::RENEW_TENANCY => 'Tenancy renewed',
        ChainActions::IMPORT_TENANCY => 'Tenancy imported',
        ChainActions::ISSUE_CERTIFICATE => 'Certificate issued',
        ChainActions::REVOKE_CERTIFICATE => 'Certificate revoked',
        ChainActions::IMPORT_CERTIFICATE => 'Certificate imported',
        ChainActions::ANCHOR_AUDIT_BATCH => 'Audit batch anchored',
        ChainActions::REQUEST_ACCESS => 'ZRP access requested',
        ChainActions::DECIDE_ACCESS => 'ZRP access decided',
        ChainActions::EXTEND_ACCESS => 'ZRP access extended',
        ChainActions::REVOKE_ACCESS => 'ZRP access revoked',
        ChainActions::EXPIRE_ACCESS => 'ZRP access expired',
    ];

    /** Record types in words (chain_anchors.record_type). */
    public const TYPES = [
        'property' => 'property',
        'tenancy' => 'tenancy',
        'certificate' => 'certificate',
        'zrp_request' => 'ZRP request',
        'institution' => 'institution',
        'audit_batch' => 'audit batch',
        'account' => 'account',
    ];

    /** Arguments that are dates on chain (unix seconds; 0 = none). */
    private const DATE_ARGS = ['startDate', 'endDate', 'issuedAt', 'expiresAt', 'endedAt', 'revokedAt', 'previousEndDate',
        'previousExpiresAt'];

    public static function actionLabel(string $action): string
    {
        return self::ACTIONS[$action] ?? ucfirst(str_replace('_', ' ', $action));
    }

    /**
     * A wallet as the explorer names it: the §10 demo label ("Tenant A") or the on-chain role in words, with the
     * POTVMS account's name and institution when the wallet is linked; the deployer wallet signing for the system
     * is "POTVMS system".
     *
     * @param array<string, mixed>|null $account ChainExplorerRepository::accountsByAddress() row
     * @return array{address: string, label: string, name: string|null, org: string|null, role: string|null,
     *     binding: string|null, system: bool, text: string}
     */
    public static function actor(string $address, ?array $account, ?string $demoLabel, ?int $chainRole, bool $system): array
    {
        $address = strtolower($address);
        if ($system) {
            return [
                'address' => $address,
                'label' => 'POTVMS system',
                'name' => $account !== null && trim((string) ($account['display_name'] ?? '')) !== ''
                    ? trim((string) $account['display_name'])
                    : null,
                'org' => null,
                'role' => ChainRoles::name(ReasonCodes::ROLE_PLATFORM_ADMIN),
                'binding' => $account === null ? null : (string) $account['source'],
                'system' => true,
                'text' => 'POTVMS system',
            ];
        }
        $role = $chainRole ?? ($account !== null && $account['chain_role'] !== null ? (int) $account['chain_role'] : null);
        // The demo mapping's labels read "Tenant A" or "Landlord A (Kopje Property Managers)": the part before the
        // bracket names the wallet, the account supplies the person.
        $label = $demoLabel !== null && trim($demoLabel) !== ''
            ? trim((string) preg_replace('/\s*\(.*$/', '', $demoLabel))
            : ($role !== null && $role !== ReasonCodes::ROLE_NONE ? ChainRoles::label($role) : 'Unlinked wallet');
        $name = $account !== null && trim((string) ($account['display_name'] ?? '')) !== '' ? trim((string) $account['display_name']) : null;
        $org = $account !== null && trim((string) ($account['institution_name'] ?? '')) !== '' ? trim((string) $account['institution_name']) : null;
        if ($org !== null && $name !== null && str_starts_with($org, $name)) {
            $org = null;
        }
        if ($account === null && $label === 'Unlinked wallet') {
            $text = 'Unlinked wallet ' . self::short($address);
        } else {
            $text = $label . ($name !== null ? ' (' . $name . ')' : '');
        }

        return [
            'address' => $address,
            'label' => $label,
            'name' => $name,
            'org' => $org,
            'role' => $role !== null ? ChainRoles::name($role) : null,
            'binding' => $account === null ? null : (string) $account['source'],
            'system' => false,
            'text' => $text,
        ];
    }

    /**
     * One event as a sentence and its decoded facts.
     *
     * @param array<string, mixed> $event chain_events row with 'args' and the anchor columns (anchor_action,
     *                                    anchor_record_type, anchor_record_id, anchor_path; null without an anchor)
     * @param array<string, array<string, mixed>> $actors address => actor()
     * @param array<string, string> $refs "type:id" => human reference
     * @param array<string, string> $bindings chain_accounts id => the account's actor text (role grants)
     * @return array{contract: string, event: string, actor: array<string, mixed>|null, who: string, verb: string, ref: string|null,
     *     tail: string, text: string, tone: string, flags: array{imported: bool, demo: bool, unprepared: bool},
     *     facts: list<array{name: string, value: string, kind: string}>}
     */
    public static function describe(array $event, array $actors, array $refs, array $bindings = []): array
    {
        $name = (string) $event['event_name'];
        $contract = (string) $event['contract_name'];
        $args = is_array($event['args'] ?? null) ? $event['args'] : [];
        $from = strtolower((string) ($event['tx_from'] ?? ''));
        $actor = $from !== '' ? ($actors[$from] ?? null) : null;
        $recordType = isset($event['anchor_record_type']) ? (string) $event['anchor_record_type'] : null;
        $recordId = isset($event['anchor_record_id']) ? (string) $event['anchor_record_id'] : null;
        $ref = $recordType !== null && $recordId !== null ? ($refs[$recordType . ':' . $recordId] ?? null) : null;
        $who = static fn (string $key) => isset($args[$key]) && is_string($args[$key])
            ? ($actors[strtolower($args[$key])]['text'] ?? 'wallet ' . self::short($args[$key]))
            : 'a wallet';
        $int = static fn (string $key): int => (int) ($args[$key] ?? 0);
        $role = static fn (): string => ChainRoles::label($int('role'));

        [$verb, $tail, $tone] = match ($name) {
            'RoleGranted' => ['granted the ' . strtolower($role()) . ' role to', $bindings[(string) $recordId] ?? $who('account'), ''],
            'RoleRevoked' => ['revoked the ' . strtolower($role()) . ' role from', $bindings[(string) $recordId] ?? $who('account'), 'warning'],
            'InstitutionCommitted' => ['committed institution', '', ''],
            'ImportsSealed' => ['sealed the imports', '(no more pre-chain records can be imported)', 'good'],
            'AdminTransferStarted' => ['nominated a new registry administrator', $who('nominee'), 'warning'],
            'AdminTransferred' => ['became the registry administrator', '', ''],
            'RegistryPaused' => ['paused the registry', '', 'bad'],
            'RegistryUnpaused' => ['resumed the registry', '', 'good'],
            'PropertyAnchored' => ['anchored property', '', ''],
            'PropertyImported' => ['imported property', !empty($args['endorsed']) ? 'as endorsed' : '', ''],
            'PropertyEndorsed' => ['endorsed property', '', 'good'],
            'PropertyRecommitted' => ['re-committed property', !empty($args['endorsementReset']) ? 'and reset its endorsement' : '', ''],
            'ManagementTransferred' => ['moved the management of property', 'to ' . $who('newManager'), ''],
            'TenancyProposed' => ['proposed tenancy', 'to ' . $who('tenant'), ''],
            'TenancyConfirmed' => ['confirmed tenancy', '', 'good'],
            'TenancyRejected' => ['rejected tenancy', '', 'warning'],
            'TenancyEnded' => ['ended tenancy', self::reason('tenancy', $int('reasonCode')), 'warning'],
            'TenancyRecommitted' => ['renewed tenancy', '', ''],
            'TenancyImported' => ['imported tenancy', $int('endedAt') > 0 ? 'as ended' : 'as active', ''],
            'CertificateIssued' => ['issued certificate', '', 'good'],
            'CertificateImported' => ['imported certificate', $int('revokedAt') > 0 ? 'as revoked' : '', ''],
            'CertificateRevoked' => ['revoked certificate', self::reason('certificate', $int('reasonCode')), 'bad'],
            'BatchAnchored' => [
                'anchored audit batch',
                'entries ' . Chart::number($int('fromSeq')) . "\u{2013}" . Chart::number($int('toSeq')) . ' (' . Chart::number($int('count')) . ')',
                '',
            ],
            'BatchVoided' => ['voided audit batch', '', 'bad'],
            'AccessRequested' => ['requested investigative access', '', ''],
            'AccessDecided' => !empty($args['approved'])
                ? ['approved investigative access', '', 'good']
                : ['declined investigative access', '', 'warning'],
            'AccessExtended' => ['extended investigative access', '', ''],
            'AccessRevoked' => ['revoked investigative access', '', 'warning'],
            'AccessExpired' => ['closed expired investigative access', '', ''],
            default => [strtolower((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $name)), '', ''],
        };

        // The batch's own words are the reference ("audit batch entries 1–250"): no second reference.
        if (in_array($name, ['BatchAnchored', 'RoleGranted', 'RoleRevoked', 'ImportsSealed'], true)) {
            $ref = null;
        }
        $hasAnchor = ($event['anchor_id'] ?? null) !== null;
        $systemSent = (bool) ($actor['system'] ?? false);
        // The deployment's own events (the deployer becomes admin and holds its role) come from no anchor, nor does
        // the permissionless ZRP expiry housekeeping (§2 C13); any other event without one is an anomaly.
        $deployment = !$hasAnchor && $systemSent && in_array($name, ['AdminTransferred', 'RoleGranted'], true);
        $flags = [
            'imported' => str_ends_with($name, 'Imported'),
            'demo' => $actor !== null && ($actor['binding'] ?? null) === 'demo_seed' && !$systemSent,
            'unprepared' => !$hasAnchor && $name !== 'AccessExpired' && !$deployment,
        ];

        // The deployer wallet signs the system's writes (Path B) and, as the administrator, the admin's own steps
        // (Path A, §18.4): those read as the administrator's.
        $actorText = $systemSent && ($event['anchor_path'] ?? null) === 'A'
            ? 'Platform admin' . (($actor['name'] ?? null) !== null ? ' (' . $actor['name'] . ')' : '')
            : ($actor['text'] ?? ($from !== '' ? 'Wallet ' . self::short($from) : 'Someone'));
        $object = $ref !== null ? $ref : (self::TYPES[(string) $recordType] ?? null);
        $text = $actorText . ' ' . $verb
            . ($ref !== null ? ' ' . $ref : '')
            . ($tail !== '' ? ' ' . $tail : '')
            . ($flags['imported'] ? ' (pre-chain)' : '');

        return [
            'contract' => $contract,
            'event' => $name,
            'actor' => $actor,
            'who' => $actorText,
            'verb' => $verb,
            'ref' => $ref,
            'object' => $object,
            'tail' => $tail,
            'text' => $text,
            'tone' => $tone,
            'flags' => $flags,
            'facts' => self::facts($args, $actors),
        ];
    }

    /**
     * The event's arguments, named and formatted for its details: hashes and keys (kind 'hash'), wallets with
     * who they are ('address'), dates ('date'), roles, reasons, scope bits and plain values ('text').
     *
     * @param array<string, mixed> $args
     * @param array<string, array<string, mixed>> $actors
     * @return list<array{name: string, value: string, kind: string, who?: string|null}>
     */
    public static function facts(array $args, array $actors): array
    {
        $out = [];
        foreach ($args as $key => $value) {
            $key = (string) $key;
            $label = ucfirst(strtolower((string) preg_replace('/(?<!^)[A-Z]/', ' $0', $key)));
            if (is_bool($value)) {
                $out[] = ['name' => $label, 'value' => $value ? 'Yes' : 'No', 'kind' => 'text'];
                continue;
            }
            $text = is_scalar($value) ? (string) $value : (string) json_encode($value);
            if (preg_match('/^0x[0-9a-f]{64}$/i', $text) === 1) {
                $out[] = ['name' => $label, 'value' => strtolower($text), 'kind' => 'hash'];
            } elseif (preg_match('/^0x[0-9a-f]{40}$/i', $text) === 1) {
                $who = $actors[strtolower($text)]['text'] ?? null;
                $out[] = ['name' => $label, 'value' => strtolower($text), 'kind' => 'address', 'who' => $who];
            } elseif (in_array($key, self::DATE_ARGS, true)) {
                $seconds = (int) $text;
                $at = (new \DateTimeImmutable('@' . $seconds))->setTimezone(new \DateTimeZone(date_default_timezone_get()));
                // A DATE goes on chain as 00:00 Africa/Harare (§4): it reads as a day.
                $out[] = [
                    'name' => $label,
                    'value' => $seconds === 0 ? 'None' : $at->format($at->format('H:i:s') === '00:00:00' ? 'j M Y' : 'j M Y, H:i'),
                    'kind' => 'date',
                ];
            } elseif ($key === 'role') {
                $out[] = ['name' => 'Role', 'value' => ChainRoles::name((int) $text), 'kind' => 'text'];
            } elseif ($key === 'scopeMask') {
                $bits = [];
                foreach ([1 => 'identity summary', 2 => 'current residence', 4 => 'tenancy history'] as $bit => $word) {
                    if (((int) $text & $bit) === $bit) {
                        $bits[] = $word;
                    }
                }
                $out[] = ['name' => 'Scope', 'value' => $text . ($bits !== [] ? ' (' . implode(', ', $bits) . ')' : ''), 'kind' => 'text'];
            } else {
                $out[] = ['name' => $label, 'value' => $text, 'kind' => 'text'];
            }
        }

        return $out;
    }

    /**
     * 0x1234…abcd.
     */
    public static function short(string $hex, int $head = 6, int $tail = 4): string
    {
        $hex = strtolower($hex);

        return strlen($hex) <= $head + $tail + 2 ? $hex : substr($hex, 0, $head) . "\u{2026}" . substr($hex, -$tail);
    }

    private static function reason(string $kind, int $code): string
    {
        $name = $kind === 'tenancy' ? (ReasonCodes::TENANCY_END[$code] ?? null) : (ReasonCodes::CERTIFICATE_REVOKE[$code] ?? null);

        return $name === null ? '' : '(' . strtolower(str_replace('_', ' ', $name)) . ')';
    }
}
