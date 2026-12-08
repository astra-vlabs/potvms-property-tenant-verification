<?php

declare(strict_types=1);

namespace App\Services\Chain\Zrp;

use App\Core\AuthUser;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Uuid;
use App\Repositories\InvestigativeAccessRepository;
use App\Services\Audit;
use App\Services\Chain\AbiException;
use App\Services\Chain\ChainClients;
use App\Services\Chain\ChainDeployment;
use App\Services\Chain\ChainDeploymentException;
use App\Services\Chain\ChainKeys;
use App\Services\Chain\ChainMode;
use App\Services\Chain\ChainReader;
use App\Services\Chain\ChainRpcException;
use App\Services\Chain\ChainUnavailableException;
use App\Services\Guards\InvestigativeAccessGuard;
use App\Services\InvestigativeAccessService;

/**
 * The ZRP grant monitor (prompt feature 9; /zrp/monitor, supervisors): every grant of the supervisor's institution
 * as the InvestigativeAccess contract holds it.
 *
 *   - LIVE. Each grant's state comes from isAccessActive(key, its scope bits), read from the node at render time
 *     (ChainReader, one eth_call per grant). No job enforces an expiry: the contract simply stops answering true
 *     at expiresAt, so an expired grant greys out on its own. The indexer's derived state (ZrpChainService::panel)
 *     supplies the rest: the scope bitmask, the window, every on-chain step with its block, and the supervisor's
 *     own step to sign, if any.
 *   - COUNTDOWN. GrantCountdown gives the ring its initial state; zrp-monitor.js ticks it down and, when it reaches
 *     zero, asks live() whether the contract still confirms the grant.
 *   - REVOKE. revoke() is InvestigativeAccessService::revoke (access ends in POTVMS at once, audited, and the on-chain
 *     revocation is prepared for the supervisor's linked wallet: Path A, signed on the monitor through the
 *     chain-action partial). chainRevoke() is ZrpChainService::prepareChainRevocation for a grant that ended in
 *     POTVMS but still runs on chain. Both keep the guard's separation of duties: a supervisor never revokes their
 *     own request (and the contract would revert with SelfDecision anyway).
 *
 * Who a grant covers: the subject count always; the subjects' display labels only because the supervisor may already
 * open the request (InvestigativeAccessGuard 'view'), exactly as the request page shows them. No identifier is ever
 * shown. Audited as zrp.monitor.view (counts) and zrp.monitor.live (counts); nothing about a person in either.
 */
final class ZrpGrantMonitorService
{
    public const AUDIT_VIEW = 'zrp.monitor.view';
    public const AUDIT_LIVE = 'zrp.monitor.live';

    /** Ended grants stay on the monitor, greyed out, for this long. */
    public const ENDED_WITHIN_DAYS = 14;

    /** At most this many grants are asked about in one live() call. */
    public const LIVE_MAX = 25;

    /** How far the chain's clock may run ahead of this server's before the monitor switches to it (seconds). */
    public const CLOCK_TOLERANCE = 120;

    /** InvestigativeAccess.Status, by index. */
    private const STATUS_NAMES = ['NONE', 'PENDING', 'APPROVED', 'DENIED', 'REVOKED', 'EXPIRED'];

    public function __construct(
        private readonly Database $db,
        private readonly ChainMode $mode,
        private readonly ChainClients $clients,
        private readonly InvestigativeAccessGuard $guard,
        private readonly InvestigativeAccessRepository $requests,
        private readonly InvestigativeAccessService $access,
        private readonly ZrpChainService $chain,
        private readonly Audit $audit,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function monitor(AuthUser $supervisor): array
    {
        $this->guard->authorize($supervisor, 'supervise', ['institution_id' => $supervisor->institutionId]);
        $now = time();
        $base = [
            'state' => 'ready',
            'enabled' => $this->mode->enabled(),
            'generated_at' => date('Y-m-d H:i:s', $now),
            'now' => $now,
            'grants' => [],
            'counts' => ['live' => 0, 'soon' => 0, 'ended' => 0, 'disagree' => 0, 'awaiting' => 0],
            'reachable' => null,
            'contract' => null,
            'block' => null,
            'chain_ahead' => 0,
            'ended_days' => self::ENDED_WITHIN_DAYS,
        ];
        if (!$base['enabled']) {
            $count = count($this->requests->activeForInstitution((string) $supervisor->institutionId));
            $this->db->transaction(fn () => $this->audit->record(self::AUDIT_VIEW, context: ['chain' => false, 'active' => $count]));

            return ['state' => 'off', 'active_in_potvms' => $count] + $base;
        }
        try {
            $deployment = $this->clients->deployment();
        } catch (ChainDeploymentException) {
            return ['state' => 'no_deployment'] + $base;
        }

        $reader = $this->clients->reader();
        $reachable = true;
        $block = null;
        // The contract decides by the chain's clock (block.timestamp), so the countdowns run on it too. On a
        // development chain whose time was moved forward (evm_increaseTime, from the command line) it runs ahead of
        // this server; the page says so rather than showing a countdown the contract would contradict.
        $clock = $now;
        try {
            $latest = $reader->block('latest') ?? [];
            $quantity = static fn (mixed $v): ?int => is_string($v) && preg_match('/^0x[0-9a-f]{1,16}$/Di', $v) === 1 ? (int) hexdec($v) : null;
            $block = $quantity($latest['number'] ?? null);
            $chainTime = $quantity($latest['timestamp'] ?? null);
            if ($chainTime !== null && $chainTime > $now + self::CLOCK_TOLERANCE) {
                $clock = $chainTime;
            }
        } catch (ChainUnavailableException | ChainRpcException) {
            $reachable = false;
        }
        $grants = [];
        foreach ($this->requests->monitorForInstitution((string) $supervisor->institutionId, self::ENDED_WITHIN_DAYS) as $row) {
            if (!$this->guard->can($supervisor, 'view', $row)) {
                continue;
            }
            $grants[] = $this->grant($supervisor, $row, $deployment, $reader, $reachable, $clock);
        }
        // Live grants first, soonest end first; then the ended ones, most recently ended first.
        usort($grants, static fn (array $a, array $b): int => $a['live_state'] === $b['live_state']
            ? ($a['live_state'] === 'active' ? [$a['countdown']['end'], $a['reference']] <=> [$b['countdown']['end'], $b['reference']]
                : [$b['ended_at'], $a['reference']] <=> [$a['ended_at'], $b['reference']])
            : self::rank($a['live_state']) <=> self::rank($b['live_state']));

        $counts = $base['counts'];
        foreach ($grants as $grant) {
            $counts['live'] += $grant['live_state'] === 'active' ? 1 : 0;
            $counts['soon'] += $grant['countdown']['soon'] ? 1 : 0;
            $counts['ended'] += $grant['live_state'] === 'ended' ? 1 : 0;
            $counts['disagree'] += $grant['chain']['mismatch'] !== null ? 1 : 0;
            $counts['awaiting'] += $grant['step'] !== null && in_array($grant['step']['stage'], ['signing', 'failed'], true) ? 1 : 0;
        }
        $this->db->transaction(fn () => $this->audit->record(self::AUDIT_VIEW, context: [
            'chain' => true,
            'grants' => count($grants),
            'live' => $counts['live'],
            'reachable' => $reachable,
        ]));

        return [
            'grants' => $grants,
            'counts' => $counts,
            'reachable' => $reachable,
            'contract' => $deployment->address('InvestigativeAccess'),
            'block' => $block,
            'now' => $clock,
            'chain_ahead' => $clock - $now,
        ] + $base;
    }

    /**
     * Asks the contract again about some of the supervisor's grants (the monitor's script, when a countdown reaches
     * zero): {id, active, status} each, active null when the chain did not answer. Only requests of the
     * supervisor's institution are answered; any other id is a 403, like opening it.
     *
     * @param list<string> $ids request ids
     * @return array{checked_at: string, grants: list<array{id: string, active: bool|null, status: string|null}>}
     */
    public function live(AuthUser $supervisor, array $ids): array
    {
        $this->guard->authorize($supervisor, 'supervise', ['institution_id' => $supervisor->institutionId]);
        $ids = array_slice(array_values(array_unique(array_filter($ids, static fn (string $id): bool => Uuid::isValid($id)))), 0, self::LIVE_MAX);
        $rows = [];
        foreach ($ids as $id) {
            $row = $this->requests->find($id) ?? throw HttpException::notFound('Request not found.');
            $this->guard->authorize($supervisor, 'view', $row);
            $rows[] = $row;
        }
        $out = [];
        if ($this->mode->enabled()) {
            try {
                $deployment = $this->clients->deployment();
                $reader = $this->clients->reader();
            } catch (ChainDeploymentException) {
                $deployment = null;
                $reader = null;
            }
            $reachable = $deployment !== null;
            foreach ($rows as $row) {
                $answer = $reachable && $deployment !== null && $reader !== null
                    ? $this->ask($reader, $deployment, $row, null)
                    : ['active' => null, 'status' => null];
                $reachable = $reachable && $answer['active'] !== null;
                $out[] = ['id' => (string) $row['id']] + $answer;
            }
        } else {
            foreach ($rows as $row) {
                $out[] = ['id' => (string) $row['id'], 'active' => null, 'status' => null];
            }
        }
        $this->db->transaction(fn () => $this->audit->record(self::AUDIT_LIVE, context: [
            'asked' => count($out),
            'active' => count(array_filter($out, static fn (array $g): bool => $g['active'] === true)),
        ]));

        return ['checked_at' => date('Y-m-d H:i:s'), 'grants' => $out];
    }

    /**
     * Revokes an active grant: access ends in POTVMS at once, and the on-chain revocation is prepared for the
     * supervisor's wallet (InvestigativeAccessService::revoke; its guard, validation and audit entry).
     *
     * @return array{reference: string, revoked_at: string, chain: array{prepared: bool, anchor_id: string|null,
     *     reason: string|null, message: string|null}}
     */
    public function revoke(AuthUser $supervisor, string $id, string $reason): array
    {
        return $this->access->revoke($supervisor, $id, $reason);
    }

    /**
     * Prepares the on-chain revocation of a grant that has ended in POTVMS but still runs on chain.
     *
     * @return array{reference: string, anchor_id: string|null}
     */
    public function chainRevoke(AuthUser $supervisor, string $id): array
    {
        return $this->chain->prepareChainRevocation($supervisor, $id);
    }

    /**
     * One grant as the monitor shows it.
     *
     * @param array<string, mixed> $row InvestigativeAccessRepository::monitorForInstitution row
     * @return array<string, mixed>
     */
    private function grant(AuthUser $supervisor, array $row, ChainDeployment $deployment, ChainReader $reader, bool &$reachable, int $now): array
    {
        $id = (string) $row['id'];
        $dbStatus = (string) $row['display_status'];
        $panel = $this->chain->panel($supervisor, $row, $dbStatus) ?? ['available' => false];
        $panel += ['state' => 'not_on_chain', 'scope_mask' => null, 'scope_bits' => ZrpChainService::scopeBits(null), 'expires_unix' => null,
            'start_unix' => null, 'mismatch' => null, 'history' => [], 'step' => null, 'can' => ['revoke_on_chain' => false],
            'badge' => ZrpChainRecord::badge('not_on_chain'), 'record_key' => ChainKeys::zrpRequestKey($id)];

        // Live: the contract's own answer, for the scope the chain approved (or, before that, the one POTVMS did).
        $answer = ['active' => null, 'status' => null];
        if ($reachable) {
            $answer = $this->ask($reader, $deployment, $row, $panel['scope_mask']);
            if ($answer['active'] === null) {
                $reachable = false;
            }
        }
        $liveState = match (true) {
            $answer['active'] === true => 'active',
            $answer['active'] === false => 'ended',
            default => 'unknown',
        };

        $unix = static fn (mixed $at): ?int => $at === null ? null : ChainKeys::datetimeToChain(substr((string) $at, 0, 19));
        $start = $panel['start_unix'] ?? $unix($row['decided_at'] ?? null);
        $end = $panel['expires_unix'] ?? $unix($row['expires_at'] ?? null);
        $countdown = GrantCountdown::of(
            $start === null ? null : (int) $start,
            $end === null ? null : (int) $end,
            $now,
            // With no answer from the chain the ring shows the window by the clock, marked as unconfirmed.
            $liveState === 'active' || ($liveState === 'unknown' && in_array($panel['state'], ['active'], true)),
        );

        $subjects = [];
        foreach ($this->requests->subjects($id) as $index => $subject) {
            $subjects[] = $this->access->presentSubject($subject, $index);
        }
        $step = $panel['step'];
        if (is_array($step)) {
            // Signed here, the monitor is where the supervisor comes back to.
            $step['done_url'] = url('/zrp/monitor') . '#grant-' . strtolower((string) $row['reference']);
            $step['return_url'] = '/zrp/monitor';
        }
        $endedAt = (string) ($row['revoked_at'] ?? $row['closed_at'] ?? $row['expires_at'] ?? '');
        // Where POTVMS and the chain disagree: the indexer's comparison, or, read live, a grant POTVMS still counts as
        // active that the contract no longer confirms (e.g. by its own clock).
        $mismatch = $panel['mismatch'];
        if ($mismatch === null && $dbStatus === 'approved' && $liveState === 'ended') {
            $mismatch = [
                'tone' => 'warning',
                'code' => 'live_not_active',
                'text' => 'POTVMS still counts this grant as active, but the contract no longer confirms it'
                    . ($answer['status'] === null ? '' : ' (' . strtolower((string) $answer['status']) . ' on chain)')
                    . ', so no case data is released for it.',
            ];
        }
        $panel['mismatch'] = $mismatch;

        return [
            'id' => $id,
            'reference' => (string) $row['reference'],
            'officer_name' => (string) ($row['officer_name'] ?? ''),
            'db_status' => $dbStatus,
            'expires_at' => $row['expires_at'] ?? null,
            'decided_at' => $row['decided_at'] ?? null,
            'ended_at' => $endedAt,
            'approved_scope' => InvestigativeAccessService::scopeList($row['approved_scope'] ?? null),
            'subjects' => $subjects,
            'subject_count' => count($subjects),
            'approved_subject_count' => count(array_filter($subjects, static fn (array $s): bool => $s['status'] === 'approved')),
            'chain' => $panel,
            'live' => $answer,
            'live_state' => $liveState,
            'countdown' => $countdown,
            'step' => is_array($step) ? $step : null,
            'can_revoke' => $dbStatus === 'approved' && $this->guard->can($supervisor, 'revoke', $row),
            'own_request' => ($row['officer_user_id'] ?? null) === $supervisor->id,
            'can_chain_revoke' => (bool) ($panel['can']['revoke_on_chain'] ?? false),
        ];
    }

    /**
     * isAccessActive(key, scope) and, when it says no, statusOf(key) for why. Null answers when the chain cannot be
     * read. A grant with no scope bits cannot be active (the contract refuses a zero scope).
     *
     * @param array<string, mixed> $row
     * @return array{active: bool|null, status: string|null}
     */
    private function ask(ChainReader $reader, ChainDeployment $deployment, array $row, ?int $mask): array
    {
        $key = ChainKeys::zrpRequestKey((string) $row['id']);
        if ($mask === null || $mask === 0) {
            try {
                $mask = ChainKeys::scopeMask(InvestigativeAccessService::scopeList($row['approved_scope'] ?? null));
            } catch (\Throwable) {
                $mask = 0;
            }
        }
        try {
            $active = $mask !== 0 && ($reader->view($deployment, 'InvestigativeAccess', 'isAccessActive', [$key, $mask])[0] ?? false) === true;
            if ($active) {
                return ['active' => true, 'status' => 'APPROVED'];
            }
            $status = (int) ($reader->view($deployment, 'InvestigativeAccess', 'statusOf', [$key])[0] ?? 0);

            return ['active' => false, 'status' => self::STATUS_NAMES[$status] ?? null];
        } catch (ChainUnavailableException | ChainRpcException | AbiException) {
            return ['active' => null, 'status' => null];
        }
    }

    private static function rank(string $liveState): int
    {
        return match ($liveState) {
            'active' => 0,
            'unknown' => 1,
            default => 2,
        };
    }
}
