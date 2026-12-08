<?php
/**
 * Landlord dashboard (§7): occupancy is the one focal figure; then the few figures worth a
 * glance, the work waiting, move-in/move-out trends, open tenancies per property and recent
 * tenancy events. Every figure is the landlord's own institution's (LandlordDashboardService).
 *
 * @var \App\Core\AuthUser $user
 * @var int $properties
 * @var int $pending_endorsement
 * @var int $rejected
 * @var int $awaiting_confirmation
 * @var int $disputed
 * @var string $retrieved_at
 * @var array{spaces: int, occupied: int, vacant: int, percent: int|null, properties_with_vacancy: int,
 *     chart: array{by: string, categories: list<string>, occupied: list<int>, vacant: list<int>}} $occupancy
 * @var array{groups: list<array{property_id: string, stand_number: string, cells: list<string>}>, counts: array<string, int>,
 *     spaces: int} $spaces  every lettable space in one state, grouped by property (LandlordDashboardService::spaceMatrix)
 * @var array{properties: int, endorsed: int, units: int, multi: int, cities: int} $portfolio
 * @var int $current_tenancies
 * @var list<int> $current_series  tenancies lived in at each month end (last = today)
 * @var int $current_year_ago
 * @var int $upcoming
 * @var int $drafts
 * @var int $rateable
 * @var array{labels: list<string>, axis: list<string>, span: string, partial: string, in: list<int>, out: list<int>} $trend
 * @var array{categories: list<string>, current: list<int>, upcoming: list<int>, awaiting: list<int>, disputed: list<int>, total: int,
 *     properties: int} $open_chart
 * @var list<array{tenancy_id: string, reference: string, stand_number: string, unit_label: string|null,
 *     from_status: string|null, to_status: string, at: string, actor: string, ago: string}> $feed
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$tenancies = static fn (array $query = []): string => url('/landlord/tenancies', $query);
$hasPortfolio = $portfolio['properties'] > 0;
// What each tenancy status change means, in the landlord's words: [icon, tone, sentence].
$event = static function (array $e): array {
    $from = $e['from_status'];
    $to = $e['to_status'];

    return match (true) {
        $from === null && $to === 'draft' => ['file-text', '', 'created as a draft'],
        $to === 'awaiting_tenant_confirmation' && $from === 'draft' => ['mail', '', 'sent to the tenant'],
        $to === 'awaiting_tenant_confirmation' => ['mail', '', 'recorded and sent to the tenant'],
        $from === 'awaiting_tenant_confirmation' && $to === 'active' => ['check', 'is-good', 'confirmed by the tenant'],
        $to === 'rejected' && $e['actor'] === 'tenant' => ['x', 'is-bad', 'declined by the tenant'],
        $to === 'rejected' => ['x', '', 'invitation withdrawn'],
        $from === 'active' && $to === 'active' => ['refresh', '', 'renewed'],
        $to === 'disputed' => ['alert-triangle', 'is-bad', 'marked as disputed'],
        $from === 'disputed' && $to === 'active' => ['check', '', 'dispute resolved, back to active'],
        $to === 'ended' && $e['actor'] === 'system' => ['calendar', '', 'ended on its lease end date'],
        $to === 'ended' && $e['actor'] === 'tenant' => ['logout', '', 'move-out recorded by the tenant'],
        $to === 'ended' => ['logout', '', 'move-out recorded'],
        $to === 'terminated' => ['x-circle', 'is-bad', 'terminated early'],
        default => ['activity', '', 'now ' . strtolower(label($to))],
    };
};

// The work waiting: queues the landlord must act on first, then pipelines waiting on others.
$queues = [
    ['icon' => 'file-text', 'label' => 'Drafts to send', 'hint' => 'The tenant cannot see a draft until you send it',
        'count' => $drafts, 'href' => $tenancies(['status' => 'draft']), 'act' => true],
    ['icon' => 'alert-triangle', 'label' => 'Disputed tenancies', 'hint' => 'Resolve, or record the move-out',
        'count' => $disputed, 'href' => $tenancies(['status' => 'disputed']), 'act' => true],
    ['icon' => 'mail', 'label' => 'Invitations waiting for tenants', 'hint' => 'Sent and not yet confirmed by the tenant',
        'count' => $awaiting_confirmation, 'href' => $tenancies(['status' => 'awaiting_tenant_confirmation']), 'act' => false],
    ['icon' => 'building', 'label' => 'Properties awaiting endorsement', 'hint' => 'No certificate can be issued until the council endorses',
        'count' => $pending_endorsement, 'href' => url('/landlord/properties', ['status' => 'pending']), 'act' => false],
    ['icon' => 'star', 'label' => 'Tenancies you can rate', 'hint' => 'Confirmed tenancies your institution has not rated',
        'count' => $rateable, 'href' => url('/landlord/ratings'), 'act' => false],
];
if ($rejected > 0) {
    array_unshift($queues, ['icon' => 'x-circle', 'label' => 'Properties to correct', 'hint' => 'Not endorsed: correct the details and resubmit',
        'count' => $rejected, 'href' => url('/landlord/properties', ['status' => 'rejected']), 'act' => true]);
}
usort($queues, static fn (array $a, array $b): int => [$b['count'] > 0, $b['act']] <=> [$a['count'] > 0, $a['act']]);

$moveIns = array_sum($trend['in']);
$moveOuts = array_sum($trend['out']);
$trendTitle = match (true) {
    $moveIns + $moveOuts === 0 => 'No move-ins or move-outs this year',
    $moveIns > $moveOuts => 'Move-ins outpaced move-outs, ' . $moveIns . ' to ' . $moveOuts,
    $moveIns < $moveOuts => 'Move-outs outpaced move-ins, ' . $moveOuts . ' to ' . $moveIns,
    default => 'Move-ins and move-outs level at ' . $moveIns . ' each',
};
$yearDelta = $current_tenancies - $current_year_ago;

// Move-ins and move-outs as two small column charts on one scale: a column for one tenancy is the
// same height in both, so the pair compares month by month. Each chart tops out at its own peak,
// so its plot height follows that peak (Chart snaps heights to 8px, and to at least 80px).
$peakIn = max($trend['in'] ?: [0]);
$peakOut = max($trend['out'] ?: [0]);
$peak = max(1, $peakIn, $peakOut);
$lowPeak = max(1, min($peakIn > 0 ? $peakIn : $peak, $peakOut > 0 ? $peakOut : $peak));
$perTenancy = min(160 / $peak, max(96 / $peak, 80 / $lowPeak));
$monthRows = static fn (array $values): array => array_map(
    static fn (string $label, int $value): array => ['label' => $label, 'value' => $value],
    $trend['axis'],
    $values,
);
// A series with nothing in it stays out of the legend; colours are fixed by status, so none shift.
$withData = static fn (array $series): array => array_values(array_filter(
    $series,
    static fn (array $one): bool => array_sum($one['values']) > 0,
));
$names = static fn (array $categories): array => array_map([LandlordPropertyName::class, 'display'], $categories);

// The signature: every lettable space as one square, grouped by property, in the headline's terms
// (occupied + disputed = the spaces with a tenant living there). Each state wears its tenancy pill's
// colour and its own glyph, so colour never works alone. A small portfolio draws it beside the
// headline; a large one gets a full-width band under the focus panel instead.
$matrixStates = [
    'occupied' => ['label' => 'Occupied', 'status' => chart_status('tenancy', 'active')],
    'disputed' => ['label' => 'Occupied, disputed', 'status' => chart_status('tenancy', 'disputed'), 'glyph' => 'cross'],
    'upcoming' => ['label' => 'Starts later', 'status' => chart_status('tenancy', 'active'), 'glyph' => 'partial'],
    'invited' => ['label' => 'Invitation open', 'status' => chart_status('tenancy', 'awaiting_tenant_confirmation'), 'glyph' => 'dot'],
    'vacant' => ['label' => 'Vacant', 'status' => 'none', 'glyph' => 'hollow'],
];
// Only the states the portfolio has today are keyed (colours are fixed per state, so none shift).
$matrixStates = array_filter($matrixStates, static fn (string $key): bool => ($spaces['counts'][$key] ?? 0) > 0, ARRAY_FILTER_USE_KEY);
$matrixInFocus = count($spaces['groups']) <= 12 && $spaces['spaces'] <= 120;

// The headline's sentence names the empty spaces in the matrix's own states, so the words and the
// squares below them always add up (an invitation for the next tenant of a lived-in space is not an
// empty space; the queue and the tile count invitations).
$notLiving = $occupancy['spaces'] - $occupancy['occupied'];
$emptyWhy = [
    'upcoming' => ['with a confirmed tenant moving in later', 'a confirmed tenant moves in later'],
    'invited' => ['with an invitation open', 'an invitation is waiting for the tenant'],
    'vacant' => ['vacant', 'it is vacant'],
];
$emptyParts = [];
foreach ($emptyWhy as $key => [$many, $one]) {
    if (($spaces['counts'][$key] ?? 0) > 0) {
        $emptyParts[$key] = $notLiving === 1 ? $one : $spaces['counts'][$key] . ' ' . $many;
    }
}
$andList = static fn (array $parts): string => count($parts) > 1
    ? implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts)
    : (string) reset($parts);
$focusLead = match (true) {
    $occupancy['spaces'] === 0 => 'Add units to your multi-occupancy properties to start letting them.',
    $notLiving === 0 => 'Every lettable space has a tenant living there.',
    $notLiving === 1 => '1 space has no tenant living there yet' . ($emptyParts !== [] ? ': ' . $andList($emptyParts) : '') . '.',
    default => $notLiving . ' spaces across ' . $plural($occupancy['properties_with_vacancy'], 'property', 'properties')
        . ' have no tenant living there yet' . ($emptyParts !== [] ? ': ' . $andList(array_values($emptyParts)) : '') . '.',
};
$matrix = static fn (array $opts): string => Chart::waffle(
    'Every space in your portfolio',
    array_map(static fn (array $group): array => [
        'label' => LandlordPropertyName::display($group['stand_number']),
        'href' => url('/landlord/properties/' . $group['property_id']),
        'cells' => $group['cells'],
    ], $spaces['groups']),
    $opts + [
        'subtitle' => 'One square per lettable space today, largest property first',
        'states' => $matrixStates,
        'sort' => false,
        'unit' => 'spaces',
        'groupLabel' => 'Property',
        'id' => 'll-spaces',
        'empty' => 'No lettable spaces yet. Add units to your multi-occupancy properties.',
    ],
);
?>
<div class="page-header">
    <div>
        <h1>Dashboard</h1>
        <p class="muted mb-0">Figures as at <?= e(format_date($retrieved_at, true)) ?>. Every figure is your institution's own.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/landlord/tenancies/new')) ?>"><?= icon('plus') ?>New tenancy</a>
        <a class="btn" href="<?= e(url('/landlord/properties/new')) ?>">Register a property</a>
    </div>
</div>

<?php if ($rejected > 0): ?>
    <div class="alert alert-warning" role="status">
        <?= e($rejected) ?> <?= $rejected === 1 ? 'property was' : 'properties were' ?> not endorsed.
        Correct the details and save to resubmit:
        <a href="<?= e(url('/landlord/properties', ['status' => 'rejected'])) ?>">view rejected properties</a>.
    </div>
<?php endif; ?>

<?php ob_start(); ?>
    <section class="card <?= $hasPortfolio ? 'span-4' : 'span-12' ?>" aria-labelledby="ll-feed">
        <div class="section-head">
            <div>
                <h2 id="ll-feed">Recent tenancy activity</h2>
                <p class="muted">Status changes on your tenancies, newest first.</p>
            </div>
            <a class="section-link" href="<?= e(url('/landlord/activity')) ?>">Activity log <?= icon('arrow-right') ?></a>
        </div>
        <?php if ($feed === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No tenancies yet. Register a property, then create a tenancy and invite the tenant.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/tenancies/new')) ?>">Create a tenancy</a></div>
            </div>
        <?php else: ?>
            <ol class="activity-feed mb-0">
                <?php foreach ($feed as $entry): ?>
                    <?php [$icon, $tone, $sentence] = $event($entry); ?>
                    <li>
                        <span class="feed-icon <?= e($tone) ?>"><?= icon($icon) ?></span>
                        <p class="feed-text">
                            <a class="ref" href="<?= e(url('/landlord/tenancies/' . $entry['tenancy_id'])) ?>"><?= e($entry['reference']) ?></a>
                            <?= e($sentence) ?>
                            <span class="ws-ll-feed-where"><?= e(LandlordPropertyName::withUnit($entry['stand_number'], $entry['unit_label'])) ?></span>
                        </p>
                        <time class="feed-time" datetime="<?= e(date('c', strtotime($entry['at']))) ?>"><?= e($entry['ago']) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>
<?php $feedCard = (string) ob_get_clean(); ?>

<div class="dash">
    <?php if (!$hasPortfolio): ?>
        <section class="focus-panel span-12" aria-labelledby="ll-focus-title">
            <div class="focus-copy">
                <p class="eyebrow">Start your portfolio</p>
                <h2 class="focus-title" id="ll-focus-title">Register your first property.</h2>
                <p class="focus-lead">Add a stand and its units, then record who lives there. Once the council endorses the
                    property and the tenant confirms, your tenants can prove where they live.</p>
                <div class="actions">
                    <a class="btn btn-primary" href="<?= e(url('/landlord/properties/new')) ?>">Register a property <?= icon('arrow-right') ?></a>
                </div>
            </div>
            <div class="focus-media"><?= illustration('step-register-property') ?></div>
        </section>
    <?php else: ?>
        <section class="focus-panel focus-panel-canvas span-12 ws-ll-focus" aria-labelledby="ll-focus-title">
            <div class="focus-copy">
                <h2 class="eyebrow" id="ll-focus-title">Occupancy today</h2>
                <?php if ($occupancy['percent'] !== null): ?>
                    <?= Chart::hero('Spaces with a tenant living there', $occupancy['percent'], $occupancy['occupied'] . ' of ' . $plural($occupancy['spaces'], 'lettable space', 'lettable spaces'), [
                        'suffix' => '%',
                        'class' => 'ws-ll-hero',
                    ]) ?>
                <?php else: ?>
                    <p class="focus-title">No lettable spaces yet.</p>
                <?php endif; ?>
                <p class="focus-lead"><?= e($focusLead) ?></p>
                <p class="kv-inline">
                    <span><strong><?= e($portfolio['properties']) ?></strong> <?= $portfolio['properties'] === 1 ? 'property' : 'properties' ?></span>
                    <span><strong><?= e($portfolio['units']) ?></strong> <?= $portfolio['units'] === 1 ? 'unit' : 'units' ?></span>
                    <span><strong><?= e($portfolio['cities']) ?></strong> <?= $portfolio['cities'] === 1 ? 'city' : 'cities' ?></span>
                </p>
                <div class="actions">
                    <?php if ($awaiting_confirmation > 0): ?>
                        <a class="btn btn-primary" href="<?= e($tenancies(['status' => 'awaiting_tenant_confirmation'])) ?>">Review open invitations <?= icon('arrow-right') ?></a>
                        <a class="btn" href="<?= e(url('/landlord/properties')) ?>">All properties</a>
                    <?php elseif ($occupancy['vacant'] > 0): ?>
                        <a class="btn btn-primary" href="<?= e(url('/landlord/tenancies/new')) ?>">Record a tenancy <?= icon('arrow-right') ?></a>
                        <a class="btn" href="<?= e(url('/landlord/properties')) ?>">All properties</a>
                    <?php else: ?>
                        <a class="btn btn-primary" href="<?= e(url('/landlord/properties')) ?>">View your properties <?= icon('arrow-right') ?></a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="focus-media<?= $matrixInFocus ? ' ws-ll-matrix' : '' ?>">
                <?php if ($matrixInFocus): ?>
                    <?= $matrix(['heading' => 'h3']) ?>
                <?php else: ?>
                    <?php $byCity = $occupancy['chart']['by'] === 'city'; ?>
                    <?php // A space with a tenant living there is the same "good" status as "Living there" below. ?>
                    <?= Chart::stacked(
                        $byCity ? 'Occupancy by city' : 'Occupancy by property',
                        $names($occupancy['chart']['categories']),
                        $withData([
                            ['name' => 'Occupied', 'values' => $occupancy['chart']['occupied'], 'status' => 'good'],
                            ['name' => 'Vacant', 'values' => $occupancy['chart']['vacant'], 'slot' => 'other'],
                        ]),
                        [
                            'subtitle' => 'Lettable spaces today, largest ' . ($byCity ? 'city' : 'property') . ' first',
                            'status' => true,
                            'orientation' => 'horizontal',
                            'xLabel' => $byCity ? 'City' : 'Property',
                            'heading' => 'h3',
                            'id' => 'll-occupancy',
                            'empty' => 'No lettable spaces yet.',
                        ],
                    ) ?>
                <?php endif; ?>
            </div>
        </section>

        <?php if (!$matrixInFocus): ?>
            <section class="span-12 ws-ll-matrix-band" aria-label="Every space in your portfolio">
                <?= $matrix(['panel' => true, 'heading' => 'h2', 'columns' => 12]) ?>
            </section>
        <?php endif; ?>

        <div class="kpi-row span-12" aria-label="Portfolio figures">
            <?= Chart::statTile('Properties', $portfolio['properties'], [
                'hint' => $portfolio['endorsed'] . ' endorsed'
                    . ($pending_endorsement > 0 ? ', ' . $pending_endorsement . ' awaiting endorsement' : '')
                    . ($rejected > 0 ? ', ' . $rejected . ' not endorsed' : ''),
                'href' => url('/landlord/properties'),
            ]) ?>
            <?= Chart::statTile('Units', $portfolio['units'], [
                'hint' => 'in ' . $plural($portfolio['multi'], 'multi-occupancy property', 'multi-occupancy properties'),
                'zero' => $portfolio['multi'] === 0,
            ]) ?>
            <?= Chart::statTile('Current tenancies', $current_tenancies, [
                'spark' => $current_series,
                // The last point is today, not a month end: the running month is marked "to date".
                'partial' => true,
                'delta' => $yearDelta,
                'deltaSuffix' => '',
                'deltaGood' => $yearDelta >= 0,
                'hint' => 'since the end of ' . $trend['labels'][0],
                'href' => url('/landlord/tenants'),
            ]) ?>
            <?= Chart::statTile('Awaiting tenant confirmation', $awaiting_confirmation, [
                'attention' => true,
                'hint' => $awaiting_confirmation > 0 ? 'invitations sent to tenants' : 'No invitation is waiting',
                'href' => $tenancies(['status' => 'awaiting_tenant_confirmation']),
            ]) ?>
        </div>

        <section class="span-8" aria-labelledby="ll-queues">
            <div class="section-head">
                <div>
                    <h2 id="ll-queues">Work waiting</h2>
                    <p class="muted">Yours to act on first; a clear queue needs nothing from you.</p>
                </div>
                <a class="section-link" href="<?= e($tenancies()) ?>">All tenancies <?= icon('arrow-right') ?></a>
            </div>
            <ul class="queue-list">
                <?php foreach ($queues as $queue): ?>
                    <?php $state = $queue['count'] === 0 ? 'is-zero' : ($queue['act'] ? 'is-attention' : ''); ?>
                    <li<?= $state !== '' ? ' class="' . e($state) . '"' : '' ?>>
                        <a href="<?= e($queue['href']) ?>">
                            <span class="queue-icon"><?= icon($queue['icon']) ?></span>
                            <span class="queue-text"><strong><?= e($queue['label']) ?></strong><span class="queue-hint"><?= e($queue['hint']) ?></span></span>
                            <span class="queue-count"><?= $queue['count'] > 0 ? e(Chart::number($queue['count'])) : 'Clear' ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </section>

        <section class="span-4" aria-label="Open tenancies by property">
            <?= Chart::stacked(
                $open_chart['total'] > 0
                    ? $plural($open_chart['total'], 'open tenancy', 'open tenancies') . ' across ' . $plural($open_chart['properties'], 'property', 'properties')
                    : 'Tenancies by status, per property',
                $names($open_chart['categories']),
                $withData([
                    ['name' => 'Living there', 'values' => $open_chart['current'], 'status' => 'good'],
                    ['name' => 'Starts later', 'values' => $open_chart['upcoming'], 'slot' => 'other'],
                    ['name' => 'Awaiting tenant', 'values' => $open_chart['awaiting'], 'status' => 'warning'],
                    ['name' => 'Disputed', 'values' => $open_chart['disputed'], 'status' => chart_status('tenancy', 'disputed')],
                ]),
                [
                    'subtitle' => 'Tenancies by status, per property, busiest first — today',
                    'status' => true,
                    'orientation' => 'horizontal',
                    'xLabel' => 'Property',
                    'panel' => true,
                    'heading' => 'h2',
                    'id' => 'll-open',
                    'empty' => 'No open tenancies. Record a tenancy and invite the tenant to fill a space.',
                ],
            ) ?>
        </section>

        <section class="card span-8 ws-ll-moves" id="ll-moves" aria-labelledby="ll-moves-title">
            <div class="section-head">
                <div>
                    <h2 id="ll-moves-title"><?= e($trendTitle) ?></h2>
                    <p class="muted">Confirmed tenancies by the month they started and the month they ended, <?= e($trend['span']) ?>
                        (* <?= e($trend['partial']) ?> to date).</p>
                </div>
            </div>
            <?php if ($moveIns + $moveOuts === 0): ?>
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-chart') ?></div>
                    <p>Move-ins and move-outs appear here once tenants confirm their tenancies.</p>
                </div>
            <?php else: ?>
                <div class="ws-ll-moves-pair">
                    <?php foreach ([['Move-ins', $trend['in'], $moveIns, 1, 'in'], ['Move-outs', $trend['out'], $moveOuts, 2, 'out']] as [$name, $values, $sum, $slot, $key]): ?>
                        <?= Chart::bars($name, $monthRows($values), [
                            'orientation' => 'vertical',
                            'slot' => $slot,
                            'height' => (int) round(max($values) > 0 ? max($values) * $perTenancy : 80),
                            'summary' => ['value' => Chart::number($sum), 'label' => 'in 12 months'],
                            'xLabel' => 'Month',
                            'valueLabel' => $name,
                            'partial' => true,
                            'heading' => 'h3',
                            'id' => 'll-moves-' . $key,
                        ]) ?>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <?= $feedCard ?>

    <?php endif; ?>

    <?php if (!$hasPortfolio): ?>
        <?= $feedCard ?>
    <?php endif; ?>
</div>
