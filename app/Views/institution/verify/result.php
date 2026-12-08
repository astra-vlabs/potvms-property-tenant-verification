<?php
/**
 * Institution verifier: the result of one verification, shaped by access level and outcome.
 * The service has already removed everything this level and outcome may not see: no match and
 * not verified carry no certificate; the certified address appears only for a consented,
 * current confirmation. This view renders what it gets and adds nothing.
 *
 * @var array{reference: string, checked_at: string, outcome: string, lookup_type: string, with_consent: bool,
 *     purpose_label: string, purpose_text: string|null,
 *     certificate: array{reference: string, issued_at: string, expires_at: string, status: string}|null,
 *     residence: array{disclosed: bool, address: string|null, city: string}|null} $result
 */

use App\Services\Dashboards\InstitutionCheckLabels;

$outcome = $result['outcome'];
[$class, $title, $message] = match (true) {
    $outcome === 'verified_current' && $result['with_consent'] => [
        'result-valid',
        'Residence confirmed',
        'The person with the national ID you entered currently lives at the property this certificate certifies, and consented to this check.',
    ],
    $outcome === 'verified_current' => ['result-valid', 'Certificate valid', 'This certificate is genuine and currently valid.'],
    $outcome === 'verified_historical' => [
        'result-warning',
        'Past residence only',
        'The person lived at the certified property under this certificate, but that tenancy has ended. Current residence is NOT confirmed.',
    ],
    $outcome === 'certificate_expired' => ['result-warning', 'Certificate expired', 'This certificate has expired and is no longer proof of residence.'],
    $outcome === 'certificate_revoked' => ['result-invalid', 'Certificate revoked', 'This certificate has been revoked and is not valid.'],
    $outcome === 'not_verified' => [
        'result-invalid',
        'Not verified',
        "The details supplied could not be confirmed. Ask the customer to check their national ID and consent code (each code works only once).",
    ],
    default => ['result-invalid', 'No matching record', 'No certificate matches the reference or link you entered.'],
};
// The drawing repeats the verdict: a certificate that holds, one that does not, or nothing found.
[$art, $edge] = match ($outcome) {
    'verified_current' => [$result['with_consent'] ? 'result-verified' : 'certificate-valid', 'is-valid'],
    // Past residence: the tenancy has ended, so its certificate is normally revoked or expired; draw the
    // certificate as it now stands (a void seal), and a sealed one only while it is still valid.
    'verified_historical' => [($result['certificate']['status'] ?? '') === 'valid' ? 'solution-certificate' : 'certificate-revoked', 'is-expired'],
    'certificate_expired' => ['certificate-revoked', 'is-expired'],
    'certificate_revoked' => ['certificate-revoked', 'is-revoked'],
    // Nothing could be confirmed and nothing is shown: the magnifier that finds nothing, never a check mark,
    // and a neutral edge like no match (the verdict above carries the colour; the record has no status).
    'not_verified' => ['empty-search', ''],
    default => ['empty-search', ''],
};
// The same words as the dashboard, the verification history and the reports.
$lookupText = InstitutionCheckLabels::LOOKUPS;
$certificate = $result['certificate'];
?>
<div class="page-header">
    <div>
        <h1>Verification result</h1>
        <p class="muted">Reference <span class="ref"><?= e($result['reference']) ?></span> · <?= e(format_date($result['checked_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/institution/verifications')) ?>"><?= icon('clock') ?>Verification history</a>
        <a class="btn btn-primary" href="<?= e(url('/institution/verify')) ?>">Verify another <?= icon('arrow-right') ?></a>
    </div>
</div>

<div class="result result-lg <?= e($class) ?>" role="status">
    <p class="result-title"><?= e($title) ?></p>
    <p class="mb-0"><?= e($message) ?></p>
</div>

<section class="record-hero<?= $edge !== '' ? ' ' . e($edge) : '' ?>" aria-labelledby="result-record">
    <div class="record-main">
        <?php if ($certificate !== null): ?>
            <p class="eyebrow eyebrow-plain">Proof of residence certificate</p>
            <div class="record-head">
                <p class="record-ref" id="result-record"><?= e($certificate['reference']) ?></p>
                <?= status_badge('certificate', (string) $certificate['status'], null, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div><dt>Issued</dt><dd><?= e(format_date($certificate['issued_at'])) ?></dd></div>
                <div><dt>Expiry date</dt><dd><?= e(format_date($certificate['expires_at'])) ?></dd></div>
                <?php if ($result['residence'] !== null): ?>
                    <div>
                        <dt>Certified address</dt>
                        <dd>
                            <?php if ($result['residence']['disclosed']): ?>
                                <?= e($result['residence']['address']) ?>, <?= e($result['residence']['city']) ?>
                            <?php else: ?>
                                Address withheld at holder's request (<?= e($result['residence']['city']) ?>)
                            <?php endif; ?>
                        </dd>
                    </div>
                <?php endif; ?>
            </dl>
        <?php else: ?>
            <p class="eyebrow eyebrow-plain">Verification record</p>
            <div class="record-head">
                <p class="record-ref" id="result-record"><?= e($result['reference']) ?></p>
                <?= status_badge('outcome', $outcome, $title, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div><dt>Checked at</dt><dd><?= e(format_date($result['checked_at'], true)) ?></dd></div>
                <div><dt>Purpose</dt><dd><?= e($result['purpose_label']) ?><?= $result['purpose_text'] !== null ? ': ' . e($result['purpose_text']) : '' ?></dd></div>
                <div><dt>Looked up by</dt><dd><?= e($lookupText[$result['lookup_type']] ?? label($result['lookup_type'])) ?></dd></div>
            </dl>
            <p class="small muted mt-1 mb-0">Nothing about a certificate or its holder is shown for this outcome.</p>
        <?php endif; ?>
    </div>
    <div class="record-media"><?= illustration($art) ?></div>
</section>

<?php if ($certificate !== null): ?>
<section class="card" aria-labelledby="this-check">
    <div class="section-head"><div><h2 id="this-check">This check</h2></div></div>
    <dl class="record-facts ws-inst-check-facts">
        <div><dt>Verification reference</dt><dd class="ref"><?= e($result['reference']) ?></dd></div>
        <div><dt>Checked at</dt><dd><?= e(format_date($result['checked_at'], true)) ?></dd></div>
        <div><dt>Purpose</dt><dd><?= e($result['purpose_label']) ?><?= $result['purpose_text'] !== null ? ': ' . e($result['purpose_text']) : '' ?></dd></div>
        <div><dt>Looked up by</dt><dd><?= e($lookupText[$result['lookup_type']] ?? label($result['lookup_type'])) ?></dd></div>
        <div><dt>Recorded outcome</dt><dd><?= e(InstitutionCheckLabels::checkText($outcome, $result['lookup_type'])) ?></dd></div>
    </dl>
</section>
<?php endif; ?>

<p class="small muted">This result has been recorded in your institution's verification history and in the audit log.</p>
