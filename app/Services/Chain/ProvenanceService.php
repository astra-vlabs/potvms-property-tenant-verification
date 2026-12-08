<?php

declare(strict_types=1);

namespace App\Services\Chain;

use App\Core\AuthUser;
use App\Core\Crypto;
use App\Core\HttpException;
use App\Repositories\ChainRecordStateRepository;
use App\Repositories\ChainStateRepository;
use App\Repositories\IntegrityRepository;
use App\Repositories\ProvenanceRepository;
use App\Services\Guards\ProvenanceGuard;
use App\Services\TenancyChainService;

/**
 * The Certificate Provenance Timeline (prompt "Visual and interactive features" 1; docs/CHAIN-ARCHITECTURE.md §12,
 * §15, §18): a record's chain of custody, in the order the chain recorded it. For a certificate that is
 *
 *   property anchored → council endorsed → tenancy proposed → tenancy confirmed (both parties) → certificate issued
 *   → integrity verified
 *
 * plus whatever else the chain holds under those keys: re-commits, management transfers, renewals, ends,
 * revocations, and imports of pre-chain history ("Imported record (pre-chain)", §2 C10). A step signed by a wallet
 * bound from the published demo keys is a "Demo re-enactment" (§15 F1). Steps still on their way (an anchor pending
 * or sent) follow the confirmed ones and pulse on the page; a system write that could not be anchored says why;
 * the contract's own time-derived answers (a certificate expired, or revoked because its tenancy ended, §2 C11)
 * appear as steps with no transaction.
 *
 * The source of truth is the indexed contract events (chain_events: only the running chain instance's), joined to
 * POTVMS's own anchors by transaction hash to name the actor. Actors are named by ROLE and institution, never by
 * person: "Landlord · Kopje Property Managers", "Tenant", "Harare City Council", "POTVMS". An individual
 * landlord's institution bears a person's name, so it reads "Individual landlord". The viewer's own steps say
 * "(you)", and a tenant's wallet address is shown only to that tenant and to the administrator.
 *
 * The last step is the integrity check: every committed record recomputed from the register now against the
 * commitment the chain recorded (IntegrityChecker::inspect, database only, no node call), and the last full
 * integrity run against the chain on this chain instance (integrity_checks).
 *
 * Authorisation (ProvenanceGuard): exactly who may see the record itself. Nothing is audited here: the pages that
 * show a timeline audit their own view, and the timeline carries keys, hashes, blocks, codes and roles only. With
 * the chain layer off every method returns null and reads nothing.
 */
final class ProvenanceService
{
    public const TYPES = ['certificate', 'tenancy', 'property'];

    /** event => [title, record type]. */
    private const EVENTS = [
        'PropertyAnchored' => ['Property anchored', 'property'],
        'PropertyImported' => ['Imported record (pre-chain)', 'property'],
        'PropertyEndorsed' => ['Council endorsed', 'property'],
        'PropertyRecommitted' => ['Property re-committed', 'property'],
        'ManagementTransferred' => ['Management transferred', 'property'],
        'TenancyProposed' => ['Tenancy proposed', 'tenancy'],
        'TenancyConfirmed' => ['Tenancy confirmed', 'tenancy'],
        'TenancyRejected' => ['Proposal closed', 'tenancy'],
        'TenancyRecommitted' => ['Tenancy renewed', 'tenancy'],
        'TenancyEnded' => ['Tenancy ended', 'tenancy'],
        'TenancyImported' => ['Imported record (pre-chain)', 'tenancy'],
        'CertificateIssued' => ['Certificate issued', 'certificate'],
        'CertificateImported' => ['Imported record (pre-chain)', 'certificate'],
        'CertificateRevoked' => ['Certificate revoked', 'certificate'],
    ];

    /** One word per event, for the compact rail on the tenant's dashboard. */
    private const SHORT = [
        'PropertyAnchored' => 'Anchored',
        'PropertyImported' => 'Imported',
        'PropertyEndorsed' => 'Endorsed',
        'PropertyRecommitted' => 'Re-committed',
        'ManagementTransferred' => 'Transferred',
        'TenancyProposed' => 'Proposed',
        'TenancyConfirmed' => 'Confirmed',
        'TenancyRejected' => 'Closed',
        'TenancyRecommitted' => 'Renewed',
        'TenancyEnded' => 'Ended',
        'TenancyImported' => 'Imported',
        'CertificateIssued' => 'Issued',
        'CertificateImported' => 'Imported',
        'CertificateRevoked' => 'Revoked',
    ];

    /** Events a person signs with their own wallet (Path A): the ones a published demo key can re-enact. */
    private const ATTESTATIONS = [
        'PropertyAnchored', 'PropertyEndorsed', 'PropertyRecommitted', 'ManagementTransferred',
        'TenancyProposed', 'TenancyConfirmed', 'TenancyRejected', 'TenancyRecommitted', 'TenancyEnded',
    ];

    /** Pre-chain history brought on chain by the platform (§2 C10). */
    private const IMPORTS = ['PropertyImported', 'TenancyImported', 'CertificateImported'];

    /** System writes (Path B): signed by POTVMS, never by a person. */
    private const SYSTEM_EVENTS = ['CertificateIssued', 'CertificateRevoked', 'PropertyImported', 'TenancyImported', 'CertificateImported'];

    /** A step on its way, by the action that will make it: its name. */
    private const STEPS = [
        ChainActions::ANCHOR_PROPERTY => 'Property anchoring',
        ChainActions::IMPORT_PROPERTY => 'Property import',
        ChainActions::ENDORSE_PROPERTY => 'Council endorsement',
        ChainActions::RECOMMIT_PROPERTY => 'Property re-commit',
        ChainActions::TRANSFER_MANAGEMENT => 'Management transfer',
        ChainActions::PROPOSE_TENANCY => 'Tenancy proposal',
        ChainActions::CONFIRM_TENANCY => 'Tenancy confirmation',
        ChainActions::REJECT_TENANCY => 'Closing the proposal',
        ChainActions::END_TENANCY => 'Tenancy end',
        ChainActions::RENEW_TENANCY => 'Tenancy renewal',
        ChainActions::IMPORT_TENANCY => 'Tenancy import',
        ChainActions::ISSUE_CERTIFICATE => 'Certificate issue',
        ChainActions::REVOKE_CERTIFICATE => 'Certificate revocation',
        ChainActions::IMPORT_CERTIFICATE => 'Certificate import',
    ];

    /** Failures that are not a record's history: a step closed in favour of a newer one, or of another chain. */
    private const QUIET_FAILURES = ['superseded', 'stale_chain', 'tx_released', 'chain_reset', 'chain_redeployed', 'chain_reorg'];

    /** Plain words for the certificate revocation codes (contracts/REASON-CODES.md). */
    public const REVOKE_LABELS = [
        ReasonCodes::CERTIFICATE_TENANCY_ENDED => 'Its tenancy ended',
        ReasonCodes::CERTIFICATE_ADDRESS_CHANGED => 'The property\'s address changed',
        ReasonCodes::CERTIFICATE_ADMIN_REVOKED => 'Revoked by the platform administrator',
        ReasonCodes::CERTIFICATE_OTHER => 'Other reason',
    ];

    private const DAY = 86400;

    public function __construct(
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly ProvenanceGuard $guard,
        private readonly ProvenanceRepository $repo,
        private readonly ChainRecordStateRepository $anchors,
        private readonly ChainStateRepository $state,
        private readonly IntegrityRepository $integrity,
        private readonly IntegrityChecker $checker,
        private readonly Crypto $crypto,
    ) {
    }

    public function enabled(): bool
    {
        return $this->mode->enabled();
    }

    /**
     * A certificate's full chain of custody: its property, its tenancy and itself (the holder, or the administrator).
     *
     * @return array<string, mixed>|null null while the chain layer is off
     * @throws HttpException 404 no such certificate, 403 not the holder nor the administrator
     */
    public function certificate(AuthUser $viewer, string $certificateId): ?array
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        $row = $this->repo->certificate($certificateId) ?? throw HttpException::notFound('Certificate not found.');
        $this->guard->authorize($viewer, 'certificate', $row);
        try {
            $certificateKey = ChainKeys::certificateKey($this->crypto->decrypt((string) $row['token_encrypted']));
        } catch (\Throwable) {
            $certificateKey = null;
        }

        return $this->build($viewer, 'certificate', (string) $row['id'], [
            'property' => ['id' => (string) $row['property_id'], 'key' => ChainKeys::propertyKey((string) $row['property_id']), 'label' => null],
            'tenancy' => [
                'id' => (string) $row['tenancy_id'],
                'key' => ChainKeys::tenancyKey((string) $row['tenancy_id']),
                'label' => (string) $row['tenancy_reference'],
            ],
            'certificate' => ['id' => (string) $row['id'], 'key' => $certificateKey, 'label' => (string) $row['reference']],
        ]);
    }

    /**
     * A tenancy's chain of custody with its property's (its landlords, its tenant once sent, the administrator).
     *
     * @return array<string, mixed>|null null while the chain layer is off
     * @throws HttpException 404, 403
     */
    public function tenancy(AuthUser $viewer, string $tenancyId): ?array
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        $row = $this->repo->tenancy($tenancyId) ?? throw HttpException::notFound('Tenancy not found.');
        $this->guard->authorize($viewer, 'tenancy', $row);

        return $this->build($viewer, 'tenancy', (string) $row['id'], [
            'property' => ['id' => (string) $row['property_id'], 'key' => ChainKeys::propertyKey((string) $row['property_id']), 'label' => null],
            'tenancy' => ['id' => (string) $row['id'], 'key' => ChainKeys::tenancyKey((string) $row['id']), 'label' => (string) $row['reference']],
        ]);
    }

    /**
     * A property's chain of custody (its managing landlords, the administrator, the council).
     *
     * @return array<string, mixed>|null null while the chain layer is off
     * @throws HttpException 404, 403
     */
    public function property(AuthUser $viewer, string $propertyId): ?array
    {
        if (!$this->mode->enabled()) {
            return null;
        }
        $row = $this->repo->property($propertyId) ?? throw HttpException::notFound('Property not found.');
        $this->guard->authorize($viewer, 'property', $row);

        return $this->build($viewer, 'property', (string) $row['id'], [
            'property' => ['id' => (string) $row['id'], 'key' => ChainKeys::propertyKey((string) $row['id']), 'label' => null],
        ]);
    }

    /**
     * One record's timeline by type (the live status endpoint).
     *
     * @return array<string, mixed>|null
     * @throws HttpException 404 unknown type or record, 403
     */
    public function forRecord(AuthUser $viewer, string $type, string $id): ?array
    {
        if (!ChainKeys::isUuid($id)) {
            throw HttpException::notFound();
        }

        return match ($type) {
            'certificate' => $this->certificate($viewer, $id),
            'tenancy' => $this->tenancy($viewer, $id),
            'property' => $this->property($viewer, $id),
            default => throw HttpException::notFound(),
        };
    }

    // ------------------------------------------------------------------ building the timeline

    /**
     * @param array<string, array{id: string, key: string|null, label: string|null}> $records property, tenancy, certificate
     * @return array<string, mixed>
     */
    private function build(AuthUser $viewer, string $type, string $id, array $records): array
    {
        $deployment = null;
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException | \LogicException) {
            $deployment = null;
        }
        $chainState = null;
        try {
            $chainState = $this->state->current();
        } catch (\Throwable) {
            $chainState = null;
        }
        $genesis = $deployment?->genesisHash() ?? ($chainState['genesis_hash'] ?? null);
        $genesis = $genesis === null ? null : strtolower((string) $genesis);

        $keys = array_values(array_filter(array_column($records, 'key'), static fn (?string $k): bool => $k !== null));
        $events = $this->repo->eventsForKeys($keys);
        $anchorRows = [];
        foreach ($records as $recordType => $record) {
            foreach ($this->anchors->anchorsFor($recordType, [$record['id']])[$record['id']] ?? [] as $anchor) {
                if ($anchor['status'] === 'orphaned') {
                    continue;
                }
                $anchorGenesis = $anchor['genesis_hash'] === null ? null : strtolower((string) $anchor['genesis_hash']);
                if ($anchorGenesis !== null && $genesis !== null && $anchorGenesis !== $genesis) {
                    continue;
                }
                $anchorRows[] = $anchor;
            }
        }
        $byTx = [];
        foreach ($anchorRows as $anchor) {
            if ($anchor['tx_hash'] !== null) {
                $byTx[strtolower((string) $anchor['tx_hash'])] = $anchor;
            }
        }

        $wallets = $this->repo->wallets(array_values(array_filter(array_map(
            static fn (array $e): string => strtolower((string) ($e['tx_from'] ?? '')),
            $events,
        ))));
        $actorIds = array_values(array_filter(array_map(static fn (array $a): string => (string) ($a['actor_user_id'] ?? ''), $anchorRows)));
        $actors = $this->repo->actors($actorIds);
        $deployer = $deployment === null ? null : strtolower($deployment->deployer());

        $nodes = [];
        $used = [];
        foreach ($events as $event) {
            if (!isset(self::EVENTS[$event['event_name']])) {
                continue;
            }
            $node = $this->eventNode($event, $byTx[strtolower((string) $event['tx_hash'])] ?? null, $wallets, $actors, $viewer, $deployer);
            // One id per node, stable from "on its way" to "on chain" (the anchor's), unless a transaction logged twice.
            if (isset($used[$node['id']])) {
                $node['id'] = 'e-' . $event['id'];
            }
            $used[$node['id']] = true;
            $nodes[] = $node;
        }
        foreach ($this->derived($events, $records) as $node) {
            $nodes[] = $node;
        }
        $indexedTx = array_fill_keys(array_map(static fn (array $e): string => strtolower((string) $e['tx_hash']), $events), true);
        foreach ($this->unsettled($anchorRows, $actors, $viewer) as $node) {
            // A transaction the indexer has logged but not settled on its anchor yet is shown once, as on chain.
            if (($node['tx_hash'] !== null && isset($indexedTx[$node['tx_hash']])) || isset($used[$node['id']])) {
                continue;
            }
            $nodes[] = $node;
        }

        $committed = [];
        foreach ($events as $event) {
            $recordType = self::EVENTS[$event['event_name']][1] ?? null;
            if ($recordType !== null && isset($records[$recordType])) {
                $committed[$recordType] = true;
            }
        }
        $integrity = $this->integrityOf($records, array_keys($committed), $genesis, $viewer);
        if ($integrity !== null) {
            $nodes[] = $integrity;
        }

        // The segment under each node: solid while both ends are settled, faint towards a step still on its way.
        $settled = static fn (array $node): bool => in_array(
            $node['state'],
            ['confirmed', 'imported', 'derived', 'verified', 'mismatch', 'unchecked'],
            true,
        );
        $count = count($nodes);
        foreach ($nodes as $i => $node) {
            $nodes[$i]['last'] = $i === $count - 1;
            $nodes[$i]['line'] = $i < $count - 1 && $settled($node) && $settled($nodes[$i + 1]) ? 'solid' : 'faint';
        }

        $confirmed = array_values(array_filter($nodes, static fn (array $n): bool => in_array($n['state'], ['confirmed', 'imported'], true)));
        $blocks = array_values(array_filter(array_column($confirmed, 'block_number'), static fn ($b): bool => $b !== null));
        $pending = count(array_filter($nodes, static fn (array $n): bool => $n['state'] === 'pending'));
        $signature = sha1((string) json_encode(array_map(
            static fn (array $n): array => [$n['id'], $n['state'], $n['stage'] ?? null, $n['tx_hash'] ?? null, $n['block_number'] ?? null],
            $nodes,
        )));

        return [
            'type' => $type,
            'id' => $id,
            'records' => $records,
            'nodes' => $nodes,
            'summary' => [
                'steps' => count($confirmed),
                'pending' => $pending,
                'failed' => count(array_filter($nodes, static fn (array $n): bool => $n['state'] === 'failed')),
                'first_block' => $blocks === [] ? null : min($blocks),
                'latest_block' => $blocks === [] ? null : max($blocks),
                'attestation' => self::attestation($events),
                'endorsed' => self::endorsed($events),
                'reenactment' => in_array(true, array_column($nodes, 'reenactment'), true),
                'integrity' => $integrity['state'] ?? null,
            ],
            'available' => $deployment !== null,
            'chain_reachable' => $chainState['chain_reachable'] ?? null,
            'chain_id' => $deployment?->chainId() ?? ($chainState['chain_id'] ?? null),
            'status_url' => '/chain/provenance/' . $type . '/' . $id,
            'pending' => $pending > 0,
            'signature' => $signature,
            'built_at' => date('Y-m-d H:i:s'),
        ];
    }

    /**
     * One indexed event as a step.
     *
     * @param array<string, mixed> $event
     * @param array<string, mixed>|null $anchor the POTVMS anchor whose transaction it is
     * @param array<string, array<string, mixed>> $wallets
     * @param array<string, array<string, mixed>> $actors
     * @return array<string, mixed>
     */
    private function eventNode(
        array $event,
        ?array $anchor,
        array $wallets,
        array $actors,
        AuthUser $viewer,
        ?string $deployer,
    ): array {
        $name = (string) $event['event_name'];
        [$title, $recordType] = self::EVENTS[$name];
        $args = (array) $event['args'];
        $sender = strtolower((string) ($event['tx_from'] ?? ''));
        $wallet = $wallets[$sender] ?? null;
        $imported = in_array($name, self::IMPORTS, true);
        $system = in_array($name, self::SYSTEM_EVENTS, true)
            && (($anchor['signing_path'] ?? null) === 'B' || ($anchor === null && $deployer !== null && $sender === $deployer));

        $actorRow = null;
        if (!$system) {
            $actorId = (string) ($anchor['actor_user_id'] ?? '');
            $actorRow = $actorId !== '' ? ($actors[$actorId] ?? null) : null;
            $actorRow ??= $wallet;
        }
        $actor = self::actor($system, $actorRow, $viewer);
        $showSender = $sender !== '' && ($actor['role'] !== 'tenant' || $actor['you'] || $viewer->isPlatformAdmin());
        $reenactment = in_array($name, self::ATTESTATIONS, true) && ($wallet['source'] ?? null) === 'demo_seed';
        $block = (int) $event['block_number'];
        $time = (int) ($event['block_timestamp'] ?? 0);

        [$note, $facts] = $this->eventFacts($name, $args);
        $committed = self::bytes32($args['contentHash'] ?? null);
        $details = [];
        if ($committed !== null) {
            // The exact hash this step committed (or, for an attestation, pinned): the one fact the timeline is about.
            $details[] = [
                'label' => in_array($name, ['PropertyEndorsed', 'TenancyConfirmed'], true) ? 'Commitment it pins' : 'Committed hash',
                'value' => $committed,
                'hash' => true,
                'lead' => true,
            ];
        }
        $details = array_merge($details, [
            ['label' => 'Transaction', 'value' => strtolower((string) $event['tx_hash']), 'hash' => true],
            ['label' => 'Block', 'value' => number_format($block) . ($time > 0 ? ' · ' . date('j M Y, H:i:s', $time) : ''), 'hash' => false],
        ]);
        if (($event['gas_used'] ?? null) !== null) {
            $details[] = ['label' => 'Gas used', 'value' => number_format((int) $event['gas_used']), 'hash' => false];
        }
        $details[] = [
            'label' => 'Contract',
            'value' => $event['contract_name'] . ' · ' . strtolower((string) $event['contract_address']),
            'hash' => true,
        ];
        $details[] = ['label' => 'Event', 'value' => $name, 'hash' => true];
        $details[] = ['label' => 'Record key', 'value' => strtolower((string) $event['record_key']), 'hash' => true];
        $details[] = [
            'label' => 'Sent from',
            'value' => $showSender ? $sender : 'The tenant\'s wallet (shown to the tenant only)',
            'hash' => $showSender,
        ];
        foreach ($facts as $fact) {
            $details[] = $fact;
        }

        return [
            'id' => $anchor !== null ? 'a-' . $anchor['id'] : 'e-' . $event['id'],
            'kind' => 'event',
            'record' => $recordType,
            'event' => $name,
            'title' => $title,
            'short' => self::SHORT[$name] ?? $title,
            'subject' => null,
            'state' => $imported ? 'imported' : 'confirmed',
            'stage' => null,
            'actor' => $actor,
            'block_number' => $block,
            'time' => $time > 0 ? date('Y-m-d H:i:s', $time) : null,
            'tx_hash' => strtolower((string) $event['tx_hash']),
            'committed' => $committed,
            'both_parties' => $name === 'TenancyConfirmed',
            'imported' => $imported,
            'reenactment' => $reenactment,
            'note' => $note,
            'details' => $details,
        ];
    }

    /**
     * The short line under a step and its extra details, from the event's own arguments (codes, dates, flags).
     *
     * @param array<string, mixed> $args
     * @return array{0: string|null, 1: list<array{label: string, value: string, hash: bool}>}
     */
    private function eventFacts(string $name, array $args): array
    {
        $date = static fn (mixed $ts): ?string => (int) $ts > 0 ? ChainKeys::chainToDate((int) $ts) : null;
        $when = static fn (?string $d): string => $d === null ? 'open-ended' : (string) date('j M Y', (int) strtotime($d));
        $facts = [];
        $note = null;
        switch ($name) {
            case 'PropertyAnchored':
            case 'PropertyImported':
                if (($stand = self::bytes32($args['standHash'] ?? null)) !== null) {
                    $facts[] = ['label' => 'Stand hash (blinded)', 'value' => $stand, 'hash' => true];
                }
                if ($name === 'PropertyImported' && ($args['endorsed'] ?? false) === true) {
                    $note = 'Imported as endorsed by the council';
                }
                break;
            case 'PropertyRecommitted':
                if (($previous = self::bytes32($args['previousContentHash'] ?? null)) !== null) {
                    $facts[] = ['label' => 'Previous commitment', 'value' => $previous, 'hash' => true];
                }
                $reset = ($args['endorsementReset'] ?? false) === true;
                $note = $reset ? 'The endorsement was reset: the council must see the new details' : 'The endorsement stands';
                break;
            case 'ManagementTransferred':
                $note = 'A new manager holds the property on chain';
                if (is_string($args['newManager'] ?? null)) {
                    $facts[] = ['label' => 'New manager wallet', 'value' => strtolower($args['newManager']), 'hash' => true];
                }
                break;
            case 'TenancyProposed':
            case 'TenancyImported':
                $note = 'Term ' . $when($date($args['startDate'] ?? 0)) . ' – ' . $when($date($args['endDate'] ?? 0));
                if (($space = self::bytes32($args['spaceKey'] ?? null)) !== null) {
                    $facts[] = ['label' => 'Space key', 'value' => $space, 'hash' => true];
                }
                if ($name === 'TenancyImported' && (int) ($args['endedAt'] ?? 0) > 0) {
                    $note .= ' · ended ' . $when($date($args['endedAt']));
                }
                break;
            case 'TenancyConfirmed':
                $note = 'Both parties have signed: neither could create this record alone';
                break;
            case 'TenancyRejected':
                $note = 'The proposal will never become a residence record';
                break;
            case 'TenancyRecommitted':
                $note = 'Now ends ' . $when($date($args['endDate'] ?? 0))
                    . ((int) ($args['previousEndDate'] ?? 0) > 0 ? ' (was ' . $when($date($args['previousEndDate'])) . ')' : '');
                break;
            case 'TenancyEnded':
                $code = (int) ($args['reasonCode'] ?? 0);
                $note = (TenancyChainService::END_CODE_LABELS[$code] ?? 'Reason code ' . $code)
                    . ((int) ($args['endedAt'] ?? 0) > 0 ? ' · ' . $when($date($args['endedAt'])) : '');
                $facts[] = ['label' => 'Reason code', 'value' => (string) $code . ' ' . (ReasonCodes::TENANCY_END[$code] ?? ''), 'hash' => true];
                break;
            case 'CertificateIssued':
            case 'CertificateImported':
                $until = $date($args['expiresAt'] ?? 0);
                $note = $until === null ? null : 'Valid until ' . $when($until);
                if ($name === 'CertificateImported' && (int) ($args['revokedAt'] ?? 0) > 0) {
                    $reason = (int) ($args['revokeReason'] ?? 0);
                    $note = 'Imported as revoked (' . (self::REVOKE_LABELS[$reason] ?? 'reason code ' . $reason) . ')';
                }
                break;
            case 'CertificateRevoked':
                $code = (int) ($args['reasonCode'] ?? 0);
                $note = self::REVOKE_LABELS[$code] ?? 'Reason code ' . $code;
                $facts[] = [
                    'label' => 'Reason code',
                    'value' => (string) $code . ' ' . (ReasonCodes::CERTIFICATE_REVOKE[$code] ?? ''),
                    'hash' => true,
                ];
                break;
        }

        return [$note, $facts];
    }

    /**
     * What the contract answers from the clock alone (§2 C11): a certificate on an ended or lapsed tenancy reads
     * REVOKED, or EXPIRED once it is past its expiry. No transaction makes these; they are shown as such.
     *
     * @param list<array<string, mixed>> $events
     * @param array<string, array{id: string, key: string|null, label: string|null}> $records
     * @return list<array<string, mixed>>
     */
    private function derived(array $events, array $records): array
    {
        if (!isset($records['certificate']) || $records['certificate']['key'] === null) {
            return [];
        }
        $certificateKey = strtolower((string) $records['certificate']['key']);
        $tenancyKey = strtolower((string) ($records['tenancy']['key'] ?? ''));
        $expiresAt = 0;
        $revoked = false;
        $ended = 0;
        $termEnd = 0;
        foreach ($events as $event) {
            $key = strtolower((string) $event['record_key']);
            $args = (array) $event['args'];
            $name = (string) $event['event_name'];
            if ($key === $certificateKey) {
                if (in_array($name, ['CertificateIssued', 'CertificateImported'], true)) {
                    $expiresAt = (int) ($args['expiresAt'] ?? 0);
                    $revoked = $revoked || (int) ($args['revokedAt'] ?? 0) > 0;
                } elseif ($name === 'CertificateRevoked') {
                    $revoked = true;
                }
                continue;
            }
            if ($key !== $tenancyKey) {
                continue;
            }
            if ($name === 'TenancyEnded') {
                $ended = (int) ($args['endedAt'] ?? 0) ?: (int) $event['block_timestamp'];
            } elseif ($name === 'TenancyImported' && (int) ($args['endedAt'] ?? 0) > 0) {
                $ended = (int) $args['endedAt'];
            }
            if (in_array($name, ['TenancyProposed', 'TenancyImported', 'TenancyRecommitted'], true)) {
                // The latest term on chain; an end date is inclusive (§12 "Time"), an open end is 0.
                $termEnd = (int) ($args['endDate'] ?? 0) > 0 ? (int) $args['endDate'] + self::DAY : 0;
            }
        }
        $tenancyEnd = $ended > 0 ? $ended : $termEnd;
        if ($expiresAt === 0 || $revoked) {
            return [];
        }
        $now = time();
        if ($tenancyEnd > 0 && $tenancyEnd <= $now && $tenancyEnd < $expiresAt) {
            return [self::derivedNode(
                'revoked',
                'Revoked on chain',
                'Its tenancy ended on chain, so the contract reads the certificate as revoked',
                $tenancyEnd,
            )];
        }
        if ($expiresAt <= $now) {
            return [self::derivedNode('expired', 'Expired on chain', 'Past its expiry, so the contract reads it as expired', $expiresAt)];
        }

        return [];
    }

    /**
     * @return array<string, mixed>
     */
    private static function derivedNode(string $what, string $title, string $note, int $at): array
    {
        return [
            'id' => 'd-' . $what,
            'kind' => 'derived',
            'record' => 'certificate',
            'event' => null,
            'title' => $title,
            'short' => $what === 'expired' ? 'Expired' : 'Revoked',
            'subject' => null,
            'state' => 'derived',
            'stage' => null,
            'actor' => ['label' => 'The contract, from the time', 'role' => 'contract', 'you' => false],
            'block_number' => null,
            'time' => date('Y-m-d H:i:s', $at),
            'tx_hash' => null,
            'committed' => null,
            'both_parties' => false,
            'imported' => false,
            'reenactment' => false,
            'note' => $note,
            'details' => [
                [
                    'label' => 'Transaction',
                    'value' => 'None: CertificateRegistry.verify computes this from block.timestamp when it is asked',
                    'hash' => false,
                ],
                ['label' => 'Since', 'value' => date('j M Y, H:i', $at), 'hash' => false],
            ],
        ];
    }

    /**
     * Steps on their way (pending or sent) and system writes that could not be anchored.
     *
     * @param list<array<string, mixed>> $anchorRows oldest first per record
     * @param array<string, array<string, mixed>> $actors
     * @return list<array<string, mixed>>
     */
    private function unsettled(array $anchorRows, array $actors, AuthUser $viewer): array
    {
        usort(
            $anchorRows,
            static fn (array $a, array $b): int => [(string) $a['created_at'], (string) $a['id']] <=> [(string) $b['created_at'], (string) $b['id']],
        );
        $nodes = [];
        foreach ($anchorRows as $i => $anchor) {
            $action = (string) $anchor['action'];
            if (!isset(self::STEPS[$action])) {
                continue;
            }
            $status = (string) $anchor['status'];
            // A later anchor of the same step on the same record settles (or supersedes) this one.
            $later = array_filter(
                array_slice($anchorRows, $i + 1),
                static fn (array $a): bool => $a['action'] === $action && $a['record_id'] === $anchor['record_id']
                    && in_array($a['status'], ['pending', 'submitted', 'confirmed'], true),
            );
            $path = (string) $anchor['signing_path'];
            $actorRow = $anchor['actor_user_id'] === null ? null : ($actors[(string) $anchor['actor_user_id']] ?? null);
            $actor = self::actor($path === 'B', $actorRow, $viewer);
            $recordType = (string) $anchor['record_type'];
            if (in_array($status, ['pending', 'submitted'], true)) {
                if ($later !== [] && $status === 'pending' && $anchor['tx_hash'] === null) {
                    continue;
                }
                $stage = AnchorLifecycleService::stageOf($anchor);
                [$title, $note] = match ($stage) {
                    'signing' => [
                        self::STEPS[$action] . ' waiting for a signature',
                        'Prepared for ' . ($actor['you'] ? 'your wallet' : 'the ' . $actor['role_word'] . "'s wallet")
                            . ' to sign; nothing is on chain until it is signed and mined',
                    ],
                    'pending' => [self::STEPS[$action] . ' sent', 'Sent to the chain, waiting for a block'],
                    default => [self::STEPS[$action] . ' queued', $anchor['last_error'] !== null
                        ? 'The chain is not answering; POTVMS retries automatically'
                        : 'Queued for the chain: POTVMS sends it within moments'],
                };
                $details = [
                    [
                        'label' => 'Step',
                        'value' => $action . ' (' . ($path === 'A' ? 'signed by a person\'s wallet' : 'signed by the POTVMS system') . ')',
                        'hash' => false,
                    ],
                    ['label' => 'Prepared', 'value' => date('j M Y, H:i:s', (int) strtotime((string) $anchor['created_at'])), 'hash' => false],
                ];
                if ($anchor['tx_hash'] !== null) {
                    $details[] = ['label' => 'Transaction', 'value' => strtolower((string) $anchor['tx_hash']), 'hash' => true];
                }
                if ($anchor['content_hash'] !== null) {
                    $details[] = ['label' => 'Commitment to anchor', 'value' => strtolower((string) $anchor['content_hash']), 'hash' => true];
                }
                $details[] = ['label' => 'Record key', 'value' => strtolower((string) $anchor['record_key']), 'hash' => true];
                $nodes[] = [
                    'id' => 'a-' . $anchor['id'],
                    'kind' => 'anchor',
                    'record' => $recordType,
                    'event' => null,
                    'title' => $title,
                    'short' => ['signing' => 'Signing', 'pending' => 'Sent'][$stage] ?? 'Queued',
                    'subject' => null,
                    'state' => 'pending',
                    'stage' => $stage,
                    'actor' => $actor,
                    'block_number' => null,
                    'time' => (string) $anchor['created_at'],
                    'tx_hash' => $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
                    'committed' => $anchor['content_hash'] === null ? null : strtolower((string) $anchor['content_hash']),
                    'both_parties' => false,
                    'imported' => false,
                    'reenactment' => false,
                    'note' => $note,
                    'details' => $details,
                ];
                continue;
            }
            // A system write that failed for good, with nothing after it: the record is "not anchored", and why.
            if (
                $path === 'B' && in_array($status, ['failed', 'reverted'], true) && $later === []
                && !in_array((string) ($anchor['last_error'] ?? ''), self::QUIET_FAILURES, true)
            ) {
                $nodes[] = [
                    'id' => 'a-' . $anchor['id'],
                    'kind' => 'anchor',
                    'record' => $recordType,
                    'event' => null,
                    'title' => self::STEPS[$action] . ' not anchored',
                    'short' => 'Failed',
                    'subject' => null,
                    'state' => 'failed',
                    'stage' => 'failed',
                    'actor' => $actor,
                    'block_number' => $anchor['block_number'] === null ? null : (int) $anchor['block_number'],
                    'time' => (string) ($anchor['updated_at'] ?? $anchor['created_at']),
                    'tx_hash' => $anchor['tx_hash'] === null ? null : strtolower((string) $anchor['tx_hash']),
                    'committed' => null,
                    'both_parties' => false,
                    'imported' => false,
                    'reenactment' => false,
                    'note' => ChainErrorText::for((string) ($anchor['last_error'] ?? '')) ?? 'The chain refused it.',
                    'details' => [
                        ['label' => 'Step', 'value' => $action, 'hash' => false],
                        ['label' => 'Code', 'value' => (string) ($anchor['last_error'] ?? $status), 'hash' => true],
                        ['label' => 'Record key', 'value' => strtolower((string) $anchor['record_key']), 'hash' => true],
                    ],
                ];
            }
        }

        return $nodes;
    }

    /**
     * The integrity step: each committed record recomputed now against the commitment the chain recorded, and the
     * last full integrity run against the chain on this chain instance. Null when nothing is on chain yet.
     *
     * @param array<string, array{id: string, key: string|null, label: string|null}> $records
     * @param list<string> $committed the record types with an indexed commitment
     * @return array<string, mixed>|null
     */
    private function integrityOf(array $records, array $committed, ?string $genesis, AuthUser $viewer): ?array
    {
        if ($committed === []) {
            return null;
        }
        $states = [];
        foreach (['property', 'tenancy', 'certificate'] as $type) {
            if (!in_array($type, $committed, true)) {
                continue;
            }
            try {
                $result = $this->checker->inspect($type, $records[$type]['id'], false);
            } catch (\Throwable) {
                $result = null;
            }
            $states[$type] = $result === null ? 'unchecked' : (string) $result['state'];
        }
        $state = match (true) {
            in_array(IntegrityChecker::MISMATCH, $states, true) => 'mismatch',
            in_array(IntegrityChecker::PENDING, $states, true) => 'pending',
            in_array(IntegrityChecker::FAILED, $states, true), in_array('unchecked', $states, true) => 'unchecked',
            default => 'verified',
        };

        // The last whole-register run on THIS chain instance, and what it said about these records.
        $run = null;
        try {
            $latest = $this->integrity->latestFinished(['cron', 'manual']);
        } catch (\Throwable) {
            $latest = null;
        }
        if ($latest !== null) {
            $report = json_decode((string) ($latest['report_json'] ?? ''), true);
            $report = is_array($report) ? $report : [];
            $runGenesis = strtolower((string) ($report['chain']['genesis'] ?? ''));
            if ($genesis !== null && $runGenesis === $genesis) {
                $flagged = [];
                foreach ((array) ($report['records'] ?? []) as $entry) {
                    $entryType = (string) ($entry['type'] ?? '');
                    if (isset($records[$entryType]) && ($entry['id'] ?? null) === $records[$entryType]['id'] && ($entry['state'] ?? '') !== 'match') {
                        $flagged[] = $entryType;
                    }
                }
                $run = [
                    'at' => (string) $latest['run_at'],
                    'trigger' => (string) $latest['trigger_source'],
                    'status' => (string) $latest['status'],
                    'records_checked' => (int) $latest['records_checked'],
                    'flagged' => $flagged,
                    'reached_chain' => (bool) ($report['chain']['reachable'] ?? false),
                ];
            }
        }

        $words = [
            'match' => 'Hashes match',
            'pending' => 'A newer version is on its way to the chain',
            'mismatch' => 'Does not match what was anchored',
            'failed' => 'Not anchored',
            'unchecked' => 'Could not be recomputed',
        ];
        $details = [];
        foreach ($states as $type => $recordState) {
            $details[] = ['label' => self::recordWord($type), 'value' => $words[$recordState] ?? $recordState, 'hash' => false];
        }
        $details[] = [
            'label' => 'Last full check',
            'value' => $run === null
                ? 'No full integrity run on this chain instance yet'
                : date('j M Y, H:i', (int) strtotime($run['at']))
                    . ' (' . ($run['trigger'] === 'cron' ? 'nightly' : 'run by the administrator') . '): '
                    . ($run['flagged'] === []
                        ? 'these records passed'
                        : 'flagged ' . implode(', ', array_map([self::class, 'recordWord'], $run['flagged']))),
            'hash' => false,
        ];
        [$title, $note] = match ($state) {
            'verified' => ['Integrity verified', 'Recomputed from the register just now: every record hashes to the commitment the chain recorded'],
            'mismatch' => [
                'Integrity mismatch',
                'The register no longer hashes to what was anchored: POTVMS\'s integrity checks report it to the administrator',
            ],
            'pending' => ['Integrity check waiting', 'A legitimate change is recorded and on its way to the chain; it is checked once anchored'],
            default => ['Integrity not checked yet', 'The commitment could not be recomputed now'],
        };

        return [
            'id' => 'integrity',
            'kind' => 'integrity',
            'record' => 'integrity',
            'event' => null,
            'title' => $title,
            'short' => ['verified' => 'Verified', 'mismatch' => 'Mismatch', 'pending' => 'Waiting'][$state] ?? 'Unchecked',
            'subject' => null,
            'state' => $state === 'verified' ? 'verified' : ($state === 'mismatch' ? 'mismatch' : ($state === 'pending' ? 'pending' : 'unchecked')),
            'stage' => $state === 'pending' ? 'awaiting' : null,
            'actor' => ['label' => 'POTVMS integrity check', 'role' => 'system', 'you' => false, 'role_word' => 'system'],
            'block_number' => null,
            'time' => date('Y-m-d H:i:s'),
            'tx_hash' => null,
            'committed' => null,
            'both_parties' => false,
            'imported' => false,
            'reenactment' => false,
            'note' => $note,
            'details' => $details,
            'records' => $states,
            'run' => $run,
            'viewer_admin' => $viewer->isPlatformAdmin(),
        ];
    }

    // ------------------------------------------------------------------ helpers

    /**
     * An actor by role and institution, never by name (a tenant's TV- reference for the platform admin only).
     *
     * @param array<string, mixed>|null $row role, institution_role, institution_name, institution_type, user_id,
     *     tenant_reference
     * @return array{label: string, role: string, you: bool, role_word: string}
     */
    private static function actor(bool $system, ?array $row, AuthUser $viewer): array
    {
        if ($system) {
            return ['label' => 'POTVMS', 'role' => 'system', 'you' => false, 'role_word' => 'system'];
        }
        if ($row === null) {
            return ['label' => 'Unattributed wallet', 'role' => 'unknown', 'you' => false, 'role_word' => 'signer'];
        }
        $you = ($row['user_id'] ?? null) === $viewer->id;
        $institution = is_string($row['institution_name'] ?? null) ? (string) $row['institution_name'] : null;
        $organisation = in_array($row['institution_type'] ?? null, ['managing_agency', 'other', 'council', 'government'], true);
        [$label, $role, $word] = match (true) {
            $row['role'] === 'platform_admin' => ['POTVMS administrator', 'admin', 'administrator'],
            $row['role'] === 'landlord' => [
                $organisation && $institution !== null ? 'Landlord · ' . $institution : 'Individual landlord',
                'landlord',
                'landlord',
            ],
            // The tenant's own TV- reference, as the certificate and tenancy cards name her, only for the platform
            // administrator (review P3-18); the tenant herself reads "(you)", and nobody else learns who it is.
            $row['role'] === 'tenant' => [
                !$you && $viewer->isPlatformAdmin() && is_string($row['tenant_reference'] ?? null) && $row['tenant_reference'] !== ''
                    ? 'Tenant (' . $row['tenant_reference'] . ')'
                    : 'Tenant',
                'tenant',
                'tenant',
            ],
            $row['role'] === 'institution' && $row['institution_role'] === 'endorser' => [$institution ?? 'The council', 'council', 'council'],
            default => [$institution ?? 'Institution', 'institution', 'institution'],
        };

        return ['label' => $label . ($you ? ' (you)' : ''), 'role' => $role, 'you' => $you, 'role_word' => $word];
    }

    /**
     * How the tenancy came to be on chain: two_party (confirmed by the tenant's own wallet), imported, proposed (the
     * tenant has not confirmed), or none.
     *
     * @param list<array<string, mixed>> $events
     */
    private static function attestation(array $events): string
    {
        $names = array_column($events, 'event_name');

        return match (true) {
            in_array('TenancyConfirmed', $names, true) => 'two_party',
            in_array('TenancyImported', $names, true) => 'imported',
            in_array('TenancyProposed', $names, true) => 'proposed',
            default => 'none',
        };
    }

    /**
     * Whether the chain holds the property as endorsed now: the council endorsed it (or it was imported as endorsed),
     * and no re-commit has reset that since (in chain order).
     *
     * @param list<array<string, mixed>> $events
     */
    private static function endorsed(array $events): bool
    {
        $endorsed = false;
        foreach ($events as $event) {
            $args = (array) $event['args'];
            $endorsed = match ($event['event_name']) {
                'PropertyEndorsed' => true,
                'PropertyImported' => ($args['endorsed'] ?? false) === true,
                'PropertyRecommitted' => ($args['endorsementReset'] ?? false) === true ? false : $endorsed,
                default => $endorsed,
            };
        }

        return $endorsed;
    }

    public static function recordWord(string $type): string
    {
        return ['property' => 'Property', 'tenancy' => 'Tenancy', 'certificate' => 'Certificate'][$type] ?? ucfirst($type);
    }

    private static function bytes32(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('/^0x[0-9a-fA-F]{64}$/D', $value) !== 1) {
            return null;
        }
        $value = strtolower($value);

        return $value === AnchorCalls::ZERO_BYTES32 ? null : $value;
    }
}
