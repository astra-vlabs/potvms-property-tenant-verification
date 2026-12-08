<?php
/**
 * Institution verifier: verify a certificate (Level 1), optionally confirm residence with consent (Level 2).
 *
 * @var list<array{code: string, label: string, requires_text: int}> $purposes
 * @var string $level
 */
$confirmation = $level === 'confirmation';
?>
<div class="page-header">
    <div>
        <h1>Verify a certificate</h1>
        <p class="muted">
            <?php if ($confirmation): ?>
                Your institution has Level 2 access: you can check a certificate and, with the customer's consent code, confirm that they currently live at the certified address.
            <?php else: ?>
                Your institution has Level 1 access: you can check whether a certificate is valid, and see its reference and dates.
            <?php endif; ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/institution/verifications')) ?>"><?= icon('clock') ?>Verification history</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<div class="dash">
    <section class="card span-7" aria-labelledby="verify-form-title">
        <h2 id="verify-form-title" class="sr-only">Check details</h2>
        <form method="post" action="<?= e(url('/institution/verify')) ?>" novalidate autocomplete="off">
            <?= csrf_field() ?>

            <div class="field ws-inst-ref-field<?= error('certificate') !== null ? ' has-error' : '' ?>">
                <label for="certificate">Certificate reference or QR link <span class="req" aria-hidden="true">*</span></label>
                <input id="certificate" name="certificate" type="text" required maxlength="300" spellcheck="false"
                       value="<?= e(old('certificate')) ?>" placeholder="POR-2026-XXXXXX">
                <span class="hint">Type the reference printed on the certificate, or paste the link the QR code opens.</span>
                <?php if (error('certificate') !== null): ?>
                    <span class="error-text"><?= e(error('certificate')) ?></span>
                <?php endif; ?>
            </div>

            <div class="form-row">
                <div class="field<?= error('purpose_code') !== null ? ' has-error' : '' ?>">
                    <label for="purpose_code">Purpose of this check <span class="req" aria-hidden="true">*</span></label>
                    <select id="purpose_code" name="purpose_code" required>
                        <option value="">Choose a purpose…</option>
                        <?php foreach ($purposes as $purpose): ?>
                            <option value="<?= e($purpose['code']) ?>"<?= old('purpose_code') === $purpose['code'] ? ' selected' : '' ?>><?= e($purpose['label']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <?php if (error('purpose_code') !== null): ?>
                        <span class="error-text"><?= e(error('purpose_code')) ?></span>
                    <?php endif; ?>
                </div>

                <div class="field<?= error('purpose_text') !== null ? ' has-error' : '' ?>">
                    <label for="purpose_text">Stated purpose</label>
                    <input id="purpose_text" name="purpose_text" type="text" maxlength="255" value="<?= e(old('purpose_text')) ?>">
                    <span class="hint">Required when the purpose is "Other".</span>
                    <?php if (error('purpose_text') !== null): ?>
                        <span class="error-text"><?= e(error('purpose_text')) ?></span>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($confirmation): ?>
                <fieldset>
                    <legend>Confirm current residence (optional)</legend>
                    <p class="small muted">
                        Enter the customer's national ID and the consent code they created in POTVMS. Leave both empty for a validity check only.
                        Each consent code works once.
                    </p>
                    <div class="form-row">
                        <div class="field<?= error('national_id') !== null ? ' has-error' : '' ?>">
                            <label for="national_id">Customer's national ID</label>
                            <input id="national_id" name="national_id" type="text" maxlength="40" spellcheck="false" placeholder="63-123456 A 42">
                            <?php if (error('national_id') !== null): ?>
                                <span class="error-text"><?= e(error('national_id')) ?></span>
                            <?php endif; ?>
                        </div>
                        <div class="field<?= error('consent_code') !== null ? ' has-error' : '' ?>">
                            <label for="consent_code">Consent code</label>
                            <input id="consent_code" name="consent_code" type="text" maxlength="20" spellcheck="false" placeholder="ABCD-EFGH">
                            <?php if (error('consent_code') !== null): ?>
                                <span class="error-text"><?= e(error('consent_code')) ?></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </fieldset>
            <?php endif; ?>

            <div class="actions">
                <button type="submit" class="btn btn-primary btn-large">Verify <?= icon('arrow-right') ?></button>
            </div>
            <p class="small muted mt-1 mb-0">Every check is recorded with your name, institution, purpose and time, including checks that find nothing.</p>
        </form>
    </section>

    <aside class="card card-canvas span-5 ws-inst-aside" aria-labelledby="verify-aside-title">
        <div class="ws-inst-aside-art"><?= illustration('step-verify-scan') ?></div>
        <h2 id="verify-aside-title">What the answer shows</h2>
        <ul class="list-check">
            <li>Whether the certificate is valid, expired or revoked</li>
            <li>Its reference, issue date and expiry date</li>
            <?php if ($confirmation): ?>
                <li>With the customer's national ID and one-time code: whether they live at the certified address now</li>
            <?php endif; ?>
        </ul>
        <p class="small muted mb-0">
            It never shows the holder's identity number, their other tenancies or who else has checked the certificate.
            <?php if (!$confirmation): ?>Confirming where someone lives needs Level 2 access.<?php endif; ?>
        </p>
    </aside>
</div>
