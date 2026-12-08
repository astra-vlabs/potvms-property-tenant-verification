<?php
/**
 * The council's "Property lookup" (new-upgrade/LOOKUPS-PLAN.md): a stand in the council's jurisdiction city only,
 * with its endorsement, occupancy, households (aggregate) and management history. No names. A stand elsewhere
 * reads exactly like an unknown one.
 *
 * @var list<array{code: string, label: string, requires_text: bool}> $purposes
 * @var string|null $jurisdiction
 * @var array<string, mixed>|null $result
 */
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
?>
<div class="page-header">
    <div>
        <h1>Property lookup</h1>
        <p class="muted mb-0">The history of a property in <?= e($jurisdiction ?? 'your jurisdiction') ?>: its endorsement, when it was let or vacant, how many households lived there and who managed it.</p>
    </div>
</div>

<?php require __DIR__ . '/../partials/form_errors.php'; ?>

<div class="dash">
    <section class="card span-8" aria-labelledby="lk-council-form">
        <h2 id="lk-council-form" class="sr-only">Look up a property</h2>
        <?php if ($jurisdiction === null): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-search') ?></div>
                <p>Your council has no jurisdiction city on record yet, so no property can be looked up. Ask the platform administrator to set it on your institution.</p>
            </div>
        <?php else: ?>
            <div class="ws-lk-gate"><?= icon('map-pin') ?><p><strong>Gate: your jurisdiction, <?= e($jurisdiction) ?>.</strong> Only stands in <?= e($jurisdiction) ?> are answered; every lookup states its purpose and is recorded.</p></div>
            <form method="post" action="<?= e(url('/council/lookup')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="<?= e($fieldClass('query')) ?>">
                    <label for="query">Stand number <span class="req" aria-hidden="true">*</span></label>
                    <input id="query" name="query" type="text" required maxlength="60" autocomplete="off" placeholder="STAND 4521 AVONDALE">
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
                    <button type="submit" class="btn btn-primary"><?= icon('search') ?>Look up property</button>
                </div>
            </form>
        <?php endif; ?>
    </section>

    <aside class="card card-canvas span-4 ws-lk-aside" aria-labelledby="lk-council-what">
        <h2 id="lk-council-what">What the lookup shows</h2>
        <ul class="list-check">
            <li>Registration and endorsement</li>
            <li>Let and vacant periods, and lettings per year</li>
            <li>Households living there and their size, per year (counts)</li>
            <li>Changes of management</li>
        </ul>
        <p class="ws-lk-never"><?= icon('shield') ?><span>Never a name, a tenant, an identity number or a street address. Individual landlords are not named.</span></p>
    </aside>
</div>

<?php if ($result !== null): ?>
    <div class="section-head section-head-lg ws-lk-result-head"><div><h2 id="lk-council-result">Result</h2></div></div>
    <?php if (!$result['found']): ?>
        <section class="card ws-lk-none" aria-live="polite" aria-labelledby="lk-council-result">
            <?= icon('search') ?>
            <div>
                <h2>No property in <?= e($result['jurisdiction']) ?> has that stand number</h2>
                <p>Check the stand number. Properties outside your jurisdiction are not shown.</p>
                <p class="ws-lk-receipt"><span>Lookup <span class="ref"><?= e($result['reference']) ?></span></span><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span></p>
            </div>
        </section>
    <?php else: ?>
        <?php $property = $result['property']; require __DIR__ . '/../partials/lookup-property.php'; ?>
    <?php endif; ?>
<?php endif; ?>
