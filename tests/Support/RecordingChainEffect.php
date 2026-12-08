<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Container;
use App\Core\Database;
use App\Core\RequestContext;
use App\Services\Chain\ChainActions;
use App\Services\Chain\Effects\ChainEffect;
use App\Services\Chain\Effects\ChainEffectException;
use App\Services\Chain\Effects\ChainEffectRegistry;
use App\Services\Chain\Effects\ChainEffects;
use App\Services\Chain\Effects\TenancyCommitEffect;
use App\Services\Chain\Effects\TenancyConfirmedEffect;

/**
 * A stand-in domain effect for the chain-sync tests (docs/CHAIN-ARCHITECTURE.md §16): a confirmed
 * confirm_tenancy anchor makes its tenancy active (as the tenancy module's own effect will, through
 * TenancyService). It records every call (anchor, context user, event) and can be told to fail:
 * 'conflict' (ChainEffectException, permanent) or 'crash' (any other exception, retried).
 *
 *   $this->onEachContainer(fn (Container $c) => RecordingChainEffect::register($c));
 */
final class RecordingChainEffect implements ChainEffect
{
    /** @var list<array{anchor: string, actor: string|null, event: string|null, block: int|null}> */
    public static array $calls = [];

    public static string $mode = 'ok';

    public function __construct(private readonly Database $db, private readonly RequestContext $context)
    {
    }

    public static function reset(): void
    {
        self::$calls = [];
        self::$mode = 'ok';
    }

    /**
     * Adds this effect to the container's registry, after the real ones. It stands in for the tenancy module's
     * own proposal and confirmation effects (TenancyCommitEffect, TenancyConfirmedEffect), which are left out,
     * so the chain-sync tests exercise ChainSyncService alone (one effect per action still holds).
     */
    public static function register(Container $c): void
    {
        $replaced = [TenancyCommitEffect::class, TenancyConfirmedEffect::class];
        $c->set(
            ChainEffectRegistry::class,
            static fn (Container $inner) => new ChainEffectRegistry(
                $inner,
                array_merge(array_values(array_diff(ChainEffects::handlers(), $replaced)), [self::class]),
            ),
        );
    }

    public function supports(string $action): bool
    {
        return $action === ChainActions::CONFIRM_TENANCY;
    }

    public function apply(array $anchor, array $event): void
    {
        self::$calls[] = [
            'anchor' => (string) $anchor['id'],
            'actor' => $this->context->user()?->id,
            'event' => isset($event['event_name']) ? (string) $event['event_name'] : null,
            'block' => isset($event['block_number']) ? (int) $event['block_number'] : null,
        ];
        if (self::$mode === 'conflict') {
            throw new ChainEffectException('state_conflict', 'The tenancy is no longer awaiting confirmation.');
        }
        if (self::$mode === 'crash') {
            throw new \RuntimeException('A transient database error');
        }
        $this->db->run(
            'UPDATE tenancies SET status = ?, confirmed_at = NOW() WHERE id = ? AND status = ?',
            ['active', (string) $anchor['record_id'], 'awaiting_tenant_confirmation'],
        );
    }
}
