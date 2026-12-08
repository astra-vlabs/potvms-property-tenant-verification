<?php
/**
 * ZIMRA "Property / landlord lookup" (new-upgrade/LOOKUPS-PLAN.md): rental history for presumptive rental income tax,
 * property-level only. No tenant identities, no household data, no street addresses.
 *
 * @var list<array{code: string, label: string, requires_text: bool}> $purposes
 * @var array<string, mixed>|null $result
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$by = (string) old('by', $result['by'] ?? 'stand_number');
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
?>
<div class="page-header">
    <div>
        <h1>Property and landlord lookup</h1>
        <p class="muted mb-0">The rental history of a property, or a landlord's portfolio and lettings, for presumptive rental income tax. Property level only: tenants are never shown.</p>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<div class="dash">
    <section class="card span-8" aria-labelledby="lk-zimra-form">
        <h2 id="lk-zimra-form" class="sr-only">Look up a property or a landlord</h2>
        <div class="ws-lk-gate"><?= icon('chart-bar') ?><p><strong>Gate: tax purpose, property level.</strong> Every lookup states its purpose and is recorded, matched or not.</p></div>
        <form method="post" action="<?= e(url('/institution/lookup')) ?>" novalidate>
            <?= csrf_field() ?>
            <fieldset class="<?= e($fieldClass('by')) ?>">
                <legend>Look up <span class="req" aria-hidden="true">*</span></legend>
                <div class="ws-lk-choice">
                    <label><input type="radio" name="by" value="stand_number"<?= $by === 'stand_number' ? ' checked' : '' ?>> A property, by stand number</label>
                    <label><input type="radio" name="by" value="landlord_entity"<?= $by === 'landlord_entity' ? ' checked' : '' ?>> A landlord, by POTVMS code</label>
                </div>
            </fieldset>
            <div class="<?= e($fieldClass('query')) ?>">
                <label for="query">Stand number or landlord code <span class="req" aria-hidden="true">*</span></label>
                <input id="query" name="query" type="text" required maxlength="60" autocomplete="off" placeholder="STAND 889 BELVEDERE or KOPJE">
                <?php if (error('query') !== null): ?><span class="error-text"><?= e(error('query')) ?></span><?php endif; ?>
            </div>
            <div class="form-row">
                <div class="<?= e($fieldClass('purpose_code')) ?>">
                    <label for="purpose_code">Purpose <span class="req" aria-hidden="true">*</span></label>
                    <select id="purpose_code" name="purpose_code" required>
                        <?php foreach ($purposes as $purpose): ?>
                            <option value="<?= e($purpose['code']) ?>"<?= old('purpose_code') === $purpose['code'] ? ' selected' : '' ?>><?= e($purpose['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="<?= e($fieldClass('lookup_reason')) ?>">
                    <label for="lookup_reason">Stated purpose</label>
                    <input id="lookup_reason" name="lookup_reason" type="text" maxlength="255" autocomplete="off" placeholder="Required for “Other”">
                    <span class="hint">Stored encrypted; the audit log keeps only its length and a digest.</span>
                    <?php if (error('lookup_reason') !== null): ?><span class="error-text"><?= e(error('lookup_reason')) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="actions">
                <button type="submit" class="btn btn-primary"><?= icon('search') ?>Look up</button>
            </div>
        </form>
    </section>

    <aside class="card card-canvas span-4 ws-lk-aside" aria-labelledby="lk-zimra-what">
        <h2 id="lk-zimra-what">What the lookup shows</h2>
        <ul class="list-check">
            <li>Let and vacant periods of the property or each unit</li>
            <li>Tenancies started and months let, per year</li>
            <li>Changes of management (the landlord entity)</li>
            <li>For a landlord: its portfolio and lettings per year</li>
        </ul>
        <p class="ws-lk-never"><?= icon('shield') ?><span>Never a tenant, a household, an identity number or a street address.</span></p>
    </aside>
</div>

<?php if ($result !== null): ?>
    <div class="section-head section-head-lg ws-lk-result-head"><div><h2 id="lk-zimra-result">Result</h2></div></div>
    <?php if (!$result['found']): ?>
        <section class="card ws-lk-none" aria-live="polite" aria-labelledby="lk-zimra-result">
            <?= icon('search') ?>
            <div>
                <h2>Nothing matches</h2>
                <p>No registered <?= e($result['by'] === 'stand_number' ? 'property has that stand number' : 'landlord has that code') ?>. Check the spelling: stand numbers are matched in full (e.g. “Stand 4521 Avondale”).</p>
                <p class="ws-lk-receipt"><span>Lookup <span class="ref"><?= e($result['reference']) ?></span></span><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span></p>
            </div>
        </section>
    <?php elseif ($result['property'] !== null): ?>
        <?php $property = $result['property']; require __DIR__ . '/../../partials/lookup-property.php'; ?>
    <?php else: ?>
        <?php $entity = $result['entity']; $managedNow = count(array_filter($entity['portfolio'], static fn (array $p): bool => $p['managed_now'])); ?>
        <div class="dash" aria-live="polite">
            <section class="record-hero is-valid span-12" aria-labelledby="lk-entity-ref">
                <div class="record-main">
                    <p class="eyebrow eyebrow-plain">Landlord history · <?= e($result['reference']) ?></p>
                    <div class="record-head">
                        <p class="record-ref" id="lk-entity-ref"><?= e($entity['name']) ?></p>
                        <?= status_badge('institution', $entity['status'], null, 'badge-lg') ?>
                    </div>
                    <dl class="record-facts">
                        <div><dt>POTVMS code</dt><dd class="ref"><?= e($entity['code']) ?></dd></div>
                        <div><dt>Kind</dt><dd><?= e($entity['type'] === 'managing_agency' ? 'Managing agency' : 'Individual landlord') ?></dd></div>
                        <div><dt>On POTVMS since</dt><dd><?= e(format_date($entity['registered'])) ?></dd></div>
                    </dl>
                    <p class="ws-lk-receipt"><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span><span>Recorded in the audit log; the result itself is not stored.</span></p>
                </div>
            </section>
            <div class="kpi-row span-12">
                <?= Chart::statTile('Properties managed now', $managedNow) ?>
                <?= Chart::statTile('Properties ever managed', count($entity['portfolio'])) ?>
                <?= Chart::statTile('Confirmed tenancies', (int) $entity['tenancies'], ['hint' => 'created by this landlord']) ?>
            </div>
            <section class="card span-8" aria-labelledby="lk-entity-portfolio">
                <div class="section-head"><div><h2 id="lk-entity-portfolio">Portfolio</h2><p class="muted">Every property this landlord manages or managed.</p></div></div>
                <?php if ($entity['portfolio'] === []): ?>
                    <p class="ws-lk-empty"><?= icon('info') ?><span>No properties on record.</span></p>
                <?php else: ?>
                    <div class="table-wrap">
                        <table class="table">
                            <thead><tr><th scope="col">Property</th><th scope="col">Place</th><th scope="col">Managed</th><th scope="col" class="text-right">Let now</th></tr></thead>
                            <tbody>
                            <?php foreach ($entity['portfolio'] as $p): ?>
                                <tr>
                                    <td><strong><?= e(LandlordPropertyName::display($p['stand_number'])) ?></strong><span class="ws-lk-purpose-note"><?= e(label($p['property_type'])) ?><?= $p['occupancy_type'] === 'multi' ? ', ' . e($p['active_units']) . ' units' : '' ?></span></td>
                                    <td><?= e(trim(($p['locality'] ?? '') . ', ' . $p['city'], ', ')) ?></td>
                                    <td class="nowrap"><?= e(format_date($p['managed_from'])) ?> – <?= $p['managed_now'] ? 'now' : e(format_date((string) $p['managed_to'])) ?></td>
                                    <td class="text-right"><?= e($p['let_now']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            </section>
            <section class="card span-4" aria-labelledby="lk-entity-years">
                <div class="section-head"><div><h2 id="lk-entity-years">Lettings per year</h2><p class="muted">Tenancies started and unit-months let.</p></div></div>
                <div class="table-wrap">
                    <table class="table table-keep">
                        <thead><tr><th scope="col">Year</th><th scope="col" class="text-right">Started</th><th scope="col" class="text-right">Months let</th></tr></thead>
                        <tbody>
                        <?php foreach (array_reverse($entity['per_year']) as $year): ?>
                            <tr><th scope="row"><?= e($year['year']) ?></th><td class="text-right"><?= e($year['tenancies_started']) ?></td><td class="text-right"><?= e($year['months_let']) ?></td></tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </section>
        </div>
    <?php endif; ?>
<?php endif; ?>
