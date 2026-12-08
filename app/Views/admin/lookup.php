<?php
/**
 * The administrator's unified "Person history" (new-upgrade/LOOKUPS-PLAN.md): tenancies, household memberships,
 * certificates and household proofs of residence on one timeline. Registry duty; purpose-bound and audited.
 *
 * @var list<array{code: string, label: string, requires_text: bool}> $purposes
 * @var array<string, mixed>|null $result
 */

use App\Core\Chart;

$by = (string) old('by', $result['by'] ?? 'national_id');
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$types = ['national_id' => 'National ID', 'passport' => 'Passport', 'birth_certificate' => 'Birth certificate', 'reference' => 'POTVMS reference'];
?>
<div class="page-header">
    <div>
        <h1>Person history</h1>
        <p class="muted mb-0">Everything the register holds about one person, on one timeline: tenancies, household memberships, certificates and household proofs of residence.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/households')) ?>">Household queue</a>
    </div>
</div>

<?php require __DIR__ . '/../partials/form_errors.php'; ?>

<div class="dash">
    <section class="card span-8" aria-labelledby="lk-admin-form">
        <h2 id="lk-admin-form" class="sr-only">Find a person</h2>
        <div class="ws-lk-gate"><?= icon('shield-check') ?><p><strong>Gate: registry duty.</strong> State why you are looking. Every search is recorded, matched or not, and counts towards an hourly limit.</p></div>
        <form method="post" action="<?= e(url('/admin/lookup')) ?>" novalidate>
            <?= csrf_field() ?>
            <fieldset class="<?= e($fieldClass('by')) ?>">
                <legend>Find by <span class="req" aria-hidden="true">*</span></legend>
                <div class="ws-lk-choice">
                    <?php foreach ($types as $value => $text): ?>
                        <label><input type="radio" name="by" value="<?= e($value) ?>"<?= $by === $value ? ' checked' : '' ?>> <?= e($text) ?></label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="<?= e($fieldClass('query')) ?>">
                <label for="query">Number or reference <span class="req" aria-hidden="true">*</span></label>
                <input id="query" name="query" type="text" required maxlength="40" autocomplete="off" placeholder="63-123456 A 42 or TV-TEND-AI01">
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
                <button type="submit" class="btn btn-primary"><?= icon('search') ?>Show history</button>
            </div>
        </form>
    </section>

    <aside class="card card-canvas span-4 ws-lk-aside" aria-labelledby="lk-admin-what">
        <h2 id="lk-admin-what">One timeline</h2>
        <ul class="list-check">
            <li>Every confirmed tenancy, with address and landlord</li>
            <li>Every household membership, and who ended it</li>
            <li>Every certificate, valid, expired or revoked</li>
            <li>Every household proof of residence</li>
        </ul>
        <p class="ws-lk-never"><?= icon('info') ?><span>A child or another member without an account is found by the identity document the head registered.</span></p>
    </aside>
</div>

<?php if ($result !== null): ?>
    <div class="section-head section-head-lg ws-lk-result-head"><div><h2 id="lk-admin-result">Result</h2></div></div>
    <?php if (!$result['found']): ?>
        <section class="card ws-lk-none" aria-live="polite" aria-labelledby="lk-admin-result">
            <?= icon('search') ?>
            <div>
                <h2>Nobody on the register matches</h2>
                <p>No tenant profile and no household membership holds this <?= e(strtolower($types[$result['by']] ?? 'identifier')) ?>.</p>
                <p class="ws-lk-receipt"><span>Lookup <span class="ref"><?= e($result['reference']) ?></span></span><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span></p>
            </div>
        </section>
    <?php else: ?>
        <?php $person = $result['person']; $counts = $result['counts']; ?>
        <div class="dash" aria-live="polite">
            <section class="record-hero span-12<?= $person['account_status'] === 'active' ? ' is-valid' : '' ?>" aria-labelledby="lk-admin-person">
                <div class="record-main">
                    <p class="eyebrow eyebrow-plain">Person history · <?= e($result['reference']) ?></p>
                    <div class="record-head">
                        <p class="record-ref" id="lk-admin-person"><?= e($person['name']) ?></p>
                        <?php if ($person['has_account']): ?>
                            <?= status_badge('trust', $person['trust_tier'], null, 'badge-lg') ?>
                        <?php else: ?>
                            <span class="badge badge-muted badge-lg">No POTVMS account</span>
                        <?php endif; ?>
                    </div>
                    <dl class="record-facts">
                        <div><dt>POTVMS reference</dt><dd class="ref"><?= e($person['tvms_reference'] ?? '—') ?></dd></div>
                        <div><dt>Identity number</dt><dd class="mono"><?= e($person['id_masked'] ?? '—') ?></dd></div>
                        <div><dt>Account</dt><dd><?= $person['account_status'] !== null ? status_badge('user', $person['account_status']) : 'None' ?></dd></div>
                    </dl>
                    <p class="ws-lk-receipt"><span><?= e(format_date($result['at'], true)) ?></span><span>Purpose: <?= e($result['purpose']) ?></span></p>
                </div>
            </section>
            <div class="kpi-row span-12">
                <?= Chart::statTile('Tenancies', (int) $counts['tenancies']) ?>
                <?= Chart::statTile('Household memberships', (int) $counts['households']) ?>
                <?= Chart::statTile('Certificates', (int) $counts['certificates']) ?>
                <?= Chart::statTile('Household proofs', (int) $counts['proofs']) ?>
            </div>
            <?php
            $panel = $result['household'];
            $panelId = 'lk-admin-household';
            $panelClass = 'span-12';
            $panelEmbedded = false;
            $panelAction = null;
            require __DIR__ . '/../partials/household-panel.php';
            ?>
            <section class="card span-12" aria-labelledby="lk-admin-timeline">
                <div class="section-head"><div><h2 id="lk-admin-timeline">Timeline</h2><p class="muted">Current first, then newest first.</p></div></div>
                <?php
                $timeline = $result['timeline'];
                $timelineLabel = 'Person history, newest first';
                require __DIR__ . '/../partials/history-timeline.php';
                ?>
            </section>
        </div>
    <?php endif; ?>
<?php endif; ?>
