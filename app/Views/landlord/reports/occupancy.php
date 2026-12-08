<?php
/**
 * Property occupancy report (landlord, §5.12). Printable (menus are hidden when printed).
 *
 * The portfolio figure and the per-property meters above the table are built from exactly the rows
 * in the table (ReportService::occupancy, own institution only). "Occupied" means an active or
 * disputed tenancy that has started; a confirmed tenancy with a future start is upcoming, and an
 * invitation awaiting the tenant is pending; neither counts as occupied.
 *
 * @var array{name: string} $institution
 * @var list<array<string, mixed>> $rows
 * @var array{properties: int, spaces: int, occupied: int, vacant: int, rate: int} $summary
 * @var array{reference: string, generated_at: string} $meta
 * @var string $viewer
 * @var array{properties: list<array<string, mixed>>, pending: int, upcoming: int,
 *     cities: array{categories: list<string>, series: list<array<string, mixed>>}} $charts
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$number = static fn (int|float $n): string => Chart::number($n);
$plural = static fn (int $n, string $one, string $many): string => $number($n) . ' ' . ($n === 1 ? $one : $many);
$lead = $summary['spaces'] === 0 ? '' : $plural($summary['occupied'], 'space', 'spaces') . ' of ' . $number($summary['spaces'])
    . ' across ' . $plural($summary['properties'], 'property', 'properties') . ' ' . ($summary['occupied'] === 1 ? 'is' : 'are')
    . ' occupied; ' . $number($summary['vacant']) . ' ' . ($summary['vacant'] === 1 ? 'is' : 'are') . ' vacant.';
$coming = [];
if ($charts['pending'] > 0) {
    $coming[] = $plural($charts['pending'], 'invitation is', 'invitations are') . ' waiting for a tenant to confirm';
}
if ($charts['upcoming'] > 0) {
    $coming[] = $plural($charts['upcoming'], 'confirmed tenancy starts', 'confirmed tenancies start') . ' later';
}
?>
<div class="page-header">
    <div>
        <h1>Property occupancy report</h1>
        <p class="muted"><?= e($institution['name']) ?></p>
    </div>
    <div class="actions">
        <button type="button" class="btn" data-print>Print</button>
        <a class="btn" href="<?= e(url('/landlord/reports')) ?>">All reports</a>
    </div>
</div>

<p class="ws-rpt-meta">
    Report reference <span class="ref"><?= e($meta['reference']) ?></span> · generated <?= e(format_date($meta['generated_at'], true)) ?>
    for <?= e($viewer) ?>. To print, use your browser's print command; menus are left out of the printout.
</p>

<?php if ($rows === []): ?>
    <section class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-documents') ?></div>
            <p>Your institution does not manage any properties yet.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/properties')) ?>">Go to properties</a></div>
        </div>
    </section>
<?php else: ?>
<div class="dash ws-rpt">
    <section class="focus-panel span-12 ws-rpt-focus" aria-labelledby="rpt-focus-title">
        <div class="focus-copy">
            <p class="eyebrow">Portfolio occupancy</p>
            <p class="focus-figure ws-rpt-figure"><data value="<?= e($summary['rate']) ?>"><?= e($summary['rate']) ?></data><span class="ws-rpt-figure-unit">%</span></p>
            <h2 class="focus-title ws-rpt-focus-sub" id="rpt-focus-title">of lettable spaces are occupied today.</h2>
            <p class="focus-lead"><?= e($lead) ?><?= $coming !== [] ? ' ' . e(ucfirst(implode(', and ', $coming)) . '.') : '' ?></p>
        </div>
        <div class="focus-media ws-rpt-focus-art"><?= illustration('role-landlord') ?></div>
    </section>

    <div class="kpi-row span-12" aria-label="Portfolio figures">
        <?= Chart::statTile('Properties', $summary['properties'], ['hint' => $plural($summary['spaces'], 'lettable space', 'lettable spaces')]) ?>
        <?= Chart::statTile('Occupied spaces', $summary['occupied'], ['hint' => $summary['rate'] . '% of lettable spaces']) ?>
        <?= Chart::statTile('Vacant spaces', $summary['vacant'], ['hint' => $summary['vacant'] === 0
            ? 'Every space is let'
            : 'In ' . $plural($charts['withRoom'], 'property', 'properties')]) ?>
        <?= Chart::statTile('Awaiting a tenant', $charts['pending'], ['hint' => 'Invitations not yet confirmed']) ?>
    </div>

    <section class="card span-8" aria-labelledby="rpt-meters">
        <div class="section-head">
            <div>
                <h2 id="rpt-meters"><?= e($charts['propertyTitle']) ?></h2>
                <p class="muted">Occupied spaces of each property today, emptiest first.</p>
            </div>
        </div>
        <?php /* One list in reading order: lowest occupancy first, left to right, then down. */ ?>
        <div class="meter-list ws-rpt-meters">
            <?php foreach ($charts['properties'] as $property): ?>
                <?php
                $notes = [$property['city']];
                if ($property['endorsement'] !== 'endorsed') {
                    $notes[] = 'endorsement ' . $property['endorsement'];
                }
                if ($property['pending'] > 0) {
                    $notes[] = $property['pending'] . ' awaiting tenant';
                }
                if ($property['upcoming'] > 0) {
                    $notes[] = $property['upcoming'] . ' starting later';
                }
                ?>
                <?php /* Counts, not percentages: most properties have fewer than ten spaces (1 of 1 is not "100%"). */ ?>
                <?php /* Occupied reads as status good, as on /landlord/properties and the property page. */ ?>
                <?= Chart::meter(LandlordPropertyName::display($property['stand']), $property['occupied'], $property['spaces'], ($property['occupied'] > 0
                    ? ['status' => 'good', 'statusLabel' => $property['occupied'] === $property['spaces'] ? 'Full' : 'Occupied'] : []) + [
                    'valueText' => $number($property['occupied']) . ' of ' . $plural($property['spaces'], 'space', 'spaces'),
                    'hint' => implode(' · ', $notes),
                ]) ?>
            <?php endforeach; ?>
        </div>
    </section>
    <section class="span-4">
        <?= Chart::stacked($charts['cities']['title'], $charts['cities']['categories'], $charts['cities']['series'], [
            'status' => true,
            'subtitle' => 'Lettable spaces by city today, most spaces first',
            'orientation' => 'horizontal',
            'labels' => 'all',
            'xLabel' => 'City',
            'panel' => true,
            'heading' => 'h2',
            'id' => 'rpt-cities',
        ]) ?>
    </section>
</div>
<?php endif; ?>

<?php if ($rows !== []): ?>
<div class="section-head section-head-lg ws-rpt-tables-head">
    <div>
        <h2 id="rpt-tables">Every property and unit</h2>
        <p class="muted">The record behind the figures: each property, then each of its lettable spaces.</p>
    </div>
</div>

<section class="card ws-rpt-record" aria-labelledby="rpt-tables">
    <div class="table-wrap">
        <?php /* One tbody per property: its heading row names it once (in words, not the registry capitals), then
            its spaces. The table keeps its own card layout on phones (§D), so it opts out of app.js stacking. */ ?>
        <table class="table table-keep ws-rpt-occ">
            <thead>
            <tr>
                <th scope="col">Space</th>
                <th scope="col">Status</th>
                <th scope="col">Current tenancy</th>
                <th scope="col">Since</th>
                <th scope="col">Pending or upcoming</th>
            </tr>
            </thead>
            <?php foreach ($charts['groups'] as $group): ?>
                <tbody class="ws-rpt-occ-group">
                <tr class="ws-rpt-occ-head">
                    <th scope="rowgroup" colspan="5">
                        <div class="ws-rpt-occ-bar">
                            <span class="ws-rpt-occ-title">
                                <span class="ws-rpt-occ-name"><?= e($group['name']) ?></span>
                                <span class="ws-rpt-occ-address"><?= e($group['address']) ?></span>
                            </span>
                            <span class="ws-rpt-occ-meta">
                                <?php if ($group['endorsement'] !== 'endorsed'): ?>
                                    <?= status_badge('endorsement', $group['endorsement'], 'Endorsement ' . $group['endorsement']) ?>
                                <?php endif; ?>
                                <span class="ws-rpt-occ-count"><?= e($number($group['occupied'])) ?> of <?= e($plural($group['spaces'], 'space', 'spaces')) ?> occupied</span>
                                <a class="ws-rpt-occ-link" href="<?= e(url('/landlord/reports/tenancy-history', ['property' => $group['stand']])) ?>">History<span class="sr-only"> of <?= e($group['name']) ?></span><?= icon('arrow-right') ?></a>
                            </span>
                        </div>
                    </th>
                </tr>
                <?php foreach ($group['rows'] as $row): ?>
                    <?php $coming = $row['pending'] > 0 || $row['upcoming'] !== []; ?>
                    <tr class="ws-rpt-occ-row">
                        <th scope="row" class="ws-rpt-occ-space"><?= e($row['unit_label']) ?></th>
                        <td class="ws-rpt-occ-status">
                            <?php if ($row['occupied']): ?>
                                <span class="badge badge-success">Occupied</span>
                            <?php else: ?>
                                <span class="badge badge-muted">Vacant</span>
                            <?php endif; ?>
                        </td>
                        <td class="ws-rpt-occ-tenancy<?= $row['tenancies'] === [] ? ' is-none' : '' ?>">
                            <?php if ($row['tenancies'] === []): ?>
                                <span class="muted">—</span>
                            <?php else: ?>
                                <?php foreach ($row['tenancies'] as $tenancy): ?>
                                    <div>
                                        <?php if ($tenancy['reference'] !== null): ?>
                                            <a class="ref" href="<?= e(url('/landlord/reports/tenancy-history', ['tenancy' => $tenancy['reference']])) ?>"><?= e($tenancy['reference']) ?></a>
                                        <?php else: ?>
                                            <span class="muted">Created by a previous manager</span>
                                        <?php endif; ?>
                                        <?php if ($tenancy['status'] === 'disputed'): ?><?= status_badge('tenancy', 'disputed') ?><?php endif; ?>
                                    </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td class="ws-rpt-occ-since<?= $row['tenancies'] === [] ? ' is-none' : '' ?>">
                            <?php if ($row['tenancies'] === []): ?>
                                <span class="muted">—</span>
                            <?php else: ?>
                                <?php foreach ($row['tenancies'] as $tenancy): ?>
                                    <?php /* A card says "Since 1 May 2025" for an open-ended tenancy, a plain span for one with an end date. */ ?>
                                    <?php /* Each date stays whole: a span breaks only after its dash. */ ?>
                                    <div><?php if ($tenancy['until'] === null): ?><span class="ws-rpt-occ-since-word">Since </span><span class="nowrap"><?= e(format_date($tenancy['since'])) ?></span><?php else: ?><span class="nowrap"><?= e(format_date($tenancy['since'])) ?> –</span> <span class="nowrap"><?= e(format_date($tenancy['until'])) ?></span><?php endif; ?></div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td class="ws-rpt-occ-coming<?= $coming ? '' : ' is-none' ?>">
                            <?php if ($row['pending'] > 0): ?>
                                <span class="badge badge-warning"><?= e($row['pending']) ?> awaiting tenant</span>
                            <?php endif; ?>
                            <?php foreach ($row['upcoming'] as $startsOn): ?>
                                <span class="badge badge-info">Starts <?= e(format_date($startsOn)) ?></span>
                            <?php endforeach; ?>
                            <?= $coming ? '' : '<span class="muted">—</span>' ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            <?php endforeach; ?>
        </table>
    </div>
</section>
<?php endif; ?>
