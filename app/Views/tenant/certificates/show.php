<?php
/**
 * Tenant: one certificate (§5.6), drawn as the PDF shows it on an ink band (partials/certificate-stage.php,
 * real mode): the holder, the certified address, the dates and, while it is valid, its real QR code, beside
 * a phone that answers for its status the way the public check page does (Valid, Expired or Revoked; the
 * paper never changes). Then the verify link and the consent codes.
 *
 * @var array<string, mixed> $certificate
 * @var string $verify_url
 * @var list<array<string, mixed>> $consents
 * @var list<array{id: string, name: string}> $institutions
 * @var array{code: string, expires_at: string, institution_name: string|null}|null $new_consent
 * @var array{size: int, path: string}|null $qr  QR modules of the verify link (valid certificates only)
 * @var array{days_left: int, days_total: int}|null $validity
 */

use App\Core\Chart;

$status = (string) $certificate['live_status'];
$revokedOn = $certificate['revoked_at'] !== null ? (string) $certificate['revoked_at'] : null;
// The headline's date never breaks across lines ("Valid until 19 / Dec 2026").
[$titleWords, $titleDate, $lead] = match ($status) {
    'expired' => [
        'Expired on',
        format_date($certificate['expires_at']),
        'Its check page now answers Expired, so it no longer proves where you live. Request a new certificate if you still need proof of residence.',
    ],
    'revoked' => [
        $revokedOn !== null ? 'Revoked on' : 'This certificate was revoked',
        $revokedOn !== null ? format_date($revokedOn) : null,
        'Its check page now answers Revoked, so it no longer proves where you live. A printed copy still looks intact: the check is what counts.',
    ],
    default => [
        'Valid until',
        format_date($certificate['expires_at']),
        'Anyone who scans its QR code sees that it is genuine. The check shows its reference and dates, never your name, address or ID number.',
    ],
};
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
$stage = [
    'reference' => $certificate['reference'],
    'holder' => $certificate['holder_name'],
    'address' => $certificate['certified_address'],
    'city' => $certificate['city'],
    'issued' => $certificate['issued_at'],
    'validUntil' => $certificate['expires_at'],
    'status' => $status,
    'statusDate' => $revokedOn,
    'qr' => $qr,
    'id' => 'tn-cert-stage',
];
?>
<div class="page-header">
    <div>
        <h1>Certificate</h1>
        <p class="muted mb-0"><span class="ref"><?= e($certificate['reference']) ?></span> · proof of residence issued <?= e(format_date($certificate['issued_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/tenant/certificates')) ?>">Back to certificates</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($new_consent !== null): ?>
    <section class="card card-featured ws-tn-consent-new" aria-labelledby="tn-consent-new">
        <h2 id="tn-consent-new">Your consent code</h2>
        <p><span class="token-box"><?= e($new_consent['code']) ?></span></p>
        <p>
            Give this code, together with your national ID, to
            <strong><?= e($new_consent['institution_name'] ?? 'the bank or authority checking your address') ?></strong>.
            It works once and expires on <?= e(format_date($new_consent['expires_at'], true)) ?>.
            <?php if (($new_consent['scope'] ?? 'current') === 'history'): ?>
                It also lets them see your residence history by city and suburb (never addresses, landlords or your household's names).
            <?php else: ?>
                It lets them confirm only where you live now.
            <?php endif; ?>
        </p>
        <p class="small muted mb-0">This is the only time the code is shown: POTVMS keeps only a one-way fingerprint of it. If you lose it, revoke it below and create a new one.</p>
    </section>
<?php endif; ?>

<div class="dash">
    <section class="focus-panel focus-panel-ink span-12 ws-tn-stage" aria-labelledby="tn-cert-title">
        <div class="focus-copy">
            <p class="eyebrow">Proof of residence certificate</p>
            <h2 class="focus-title" id="tn-cert-title"><?= e($titleWords) ?><?php if ($titleDate !== null): ?> <span class="nowrap"><?= e($titleDate) ?></span><?php endif; ?>.</h2>
            <p class="focus-lead"><?= e($lead) ?></p>
            <?php if ($validity !== null): ?>
                <div class="ws-tn-stage-meter">
                    <?= Chart::meter('Validity left', $validity['days_left'], $validity['days_total'], [
                        'valueText' => $plural($validity['days_left'], 'day', 'days'),
                        'hint' => 'of ' . $validity['days_total'] . ', until ' . format_date($certificate['expires_at']),
                        'unit' => 'days',
                        'id' => 'tn-cert-validity',
                    ]) ?>
                </div>
            <?php endif; ?>
            <dl class="ws-tn-stage-facts">
                <div><dt>Tenancy</dt><dd class="ref"><?= e($certificate['tenancy_reference']) ?></dd></div>
                <div><dt>Issued</dt><dd><?= e(format_date($certificate['issued_at'])) ?></dd></div>
                <?php if ($status === 'revoked' && $certificate['revoked_reason'] !== null): ?>
                    <div class="ws-tn-stage-fact-wide"><dt>Reason</dt><dd><?= e($certificate['revoked_reason']) ?></dd></div>
                <?php endif; ?>
            </dl>
            <div class="actions">
                <?php if ($status === 'valid'): ?>
                    <a class="btn btn-primary" href="<?= e(url('/tenant/certificates/' . $certificate['id'] . '/download')) ?>"><?= icon('download') ?>Download PDF</a>
                <?php else: ?>
                    <a class="btn btn-primary" href="<?= e(url('/tenant/certificates/new')) ?>">Request a new certificate <?= icon('arrow-right') ?></a>
                <?php endif; ?>
            </div>
        </div>
        <div class="focus-media ws-tn-stage-media">
            <?php require __DIR__ . '/../../partials/certificate-stage.php'; ?>
        </div>
    </section>

    <?php // The Certificate Provenance Timeline while the chain layer is on (chain/provenance/_timeline.php). ?>
    <?php $provenanceOptions = ['class' => 'span-12']; require __DIR__ . '/../../chain/provenance/_timeline.php'; ?>

    <section class="card span-4" aria-labelledby="tn-verify-link">
        <div class="section-head">
            <div><h2 id="tn-verify-link">Verification link</h2></div>
        </div>
        <p>The QR code on the PDF opens this page. You can also send the link to whoever needs to check your certificate:</p>
        <p class="ws-tn-verify-url"><a class="mono" href="<?= e($verify_url) ?>"><?= e($verify_url) ?></a></p>
        <p class="small muted mb-0">The page shows only whether the certificate is valid, its reference and its dates. It never shows your name, address or ID number.</p>
    </section>

    <section class="card span-8" aria-labelledby="tn-consents">
        <div class="section-head">
            <div>
                <h2 id="tn-consents">Consent codes for banks and authorities</h2>
                <p class="muted">
                    A bank, mobile operator or ZIMRA can confirm that you currently live at the certified property only with a consent code from you.
                    Each code works once and expires after a short time. You choose what it allows: confirming where you live now,
                    or also your residence history by city and suburb, for a lender that asks for it.
                </p>
            </div>
        </div>

        <?php if ($status === 'valid'): ?>
            <form method="post" action="<?= e(url('/tenant/certificates/' . $certificate['id'] . '/consents')) ?>" class="toolbar-search ws-tn-consent-form" novalidate>
                <?= csrf_field() ?>
                <label class="sr-only" for="institution_id">Only for</label>
                <select id="institution_id" name="institution_id"<?= error('institution_id') !== null ? ' aria-invalid="true"' : '' ?>>
                    <option value="">Any bank or authority</option>
                    <?php foreach ($institutions as $institution): ?>
                        <option value="<?= e($institution['id']) ?>"><?= e($institution['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="sr-only" for="consent_scope">The code allows</label>
                <select id="consent_scope" name="scope"<?= error('scope') !== null ? ' aria-invalid="true"' : '' ?>>
                    <option value="current">Confirm where I live now</option>
                    <option value="history">Also show my residence history</option>
                </select>
                <button type="submit" class="btn btn-primary"><?= icon('key') ?>Create consent code</button>
            </form>
        <?php else: ?>
            <p class="small muted">Consent codes can only be created while the certificate is valid.</p>
        <?php endif; ?>

        <?php if ($consents === []): ?>
            <p class="ws-tn-quiet">No consent codes have been created for this certificate.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th scope="col">Created</th>
                        <th scope="col">For</th>
                        <th scope="col">Allows</th>
                        <th scope="col">Expires</th>
                        <th scope="col">Status</th>
                        <th scope="col"><span class="muted">Action</span></th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($consents as $consent): ?>
                        <tr>
                            <td class="nowrap"><?= e(format_date($consent['created_at'], true)) ?></td>
                            <td><?= e($consent['institution_name'] ?? 'Any bank or authority') ?></td>
                            <td><?= e(($consent['scope'] ?? 'current') === 'history' ? 'Current residence and history' : 'Current residence') ?></td>
                            <td class="nowrap"><?= e(format_date($consent['expires_at'], true)) ?></td>
                            <td><?= status_badge('consent', (string) $consent['state']) ?></td>
                            <td>
                                <?php if ($consent['state'] === 'active'): ?>
                                    <form method="post" action="<?= e(url('/tenant/certificates/consents/' . $consent['id'] . '/revoke')) ?>" class="inline"
                                          data-confirm="Revoke this consent code? It will stop working immediately.">
                                        <?= csrf_field() ?>
                                        <button type="submit" class="btn btn-small btn-danger">Revoke</button>
                                    </form>
                                <?php else: ?>
                                    <span class="muted">—</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>
