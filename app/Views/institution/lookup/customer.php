<?php
/**
 * "Customer lookup" for banks and other confirmation-level verifiers (new-upgrade/LOOKUPS-PLAN.md): the customer's
 * residence history at city/locality level, behind the customer's history consent code. A refused lookup reads the
 * same whatever the reason (no oracle). Results are rendered, never stored.
 *
 * @var list<array{code: string, label: string, requires_text: bool}> $purposes
 * @var array<string, mixed>|null $result
 */

use App\Core\Chart;

$by = (string) old('by', $result['by'] ?? 'certificate');
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
?>
<div class="page-header">
    <div>
        <h1>Customer lookup</h1>
        <p class="muted mb-0">Where a customer has lived, by city and suburb, with the customer's own consent. Ask the customer for a <strong>history</strong> consent code: they create it on their certificate page in POTVMS.</p>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<div class="dash">
    <section class="card span-8" aria-labelledby="lk-cust-form">
        <h2 id="lk-cust-form" class="sr-only">Look up a customer</h2>
        <div class="ws-lk-gate"><?= icon('key') ?><p><strong>Gate: the customer's consent.</strong> The code must carry the history scope, be unused and unexpired, and belong to the person you search. Each code works once.</p></div>
        <form method="post" action="<?= e(url('/institution/lookup')) ?>" novalidate>
            <?= csrf_field() ?>
            <fieldset class="<?= e($fieldClass('by')) ?>">
                <legend>Search by <span class="req" aria-hidden="true">*</span></legend>
                <div class="ws-lk-choice">
                    <label><input type="radio" name="by" value="certificate"<?= $by === 'certificate' ? ' checked' : '' ?>> Certificate reference</label>
                    <label><input type="radio" name="by" value="national_id"<?= $by === 'national_id' ? ' checked' : '' ?>> National ID</label>
                </div>
            </fieldset>
            <div class="form-row">
                <div class="<?= e($fieldClass('query')) ?>">
                    <label for="query">Certificate reference or national ID <span class="req" aria-hidden="true">*</span></label>
                    <input id="query" name="query" type="text" required maxlength="300" autocomplete="off" placeholder="POR-2026-DEMO01 or 63-123456 A 42">
                    <?php if (error('query') !== null): ?><span class="error-text"><?= e(error('query')) ?></span><?php endif; ?>
                </div>
                <div class="<?= e($fieldClass('consent_code')) ?>">
                    <label for="consent_code">History consent code <span class="req" aria-hidden="true">*</span></label>
                    <input id="consent_code" name="consent_code" type="text" required maxlength="20" autocomplete="off" placeholder="ABCD-EFGH">
                    <?php if (error('consent_code') !== null): ?><span class="error-text"><?= e(error('consent_code')) ?></span><?php endif; ?>
                </div>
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
                <button type="submit" class="btn btn-primary"><?= icon('search') ?>Look up history</button>
            </div>
        </form>
    </section>

    <aside class="card card-canvas span-4 ws-lk-aside" aria-labelledby="lk-cust-what">
        <h2 id="lk-cust-what">What the history shows</h2>
        <ul class="list-check">
            <li>Each residence: period, duration, city and suburb</li>
            <li>Whether a proof of residence was issued for it</li>
            <li>Addresses in the last five years</li>
            <li>Household now: its size, relationships and age bands, and whether a proof of residence is current</li>
        </ul>
        <p class="ws-lk-never"><?= icon('shield') ?><span>Never a street address, a landlord's name, a household member's name, a dispute or a rating.</span></p>
    </aside>
</div>

<?php if ($result !== null): ?>
    <div class="section-head section-head-lg ws-lk-result-head"><div><h2 id="lk-cust-result">Result</h2></div></div>
    <?php if (!$result['found']): ?>
        <section class="card ws-lk-none" aria-live="polite" aria-labelledby="lk-cust-result">
            <?= icon('lock') ?>
            <div>
                <h2>No history can be shown</h2>
                <p>Either nobody matches these details, or the consent code does not open a residence history for this person: it may be used, expired, revoked, issued for someone else or another institution, or allow only a current-residence check. Ask the customer to create a new code with “Also show my residence history”.</p>
                <p class="ws-lk-receipt"><span>Lookup <span class="ref"><?= e($result['reference']) ?></span></span><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span></p>
            </div>
        </section>
    <?php else: ?>
        <?php $s = $result['summary']; ?>
        <div class="dash" aria-live="polite">
            <section class="record-hero is-valid span-12" aria-labelledby="lk-cust-ref">
                <div class="record-main">
                    <p class="eyebrow eyebrow-plain">Consented residence history</p>
                    <div class="record-head">
                        <p class="record-ref" id="lk-cust-ref"><?= e($result['reference']) ?></p>
                        <?= status_badge('consent', 'used', 'History consent used', 'badge-lg') ?>
                    </div>
                    <dl class="record-facts">
                        <div><dt>Proof of residence</dt><dd><?php if ($s['certificate_until'] !== null): ?>Valid until <?= e(format_date($s['certificate_until'])) ?><?php elseif ($s['household_proof_until'] !== null): ?>Household proof valid until <?= e(format_date($s['household_proof_until'])) ?><?php else: ?>None current<?php endif; ?></dd></div>
                        <div><dt>Household now</dt><dd><?= $s['household_size'] === null ? 'No verified household' : e($s['household_size'] . ($s['household_size'] === 1 ? ' person' : ' people')) ?></dd></div>
                        <div><dt>Searched by</dt><dd><?= e($result['by'] === 'certificate' ? 'Certificate reference' : 'National ID') ?></dd></div>
                    </dl>
                    <p class="ws-lk-receipt"><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span><span>Recorded in the audit log; the result itself is not stored.</span></p>
                </div>
            </section>
            <div class="kpi-row span-12">
                <?= Chart::statTile('Residences on record', (int) $s['residences'], ['hint' => 'confirmed tenancies']) ?>
                <?= Chart::statTile('Addresses in 5 years', (int) $s['addresses_5y'], ['hint' => 'distinct properties']) ?>
                <?= Chart::statTile('Verified residence', $s['verified_words'], ['hint' => 'under confirmed tenancies', 'zero' => false]) ?>
            </div>
            <?php
            $panel = $result['household'];
            $panelId = 'lk-cust-household';
            $panelClass = 'span-12';
            $panelEmbedded = false;
            $panelAction = null;
            require __DIR__ . '/../../partials/household-panel.php';
            ?>
            <section class="card span-12" aria-labelledby="lk-cust-history">
                <div class="section-head"><div><h2 id="lk-cust-history">Residence history</h2><p class="muted">Newest first, by city and suburb.</p></div></div>
                <?php
                $timeline = $result['timeline'];
                $timelineLabel = 'Residence history, newest first';
                $timelineEmpty = 'No confirmed tenancies on record.';
                require __DIR__ . '/../../partials/history-timeline.php';
                ?>
            </section>
        </div>
    <?php endif; ?>
<?php endif; ?>
