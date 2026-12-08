<?php
/**
 * The council endorser's workspace (docs/CHAIN-ARCHITECTURE.md §2 C9): one focal block (what is ready for the
 * council's signature now), the few figures worth a glance, the queue oldest first with each property's chain
 * readiness, and what this council endorsed lately. Minimum disclosure: no address and no individual landlord's
 * name in the lists (CouncilEndorsementService).
 *
 * @var bool $enabled  the chain layer is on
 * @var list<array<string, mixed>> $queue  pending properties, each with 'chain' (readiness) or null
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var array{ready: int, not_anchored: int, changed: int, in_progress: int, endorsed_changed: int} $counts
 * @var list<array<string, mixed>> $endorsed  recently endorsed by this council
 * @var int $endorsed_total
 * @var array{state: string, address: string|null}|null $wallet
 * @var string $council_name
 * @var string $retrieved_at
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$readiness = [
    'ready' => ['Ready to endorse', 'success'],
    'not_anchored' => ['Awaiting the landlord\'s anchor', 'muted'],
    'changed' => ['Changed since anchored', 'warning'],
    'endorsed_changed' => ['Changed since endorsed', 'danger'],
    'in_progress' => ['On its way to the chain', 'info'],
];
$firstReady = null;
foreach ($queue as $row) {
    if (($row['chain']['readiness'] ?? null) === 'ready') {
        $firstReady = $row;
        break;
    }
}
$where = static fn (array $row): string => $row['city'] . ($row['locality'] !== null && $row['locality'] !== '' ? ' · ' . $row['locality'] : '');
$kind = static fn (array $row): string => label((string) $row['property_type']) . ', ' . ($row['occupancy_type'] === 'multi'
    ? ($row['active_units'] > 0 ? $plural((int) $row['active_units'], 'unit', 'units') : 'let per unit')
    : 'let as a whole');
$manager = static fn (string $type): string => $type === 'managing_agency' ? 'Managing agency' : 'Individual landlord';
?>
<div class="page-header">
    <div>
        <h1>Council endorsement</h1>
        <p class="muted mb-0"><?= e($council_name) ?> · properties awaiting endorsement, oldest first</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/account/wallet')) ?>"><?= icon('key') ?>Council wallet</a>
    </div>
</div>

<div class="dash">
    <?php if (!$enabled): ?>
        <section class="focus-panel focus-panel-canvas span-12" aria-labelledby="council-focus">
            <div class="focus-copy">
                <p class="eyebrow eyebrow-plain">Endorsement on chain is off</p>
                <h2 class="focus-title" id="council-focus">While the blockchain layer is off, the platform administrator endorses properties.</h2>
                <p class="focus-lead">
                    With the layer on, you endorse each property on chain with the council's own wallet, so the endorsement is attributable
                    to the council and not to the platform's operator. Until then this workspace shows no property of the register.
                </p>
            </div>
            <div class="focus-media"><?= illustration('role-institution') ?></div>
        </section>
    <?php elseif ($counts['ready'] > 0): ?>
        <section class="focus-panel span-12" aria-labelledby="council-focus">
            <div class="focus-copy">
                <p class="eyebrow">Needs you today</p>
                <h2 class="focus-title" id="council-focus">
                    <?= e($plural($counts['ready'], 'property is', 'properties are')) ?> ready for your endorsement on chain.
                </h2>
                <p class="focus-lead">
                    <?= $counts['ready'] === 1 ? 'It was' : 'Each was' ?> anchored by its landlord and still matches the register. Your council
                    wallet signs exactly the stand and the details you review; if they change on chain before your transaction lands, the
                    contract refuses it.
                </p>
                <div class="actions">
                    <?php if ($firstReady !== null): ?>
                        <a class="btn btn-primary" href="<?= e(url('/council/properties/' . $firstReady['id'])) ?>">Review the oldest ready property <?= icon('arrow-right') ?></a>
                    <?php else: ?>
                        <a class="btn btn-primary" href="#council-queue">Open the queue <?= icon('arrow-right') ?></a>
                    <?php endif; ?>
                </div>
                <p class="kv-inline"><span><strong><?= e(Chart::number($total)) ?></strong> awaiting endorsement, <strong><?= e(Chart::number($counts['not_anchored'])) ?></strong> of them waiting for their landlord to anchor them</span></p>
            </div>
            <div class="focus-media"><?= illustration('role-institution') ?></div>
        </section>
    <?php elseif ($total > 0): ?>
        <section class="focus-panel focus-panel-canvas span-12" aria-labelledby="council-focus">
            <div class="focus-copy">
                <p class="eyebrow eyebrow-plain">Waiting on landlords</p>
                <h2 class="focus-title" id="council-focus">Nothing is ready to endorse on chain yet.</h2>
                <p class="focus-lead">
                    <?= e($plural($total, 'property awaits', 'properties await')) ?> endorsement, but none is anchored on chain as the register holds it now.
                    A property becomes ready here as soon as its landlord anchors it, or re-commits it after an edit.
                </p>
            </div>
            <div class="focus-media"><?= illustration('role-institution') ?></div>
        </section>
    <?php else: ?>
        <section class="focus-panel focus-panel-canvas span-12" aria-labelledby="council-focus">
            <div class="focus-copy">
                <p class="eyebrow eyebrow-plain">All clear</p>
                <h2 class="focus-title" id="council-focus">The endorsement queue is clear.</h2>
                <p class="focus-lead">New properties appear here as soon as a landlord registers them. You endorse them once they are anchored on chain.</p>
            </div>
            <div class="focus-media"><?= illustration('result-verified') ?></div>
        </section>
    <?php endif; ?>

    <?php if ($enabled && $wallet !== null && $wallet['state'] !== 'ready'): ?>
        <p class="chain-message span-12">
            <?= icon('key') ?>
            <span>
                <?= match ($wallet['state']) {
                    'unbound' => 'Endorsements are signed with the council wallet linked to your account. Link it before you endorse.',
                    'wrong_role' => 'The wallet linked to your account does not hold the council role on chain.',
                    default => 'Your wallet is linked; its council role is being granted on chain. You can endorse once it is.',
                } ?>
                <a href="<?= e(url('/account/wallet')) ?>">Open your wallet</a>
            </span>
        </p>
    <?php endif; ?>

    <?php if ($enabled): ?>
    <div class="kpi-row span-12">
        <?php if ($enabled): ?>
            <?= Chart::statTile('Ready to endorse', $counts['ready'], [
                'attention' => $counts['ready'] > 0,
                'hint' => $counts['ready'] > 0 ? 'anchored and unchanged' : 'nothing to sign right now',
                'href' => $firstReady !== null ? url('/council/properties/' . $firstReady['id']) : null,
            ]) ?>
            <?= Chart::statTile('Awaiting the landlord\'s anchor', $counts['not_anchored'], ['hint' => 'not on chain yet']) ?>
            <?= Chart::statTile('Changed since anchored', $counts['changed'] + $counts['endorsed_changed'], ['hint' => 'waiting for a re-commit']) ?>
        <?php else: ?>
            <?= Chart::statTile('Awaiting endorsement', $total, ['hint' => 'oldest first below']) ?>
        <?php endif; ?>
        <?= Chart::statTile('Endorsed by your council', $endorsed_total, ['hint' => $enabled ? 'recorded after the chain confirmed them' : 'recorded in POTVMS']) ?>
    </div>

    <section class="card span-8" aria-labelledby="council-queue">
        <div class="section-head">
            <div>
                <h2 id="council-queue">Awaiting endorsement</h2>
                <p class="muted">Oldest first. The street address shows when you open a property, and the view is logged.</p>
            </div>
        </div>
        <?php if ($queue === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No property is waiting for endorsement.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table council-queue">
                    <thead>
                    <tr>
                        <th scope="col">Property</th>
                        <th scope="col">Kind</th>
                        <th scope="col">Submitted</th>
                        <?php if ($enabled): ?><th scope="col">On chain</th><?php endif; ?>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($queue as $row): ?>
                        <tr>
                            <td>
                                <a class="council-stand" href="<?= e(url('/council/properties/' . $row['id'])) ?>"><?= e(LandlordPropertyName::display($row['stand_number'])) ?></a>
                                <span class="council-where"><?= e($where($row)) ?> · <?= e($manager($row['institution_type'])) ?></span>
                            </td>
                            <td><?= e($kind($row)) ?></td>
                            <td class="nowrap"><?= e(format_date($row['submitted_at'])) ?></td>
                            <?php if ($enabled): ?>
                                <?php [$text, $tone] = $readiness[$row['chain']['readiness'] ?? 'in_progress']; ?>
                                <td class="council-ready"><span class="badge badge-<?= e($tone) ?>"><?= e($text) ?></span></td>
                            <?php endif; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $perPage = $per_page;
            $path = '/council';
            require __DIR__ . '/../partials/pagination.php';
            ?>
        <?php endif; ?>
    </section>

    <section class="span-4" aria-labelledby="council-endorsed">
        <div class="section-head">
            <div>
                <h2 id="council-endorsed">Endorsed lately</h2>
                <p class="muted">By <?= e($council_name) ?>.</p>
            </div>
        </div>
        <?php if ($endorsed === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>Nothing endorsed by your council yet.</p>
            </div>
        <?php else: ?>
            <ol class="activity-feed mb-0">
                <?php foreach ($endorsed as $row): ?>
                    <li>
                        <span class="feed-icon is-good"><?= icon('check') ?></span>
                        <p class="feed-text"><strong><?= e(LandlordPropertyName::display($row['stand_number'])) ?></strong> <span class="council-where"><?= e($where($row)) ?></span></p>
                        <time class="feed-time" datetime="<?= e(date('c', strtotime((string) $row['endorsed_at']))) ?>"><?= e(format_date((string) $row['endorsed_at'])) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>
    <?php endif; ?>
</div>

<?php if ($enabled): ?>
    <p class="muted small">Retrieved <?= e(format_date($retrieved_at, true)) ?> · this view was logged.</p>
<?php endif; ?>
