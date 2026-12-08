<?php
/**
 * ZRP supervisor: the grant monitor (prompt feature 9; docs/CHAIN-ZRP.md). Every grant of the institution as the
 * InvestigativeAccess contract holds it, read live at render: live grants as cards with a countdown ring to the
 * expiry the contract holds, then the grants that ended in the last two weeks, greyed out because the contract no
 * longer confirms them. public/assets/js/chain/zrp-monitor.js ticks the rings and, when one reaches zero, asks the
 * contract again; without JavaScript the page shows the state at render and the reload button re-reads the chain.
 *
 * @var string $state ready | off | no_deployment
 * @var bool $enabled
 * @var string $generated_at
 * @var int $now
 * @var list<array<string, mixed>> $grants
 * @var array{live: int, soon: int, ended: int, disagree: int, awaiting: int} $counts
 * @var bool|null $reachable
 * @var string|null $contract
 * @var int|null $block
 * @var int $ended_days
 * @var int|null $active_in_potvms (layer off)
 */

use App\Core\Chart;

$liveGrants = array_values(array_filter($grants, static fn (array $g): bool => $g['live_state'] !== 'ended'));
$endedGrants = array_values(array_filter($grants, static fn (array $g): bool => $g['live_state'] === 'ended'));
$short = static fn (?string $hex): string => $hex === null ? '—' : substr($hex, 0, 10) . '…' . substr($hex, -6);
?>
<div class="page-header">
    <div>
        <h1>Grant monitor</h1>
        <p class="muted mb-0">
            <?php if ($state === 'ready'): ?>
                Your institution's grants as the InvestigativeAccess contract answers for them, read live at <?= e(format_date($generated_at, true)) ?><?= $block !== null ? ' (block ' . e(number_format($block)) . ')' : '' ?>. A grant ends the moment the contract stops confirming it: no job has to run.
            <?php else: ?>
                Your institution's grants as the blockchain holds them.
            <?php endif; ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/grants')) ?>">Active grants</a>
        <?php if ($state === 'ready'): ?>
            <a class="btn btn-primary" href="<?= e(url('/zrp/monitor')) ?>"><?= icon('refresh') ?>Read the chain again</a>
        <?php endif; ?>
    </div>
</div>

<!--flash-->
<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($state !== 'ready'): ?>
    <section class="focus-panel focus-panel-canvas" aria-labelledby="zrp-mon-off">
        <div class="focus-copy">
            <p class="eyebrow eyebrow-plain">Blockchain layer</p>
            <?php if ($state === 'off'): ?>
                <h2 class="focus-title" id="zrp-mon-off">The blockchain layer is switched off: POTVMS alone enforces your grants.</h2>
                <p class="focus-lead">
                    <?= e(($active_in_potvms ?? 0) === 1 ? '1 grant is' : ($active_in_potvms ?? 0) . ' grants are') ?> active in POTVMS. With the layer on, this page shows each one as the contract answers for it, with a live countdown to the moment the contract stops confirming it.
                </p>
            <?php else: ?>
                <h2 class="focus-title" id="zrp-mon-off">No contracts are deployed on the configured chain yet.</h2>
                <p class="focus-lead">Until the InvestigativeAccess contract is deployed and indexed, no grant can be read from the chain. With the layer on, case data is withheld meanwhile.</p>
            <?php endif; ?>
            <div class="actions"><a class="btn btn-primary" href="<?= e(url('/zrp/grants')) ?>">Open active grants <?= icon('arrow-right') ?></a></div>
        </div>
        <div class="focus-media"><?= illustration('role-police') ?></div>
    </section>
    <?php return; ?>
<?php endif; ?>

<?php if ($chain_ahead > 300): ?>
    <p class="chain-message zrp-mon-banner" role="note"><?= icon('clock') ?><span><strong>This development chain's clock reads <?= e(format_date(date('Y-m-d H:i:s', $now), true)) ?>,</strong> <?= e(\App\Services\Chain\Zrp\GrantCountdown::words($chain_ahead)) ?> ahead of POTVMS: its time was moved forward from the command line for a demonstration. The contract decides by its own clock, so the countdowns below run on it too.</span></p>
<?php endif; ?>
<?php if ($reachable === false): ?>
    <p class="chain-message is-bad zrp-mon-banner" role="status"><?= icon('alert-triangle') ?><span><strong>The chain did not answer.</strong> Each grant below shows what the indexer last saw; none is confirmed now, so the officers' case data is withheld until the chain answers again.</span></p>
<?php endif; ?>

<div class="dash" data-zrp-monitor data-zrp-live-url="<?= e(url('/zrp/monitor/live')) ?>">
    <div class="kpi-row span-12">
        <?= Chart::statTile('Live on chain', $counts['live'], ['hint' => 'the contract confirms them now']) ?>
        <?= Chart::statTile('Ending within 72 hours', $counts['soon'], ['hint' => 'by the contract\'s own clock', 'attention' => $counts['soon'] > 0]) ?>
        <?= Chart::statTile('POTVMS and chain disagree', $counts['disagree'], ['hint' => $counts['disagree'] > 0 ? 'no case data while they differ' : 'every grant agrees']) ?>
        <?= Chart::statTile('Awaiting your signature', $counts['awaiting'], ['hint' => 'steps to sign on chain']) ?>
    </div>

    <section class="span-12 zrp-mon-section" aria-labelledby="zrp-mon-live-title">
        <div class="section-head">
            <div>
                <h2 id="zrp-mon-live-title">Live grants</h2>
                <p class="muted">Soonest end first. The ring is the part of each grant's window still open; it runs down to the expiry the contract holds.</p>
            </div>
            <?php if ($contract !== null): ?>
                <span class="zrp-mon-contract" title="<?= e($contract) ?>"><?= icon('nodes', 'icon-sm') ?>InvestigativeAccess <span class="chain-hash"><?= e($short($contract)) ?></span></span>
            <?php endif; ?>
        </div>
        <?php if ($liveGrants === []): ?>
            <div class="card">
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                    <p>No grant of your institution is active on chain now.</p>
                    <div class="actions"><a class="btn btn-small" href="<?= e(url('/zrp/review')) ?>">Pending requests</a></div>
                </div>
            </div>
        <?php else: ?>
            <div class="zrp-mon-grid">
                <?php foreach ($liveGrants as $grant): ?>
                    <?php require __DIR__ . '/_grant.php'; ?>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </section>

    <?php if ($endedGrants !== []): ?>
        <section class="span-12 zrp-mon-section" aria-labelledby="zrp-mon-ended-title">
            <div class="section-head">
                <div>
                    <h2 id="zrp-mon-ended-title">No longer active on chain</h2>
                    <p class="muted">Grants of the last <?= e($ended_days) ?> days the contract no longer confirms: expired by its own clock, revoked, or never recorded.</p>
                </div>
            </div>
            <div class="zrp-mon-grid is-ended">
                <?php foreach ($endedGrants as $grant): ?>
                    <?php require __DIR__ . '/_grant.php'; ?>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<script src="<?= e(asset('js/chain/zrp-monitor.js')) ?>?v=<?= e((string) @filemtime(dirname(__DIR__, 4) . '/public/assets/js/chain/zrp-monitor.js')) ?>" defer></script>
