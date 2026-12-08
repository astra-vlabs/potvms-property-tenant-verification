<?php

declare(strict_types=1);

namespace Tests\Feature\Chain\zrp;

use App\Services\Chain\ChainActions;
use App\Services\Chain\Zrp\ZrpChainRecord;
use App\Services\Chain\Zrp\ZrpChainService;
use PHPUnit\Framework\TestCase;

/**
 * ZrpChainRecord (pure): an investigative request's on-chain state from its indexed anchors, as
 * InvestigativeAccess.statusOf would answer it (expiry derived from the time, §2 C11), and where POTVMS and the
 * chain disagree. Replaced and orphaned attempts are not history.
 */
final class ZrpChainRecordTest extends TestCase
{
    private const OFFICER = '0x28a8746e75304c0780e011bed21c72cd78cd535e';
    private const SUPERVISOR = '0xaca94ef8bd5ffee41947b4585a84bda5a3d3da6e';
    private const NOW = 1_800_000_000;

    /**
     * @param array<string, mixed> $args
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    private static function anchor(string $action, string $status, array $args = [], array $extra = []): array
    {
        static $block = 10;

        return $extra + [
            'id' => bin2hex(random_bytes(4)),
            'action' => $action,
            'status' => $status,
            'signing_path' => 'A',
            'tx_hash' => $status === 'pending' ? null : '0x' . str_repeat('ab', 32),
            'block_number' => in_array($status, ['confirmed', 'reverted'], true) ? ++$block : null,
            'block_timestamp' => $status === 'confirmed' ? self::NOW - 100 : null,
            'last_error' => null,
            'applied_at' => $status === 'confirmed' ? '2026-09-26 10:00:00' : null,
            'actor_name' => 'Insp. Test',
            'args' => $args,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function granted(int $expires): array
    {
        return [
            self::anchor(ChainActions::REQUEST_ACCESS, 'confirmed', [
                'officer' => self::OFFICER, 'scopeMask' => '7', 'expiresAt' => (string) ($expires + 50),
            ]),
            self::anchor(ChainActions::DECIDE_ACCESS, 'confirmed', [
                'supervisor' => self::SUPERVISOR, 'approved' => true, 'scopeMask' => '3', 'expiresAt' => (string) $expires,
            ]),
        ];
    }

    public function testTheStatesMirrorTheContract(): void
    {
        $this->assertSame('not_on_chain', ZrpChainRecord::derive([], self::NOW)['state']);
        $pendingOnly = [self::anchor(ChainActions::REQUEST_ACCESS, 'pending')];
        $derived = ZrpChainRecord::derive($pendingOnly, self::NOW);
        $this->assertSame(['not_on_chain', [], [ChainActions::REQUEST_ACCESS]], [$derived['state'], $derived['in_flight'], $derived['unsigned']]);
        $sent = ZrpChainRecord::derive([self::anchor(ChainActions::REQUEST_ACCESS, 'submitted')], self::NOW);
        $this->assertSame([[ChainActions::REQUEST_ACCESS], []], [$sent['in_flight'], $sent['unsigned']], 'sent, not settled');

        $requested = [self::anchor(ChainActions::REQUEST_ACCESS, 'confirmed', [
            'officer' => self::OFFICER, 'scopeMask' => '5', 'expiresAt' => '1800001000',
        ])];
        $derived = ZrpChainRecord::derive($requested, self::NOW);
        $this->assertSame(
            ['pending', self::OFFICER, 5, 1_800_001_000],
            [$derived['state'], $derived['officer'], $derived['requested_scope_mask'], $derived['requested_expires']],
        );

        $active = ZrpChainRecord::derive(self::granted(self::NOW + 3600), self::NOW);
        $this->assertSame(
            ['active', 3, self::NOW + 3600, self::SUPERVISOR],
            [$active['state'], $active['scope_mask'], $active['expires'], $active['supervisor']],
        );
        $this->assertSame('expired', ZrpChainRecord::derive(self::granted(self::NOW), self::NOW)['state'], 'expiry needs no transaction');

        $denied = ZrpChainRecord::derive([
            $requested[0],
            self::anchor(ChainActions::DECIDE_ACCESS, 'confirmed', [
                'supervisor' => self::SUPERVISOR, 'approved' => false, 'scopeMask' => '0', 'expiresAt' => '0',
            ]),
        ], self::NOW);
        $this->assertSame(['denied', null], [$denied['state'], $denied['scope_mask']]);

        $extended = array_merge(self::granted(self::NOW + 3600), [
            self::anchor(ChainActions::EXTEND_ACCESS, 'confirmed', ['expiresAt' => (string) (self::NOW + 7200)]),
        ]);
        $derived = ZrpChainRecord::derive($extended, self::NOW);
        $this->assertSame(['active', self::NOW + 7200, 1], [$derived['state'], $derived['expires'], $derived['extended']]);

        $revoked = array_merge($extended, [self::anchor(ChainActions::REVOKE_ACCESS, 'confirmed', ['by' => self::SUPERVISOR])]);
        $this->assertSame('revoked', ZrpChainRecord::derive($revoked, self::NOW)['state']);
    }

    public function testReplacedRevertedAndOrphanedAttemptsChangeNothing(): void
    {
        $anchors = array_merge(self::granted(self::NOW + 3600), [
            self::anchor(ChainActions::REVOKE_ACCESS, 'failed', [], ['last_error' => 'superseded']),
            self::anchor(ChainActions::REVOKE_ACCESS, 'orphaned'),
            self::anchor(ChainActions::REVOKE_ACCESS, 'reverted', [], ['last_error' => 'AccessNotActive']),
        ]);
        $derived = ZrpChainRecord::derive($anchors, self::NOW);

        $this->assertSame('active', $derived['state']);
        $this->assertCount(3, $derived['history'], 'the replaced and the orphaned attempts are not history');
        $last = $derived['history'][2];
        $this->assertSame(['Revocation did not go through', 'failed', 'AccessNotActive'], [$last['label'], $last['stage'], $last['error']]);
        $this->assertSame('Approved on chain', $derived['history'][1]['label']);
    }

    public function testDisagreementsAreNamed(): void
    {
        $active = ZrpChainRecord::derive(self::granted(self::NOW + 3600), self::NOW);
        $none = ZrpChainRecord::derive([], self::NOW);

        $this->assertNull(ZrpChainRecord::compare('approved', 3, self::NOW + 3600, $active, true));
        $this->assertSame('db_active_chain_not', ZrpChainRecord::compare('approved', 3, self::NOW + 3600, $none, true)['code'] ?? null);
        $this->assertSame('officer_inactive', ZrpChainRecord::compare('approved', 3, self::NOW + 3600, $active, false)['code'] ?? null);
        $this->assertSame('scope_mismatch', ZrpChainRecord::compare('approved', 7, self::NOW + 3600, $active, true)['code'] ?? null);
        $this->assertSame('expiry_mismatch', ZrpChainRecord::compare('approved', 3, self::NOW + 60, $active, true)['code'] ?? null);
        $this->assertSame('chain_still_active', ZrpChainRecord::compare('revoked', 3, null, $active, true)['code'] ?? null);
        $this->assertSame('chain_still_active', ZrpChainRecord::compare('closed', 3, null, $active, true)['code'] ?? null);
        $this->assertSame('db_denied_chain_active', ZrpChainRecord::compare('denied', null, null, $active, true)['code'] ?? null);
        $this->assertNull(ZrpChainRecord::compare('pending', null, null, $none, true));
        $this->assertNull(ZrpChainRecord::compare('denied', null, null, $none, true), 'a denial the chain never held is not a disagreement');
    }

    public function testTheScopeBitsReadHighestFirst(): void
    {
        $this->assertSame(
            [['bit' => 4, 'on' => true, 'scope' => 'tenancy_history'], ['bit' => 2, 'on' => false, 'scope' => 'current_residence'],
                ['bit' => 1, 'on' => true, 'scope' => 'identity_summary']],
            ZrpChainService::scopeBits(5),
        );
        $this->assertSame([false, false, false], array_column(ZrpChainService::scopeBits(null), 'on'));
    }
}
