<?php

declare(strict_types=1);

namespace App\Services\Chain\Effects;

/**
 * What a CONFIRMED chain anchor changes in POTVMS (docs/CHAIN-ARCHITECTURE.md §13, §16). ChainSyncService calls
 * apply() once per confirmed anchor whose action supports() accepts, inside one database transaction that also
 * sets chain_anchors.applied_at and writes the chain.anchor.apply audit entry. So an effect:
 *
 *  - changes domain rows through the normal services (their guards and their own audit entries), never with
 *    raw SQL of its own; the anchor's acting user is the request context's user while it runs (the actor()
 *    helper of AbstractChainEffect loads it as an AuthUser);
 *  - is idempotent against the database: when the row already shows the state (the demo seed re-enacts
 *    history that MySQL already holds), it changes nothing and returns normally;
 *  - throws ChainEffectException(reason) when the chain and the database cannot be reconciled (the row moved
 *    on to another state): the anchor stays "confirmed, not applied" with that reason, for good; any other
 *    exception rolls back and is retried a few times (a transient database error);
 *  - reads the event, not the browser: $event is the chain_events row the indexer matched (with 'args', the
 *    decoded arguments), [] when there is none.
 *
 * Register every effect class in ChainEffects (one place).
 */
interface ChainEffect
{
    public function supports(string $action): bool;

    /**
     * @param array<string, mixed> $anchor the chain_anchors row (status confirmed, applied_at NULL), locked
     * @param array<string, mixed> $event  the confirming chain_events row with 'args', or []
     */
    public function apply(array $anchor, array $event): void;
}
