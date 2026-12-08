<?php
/**
 * One property's history for the ZIMRA and council lookups (new-upgrade/LOOKUPS-PLAN.md; PropertyLookupService).
 * Property-level only: no tenant, no household member and no street address. The council variant adds households
 * per year (aggregate counts).
 *
 * @var array<string, mixed> $property
 * @var array<string, mixed> $result the lookup result (reference, at, purpose)
 */

use App\Services\Dashboards\LandlordPropertyName;

$share = static function (int $part, int $whole): string {
    $ratio = $whole > 0 ? min(1, $part / $whole) : 0;
    $width = (int) round(64 * $ratio);

    return '<span class="ws-lk-share"><svg width="64" height="8" viewBox="0 0 64 8" aria-hidden="true" focusable="false">'
        . '<rect class="ws-lk-bar-track" x="0" y="0" width="64" height="8" rx="4"></rect>'
        . ($width > 0 ? '<rect class="ws-lk-bar-fill" x="0" y="0" width="' . $width . '" height="8" rx="4"></rect>' : '')
        . '</svg>' . e($whole > 0 ? (int) round(100 * $ratio) . '%' : '—') . '</span>';
};
$multi = $property['occupancy_type'] === 'multi';
$endorsementState = match ($property['endorsement_status']) {
    'endorsed' => 'is-valid',
    'rejected' => 'is-revoked',
    default => 'is-expired',
};
?>
<div class="dash" aria-live="polite">
    <section class="record-hero <?= e($endorsementState) ?> span-12" aria-labelledby="lk-prop-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain">Property history · <?= e($result['reference']) ?></p>
            <div class="record-head">
                <p class="record-ref" id="lk-prop-ref"><?= e(LandlordPropertyName::display($property['stand_number'])) ?></p>
                <?= status_badge('endorsement', $property['endorsement_status'], null, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div><dt>City</dt><dd><?= e($property['city']) ?></dd></div>
                <div><dt>Suburb</dt><dd><?= e($property['locality'] ?? '—') ?></dd></div>
                <div><dt>Ward</dt><dd><?= e($property['ward'] ?? 'Not recorded') ?></dd></div>
                <div><dt>Kind</dt><dd><?= e(label($property['property_type'])) ?>, <?= e($multi ? count($property['spaces']) . ' units' : 'single occupancy') ?></dd></div>
                <div><dt>Managed by</dt><dd><?= e($property['manager']) ?></dd></div>
                <div><dt>Registered</dt><dd><?= e(format_date($property['registered'])) ?></dd></div>
            </dl>
            <p class="ws-lk-receipt"><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span><span>Recorded in the audit log; the result itself is not stored.</span></p>
        </div>
    </section>

    <section class="card span-<?= $property['households'] === null ? '12' : '8' ?>" aria-labelledby="lk-prop-years">
        <div class="section-head"><div><h2 id="lk-prop-years">Lettings per year</h2><p class="muted">Confirmed tenancies only<?= $multi ? ', months summed over the units' : '' ?>. The current year runs to today.</p></div></div>
        <div class="table-wrap">
            <table class="table table-keep">
                <thead><tr><th scope="col">Year</th><th scope="col" class="text-right">Tenancies started</th><th scope="col" class="text-right">Months let</th><th scope="col" class="text-right">Share of the time let</th></tr></thead>
                <tbody>
                <?php foreach (array_reverse($property['per_year']) as $year): ?>
                    <tr>
                        <th scope="row"><?= e($year['year']) ?></th>
                        <td class="text-right"><?= e($year['tenancies_started']) ?></td>
                        <td class="text-right"><?= e($year['months_let']) ?><?php if ($year['months_possible'] > 0): ?> <span class="muted">of <?= e($year['months_possible']) ?></span><?php endif; ?></td>
                        <td class="text-right"><?= $share((int) $year['months_let'], (int) $year['months_possible']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <?php if ($property['households'] !== null): ?>
        <section class="card span-4" aria-labelledby="lk-prop-hh">
            <div class="section-head"><div><h2 id="lk-prop-hh">Households over time</h2><p class="muted">Verified households living here, and their people at each year's end. Counts only.</p></div></div>
            <div class="table-wrap">
                <table class="table table-keep">
                    <thead><tr><th scope="col">Year</th><th scope="col" class="text-right">Households</th><th scope="col" class="text-right">People</th></tr></thead>
                    <tbody>
                    <?php foreach (array_reverse($property['households']) as $row): ?>
                        <tr><th scope="row"><?= e($row['year']) ?></th><td class="text-right"><?= e($row['households']) ?></td><td class="text-right"><?= e($row['people']) ?></td></tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($multi): ?>
        <section class="card span-12" aria-labelledby="lk-prop-units">
            <div class="section-head"><div><h2 id="lk-prop-units">Units</h2><p class="muted">Each unit's occupancy now and its let and vacant periods.</p></div></div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Unit</th><th scope="col">Now</th><th scope="col">Since</th><th scope="col" class="text-right">Tenancies</th><th scope="col">Periods</th></tr></thead>
                    <tbody>
                    <?php foreach ($property['spaces'] as $space): ?>
                        <tr>
                            <td class="nowrap"><strong><?= e($space['label']) ?></strong><?php if ($space['unit_status'] !== 'active'): ?> <span class="muted small">(inactive)</span><?php endif; ?></td>
                            <td><?= $space['now'] === 'let' ? status_badge('tenancy', 'active', 'Let') : status_badge('unit', 'inactive', 'Vacant') ?></td>
                            <td class="nowrap"><?= e(format_date($space['since'])) ?></td>
                            <td class="text-right"><?= e($space['tenancies']) ?></td>
                            <td class="small"><?= e(implode(' · ', array_map(static fn (array $p): string => ($p['state'] === 'let' ? 'Let ' : 'Vacant ') . format_date($p['from']) . ' – ' . ($p['to'] === null ? 'now' : format_date($p['to'])), array_slice(array_reverse($space['periods']), 0, 4)))) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>

    <section class="card span-12" aria-labelledby="lk-prop-timeline">
        <div class="section-head"><div><h2 id="lk-prop-timeline">History</h2><p class="muted">Registration, endorsement, changes of management<?= $multi ? '' : ', and let and vacant periods' ?>, newest first.</p></div></div>
        <?php
        $timeline = $property['timeline'];
        $timelineLabel = 'Property history, newest first';
        require __DIR__ . '/history-timeline.php';
        ?>
    </section>
</div>
