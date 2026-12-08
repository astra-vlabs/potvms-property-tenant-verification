<?php

declare(strict_types=1);

namespace App\Services\Chain\Zrp;

use App\Services\Chain\AnchorLifecycleService;
use App\Services\Chain\ChainActions;

/**
 * What the chain holds for one investigative request, derived from its indexed anchors (docs/CHAIN-ZRP.md).
 * Pure: it reads the rows InvestigativeChainRepository::anchorsFor() returns (each with the matched event's
 * 'args') and changes nothing, so lists and pages can show the on-chain state without calling the node.
 *
 * The states mirror InvestigativeAccess.statusOf(), as the indexer last saw it:
 *   not_on_chain  no confirmed AccessRequested (awaiting the officer's signature, in flight, or failed)
 *
 * Besides the state: 'in_flight' lists the actions sent and not settled yet, 'unsigned' those prepared for a
 * person's wallet and never sent.
 *   pending       requested on chain, no decision yet
 *   active        approved, not revoked, expiry in the future
 *   denied        denied on chain
 *   revoked       revoked on chain
 *   expired       approved, and the (latest extended) expiry has passed: the contract answers EXPIRED with
 *                 no transaction (§2 C11), so this is computed from the time, never from an event
 *
 * The contract also suspends an active grant whose officer lost the ZRP_OFFICER role; that is a registry fact,
 * not one of these anchors, so the caller adds it (ZrpChainService::officerActive). Live enforcement never
 * rests on this derivation: ZrpChainGate asks InvestigativeAccess.isAccessActive before releasing case data.
 *
 * compare() says where POTVMS and the chain disagree, in plain words, for the supervisor's pages.
 */
final class ZrpChainRecord
{
    /** Human words per action and outcome for the on-chain history list. */
    private const LABELS = [
        ChainActions::REQUEST_ACCESS => ['Requested on chain', 'Request'],
        ChainActions::DECIDE_ACCESS => ['Decided on chain', 'Decision'],
        ChainActions::EXTEND_ACCESS => ['Extended on chain', 'Extension'],
        ChainActions::REVOKE_ACCESS => ['Revoked on chain', 'Revocation'],
        ChainActions::EXPIRE_ACCESS => ['Expiry announced on chain', 'Expiry notice'],
    ];

    /** Codes of attempts that were replaced or belong to a chain that no longer exists: not history. */
    private const HIDDEN_ERRORS = ['superseded', 'stale_chain', 'chain_reset', 'chain_redeployed'];

    /**
     * @param list<array<string, mixed>> $anchors one request's anchors, oldest first, each with 'args'
     * @return array{
     *     state: string, officer: string|null, requested_scope_mask: int|null, requested_expires: int|null,
     *     requested_block: int|null, approved: bool|null, scope_mask: int|null, expires: int|null,
     *     decided_block: int|null, decided_at: int|null, supervisor: string|null, revoked_at: int|null,
     *     revoked_by: string|null, extended: int, history: list<array<string, mixed>>, in_flight: list<string>,
     *     unsigned: list<string>
     * }
     */
    public static function derive(array $anchors, int $now): array
    {
        $out = [
            'state' => 'not_on_chain',
            'officer' => null,
            'requested_scope_mask' => null,
            'requested_expires' => null,
            'requested_block' => null,
            'approved' => null,
            'scope_mask' => null,
            'expires' => null,
            'decided_block' => null,
            'decided_at' => null,
            'supervisor' => null,
            'revoked_at' => null,
            'revoked_by' => null,
            'extended' => 0,
            'history' => [],
            'in_flight' => [],
            'unsigned' => [],
        ];
        $requested = false;
        $decided = false;
        $revoked = false;
        foreach ($anchors as $anchor) {
            $action = (string) ($anchor['action'] ?? '');
            if (
                !isset(self::LABELS[$action]) || in_array((string) ($anchor['last_error'] ?? ''), self::HIDDEN_ERRORS, true)
                || ($anchor['status'] ?? '') === 'orphaned'
            ) {
                continue;
            }
            $status = (string) $anchor['status'];
            $args = is_array($anchor['args'] ?? null) ? $anchor['args'] : [];
            $block = isset($anchor['block_number']) ? (int) $anchor['block_number'] : null;
            $at = isset($anchor['block_timestamp']) ? (int) $anchor['block_timestamp'] : null;
            // In flight: sent (or queued for the bridge) and not settled yet. Unsigned: prepared for a person's
            // wallet and never sent; nothing is on its way to the chain.
            if ($status === 'submitted' || ($status === 'pending' && ($anchor['signing_path'] ?? 'A') === 'B')) {
                $out['in_flight'][] = $action;
            } elseif ($status === 'pending') {
                $out['unsigned'][] = $action;
            }
            if ($status === 'confirmed') {
                switch ($action) {
                    case ChainActions::REQUEST_ACCESS:
                        $requested = true;
                        $out['officer'] = self::address($args, 'officer') ?? self::address($anchor, 'tx_from');
                        $out['requested_scope_mask'] = self::uint($args, 'scopeMask');
                        $out['requested_expires'] = self::uint($args, 'expiresAt');
                        $out['requested_block'] = $block;
                        break;
                    case ChainActions::DECIDE_ACCESS:
                        $decided = true;
                        $out['approved'] = self::bool($args, 'approved');
                        $out['supervisor'] = self::address($args, 'supervisor') ?? self::address($anchor, 'tx_from');
                        $out['decided_block'] = $block;
                        $out['decided_at'] = $at;
                        if ($out['approved'] === true) {
                            $out['scope_mask'] = self::uint($args, 'scopeMask');
                            $out['expires'] = self::uint($args, 'expiresAt');
                        }
                        break;
                    case ChainActions::EXTEND_ACCESS:
                        $expiry = self::uint($args, 'expiresAt');
                        if ($expiry !== null && ($out['expires'] === null || $expiry > $out['expires'])) {
                            $out['expires'] = $expiry;
                        }
                        $out['extended']++;
                        break;
                    case ChainActions::REVOKE_ACCESS:
                        $revoked = true;
                        $out['revoked_at'] = $at;
                        $out['revoked_by'] = self::address($args, 'by') ?? self::address($anchor, 'tx_from');
                        break;
                }
            }
            $out['history'][] = self::historyRow($anchor, $action, $status, $args, $block, $at);
        }

        $out['state'] = match (true) {
            !$requested => 'not_on_chain',
            !$decided => 'pending',
            $out['approved'] !== true => 'denied',
            $revoked => 'revoked',
            $out['expires'] === null || $out['expires'] <= $now => 'expired',
            default => 'active',
        };

        return $out;
    }

    /**
     * Where the POTVMS record and the chain disagree, in words for a supervisor or the officer, or null when
     * they agree (or the difference is only that a confirmed step is still being recorded).
     *
     * @param string $dbStatus InvestigativeAccessService::displayStatus of the row
     * @param array<string, mixed> $derived derive()
     * @return array{tone: string, text: string, code: string}|null
     */
    public static function compare(string $dbStatus, ?int $dbScopeMask, ?int $dbExpires, array $derived, bool $officerActive): ?array
    {
        $chain = (string) $derived['state'];
        if ($dbStatus === 'approved') {
            if ($chain !== 'active') {
                return [
                    'tone' => 'danger',
                    'code' => 'db_active_chain_not',
                    'text' => 'POTVMS shows this grant as active, but the chain does not ('
                        . self::stateWords($chain) . '). No case data is released until both agree.',
                ];
            }
            if (!$officerActive) {
                return [
                    'tone' => 'danger',
                    'code' => 'officer_inactive',
                    'text' => 'The officer\'s wallet no longer holds the officer role on chain, so the contract suspends this grant.'
                        . ' No case data is released while it is suspended.',
                ];
            }
            if ($dbScopeMask !== null && $derived['scope_mask'] !== null && $dbScopeMask !== $derived['scope_mask']) {
                return [
                    'tone' => 'danger',
                    'code' => 'scope_mismatch',
                    'text' => 'The approved scope in POTVMS differs from the scope the chain holds. No case data is released until they agree.',
                ];
            }
            if ($dbExpires !== null && $derived['expires'] !== null && $dbExpires !== $derived['expires']) {
                return [
                    'tone' => 'warning',
                    'code' => 'expiry_mismatch',
                    'text' => 'The expiry in POTVMS differs from the expiry on chain. Access ends at the earlier of the two.',
                ];
            }

            return null;
        }
        if (in_array($dbStatus, ['revoked', 'closed'], true) && $chain === 'active') {
            return [
                'tone' => 'warning',
                'code' => 'chain_still_active',
                'text' => 'Access has ended in POTVMS, but the grant is still active on chain. No data is released (POTVMS'
                    . ' says no), and a supervisor can revoke it on chain so the public record matches.',
            ];
        }
        if ($dbStatus === 'denied' && $chain === 'active') {
            return [
                'tone' => 'danger',
                'code' => 'db_denied_chain_active',
                'text' => 'POTVMS shows this request as denied, but the chain holds it as approved. No data is released.',
            ];
        }
        if (in_array($dbStatus, ['approved', 'revoked', 'expired', 'closed'], true) && $chain === 'denied') {
            return [
                'tone' => 'danger',
                'code' => 'db_approved_chain_denied',
                'text' => 'The chain holds this request as denied, but POTVMS recorded an approval.',
            ];
        }

        return null;
    }

    /**
     * The state in a few words (for sentences).
     */
    public static function stateWords(string $state): string
    {
        return match ($state) {
            'not_on_chain' => 'not recorded on chain',
            'pending' => 'awaiting a decision on chain',
            'active' => 'active on chain',
            'denied' => 'denied on chain',
            'revoked' => 'revoked on chain',
            'expired' => 'expired on chain',
            default => $state,
        };
    }

    /**
     * [label, badge tone] of a state, for a status pill.
     *
     * @return array{0: string, 1: string}
     */
    public static function badge(string $state): array
    {
        return match ($state) {
            'active' => ['Active on chain', 'success'],
            'pending' => ['Requested on chain', 'warning'],
            'denied' => ['Denied on chain', 'danger'],
            'revoked' => ['Revoked on chain', 'danger'],
            'expired' => ['Expired on chain', 'muted'],
            'suspended' => ['Suspended on chain', 'danger'],
            default => ['Not on chain yet', 'muted'],
        };
    }

    /**
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function historyRow(array $anchor, string $action, string $status, array $args, ?int $block, ?int $at): array
    {
        [$done, $noun] = self::LABELS[$action];
        $stage = AnchorLifecycleService::stageOf($anchor);
        $label = match ($stage) {
            'signing' => $noun . ' awaiting signature',
            'queued' => $noun . ' queued',
            'pending' => $noun . ' sent, awaiting the chain',
            'failed' => $noun . ' did not go through',
            default => $done,
        };
        if ($action === ChainActions::DECIDE_ACCESS && $status === 'confirmed') {
            $label = self::bool($args, 'approved') === true ? 'Approved on chain' : 'Denied on chain';
        }
        $error = $anchor['last_error'] ?? null;

        return [
            'id' => (string) ($anchor['id'] ?? ''),
            'action' => $action,
            'label' => $label,
            'stage' => $stage,
            'status' => $status,
            'tx_hash' => isset($anchor['tx_hash']) ? strtolower((string) $anchor['tx_hash']) : null,
            'block' => $block,
            'at' => $at,
            'actor_name' => isset($anchor['actor_name']) ? (string) $anchor['actor_name'] : null,
            'error' => is_string($error) && preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $error) === 1 ? $error : null,
            'applied' => ($anchor['applied_at'] ?? null) !== null,
            'scope_mask' => in_array($action, [ChainActions::DECIDE_ACCESS, ChainActions::REQUEST_ACCESS], true)
                ? self::uint($args, 'scopeMask')
                : null,
            'expires' => self::uint($args, 'expiresAt'),
        ];
    }

    /**
     * @param array<string, mixed> $args
     */
    private static function uint(array $args, string $name): ?int
    {
        $value = $args[$name] ?? null;
        if (is_int($value)) {
            return $value >= 0 ? $value : null;
        }

        return is_string($value) && preg_match('/^[0-9]{1,18}$/D', $value) === 1 ? (int) $value : null;
    }

    /**
     * @param array<string, mixed> $args
     */
    private static function bool(array $args, string $name): ?bool
    {
        $value = $args[$name] ?? null;

        return match (true) {
            is_bool($value) => $value,
            $value === 'true', $value === '1', $value === 1 => true,
            $value === 'false', $value === '0', $value === 0 => false,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $args
     */
    private static function address(array $args, string $name): ?string
    {
        $value = $args[$name] ?? null;

        return is_string($value) && preg_match('/^0x[0-9a-fA-F]{40}$/D', $value) === 1 ? strtolower($value) : null;
    }
}
