<?php
/**
 * Tenant: my certificates. The certificate valid now leads as the page's record (with how much
 * of its validity is left); expired and revoked ones follow as a compact history; then the
 * certificate requests. When a request cannot be made yet (identity not checked, or no confirmed
 * tenancy lived in now) the page says why and links to the next step instead of offering a
 * request button that cannot work.
 *
 * @var bool $has_profile
 * @var list<array<string, mixed>> $certificates  newest first, with live_status
 * @var list<array<string, mixed>> $requests
 * @var array<string, mixed>|null $current  the valid certificate + days_left, days_total (TenantCertificatePageService)
 * @var string|null $request_block  'identity', 'tenancy' or null
 * @var int $id_documents
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$property = static fn (array $row): string => LandlordPropertyName::withUnit((string) $row['stand_number'], $row['unit_label'] ?? null)
    . ', ' . $row['city'];
$counts = array_count_values(array_map(static fn (array $c): string => (string) $c['live_status'], $certificates));
$open = array_values(array_filter($requests, static fn (array $r): bool => in_array($r['status'], ['requested', 'under_review', 'more_info_requested'], true)));
$history = array_values(array_filter($certificates, static fn (array $c): bool => $current === null || $c['id'] !== $current['id']));
$canRequest = $has_profile && $request_block === null;
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
?>
<div class="page-header">
    <div>
        <h1>Certificates</h1>
        <p class="muted mb-0">A Proof of Residence Certificate replaces the landlord affidavit. Anyone can check it by scanning its QR code.</p>
    </div>
    <?php if ($canRequest): ?>
        <div class="actions">
            <a class="btn<?= $current === null ? ' btn-primary' : '' ?>" href="<?= e(url('/tenant/certificates/new')) ?>"><?= icon('plus') ?>Request a certificate</a>
        </div>
    <?php endif; ?>
</div>

<?php if (!$has_profile): ?>
    <div class="alert alert-info" role="status">Your tenant identity profile has not been set up yet, so you cannot request a certificate.</div>
<?php endif; ?>

<div class="dash">
    <?php if ($has_profile && $current === null && $request_block !== null): ?>
        <?php
        [$title, $lead, $cta, $art] = $request_block === 'identity'
            ? [
                $id_documents > 0 ? 'Your identity is being checked.' : 'Upload your ID to request a certificate.',
                $id_documents > 0
                    ? 'An administrator is reviewing the identity document you uploaded. You can request a certificate once your identity is checked; nothing is needed from you until then.'
                    : 'A certificate can be requested only once an administrator has checked your identity. Upload a copy of your national ID or passport to start.',
                $id_documents > 0 ? ['Your documents', url('/tenant/documents')] : ['Upload your ID document', url('/tenant/documents')],
                'id-upload',
            ]
            : [
                'A certificate needs a home you live in now.',
                'Request one once a tenancy your landlord recorded is confirmed by you and has started. Your POTVMS reference lets your landlord invite you.',
                ['My tenancies', url('/tenant/tenancies')],
                'step-invite-tenant',
            ];
        ?>
        <section class="focus-panel span-12 ws-tn-cert-blocked" aria-labelledby="tn-cert-blocked">
            <div class="focus-copy">
                <p class="eyebrow">Before you can request a certificate</p>
                <h2 class="focus-title" id="tn-cert-blocked"><?= e($title) ?></h2>
                <p class="focus-lead"><?= e($lead) ?></p>
                <div class="actions">
                    <a class="btn btn-primary" href="<?= e($cta[1]) ?>"><?= e($cta[0]) ?> <?= icon('arrow-right') ?></a>
                    <a class="btn" href="<?= e(url('/tenant/profile')) ?>">Your profile and trust tier</a>
                </div>
            </div>
            <div class="focus-media"><?= illustration($art) ?></div>
        </section>
    <?php endif; ?>

    <section class="span-12" aria-labelledby="tn-certs">
        <div class="section-head">
            <div>
                <h2 id="tn-certs">My certificates</h2>
                <?php if ($certificates !== []): ?>
                    <p class="kv-inline">
                        <span><strong><?= e($counts['valid'] ?? 0) ?></strong> valid</span>
                        <span><strong><?= e($counts['expired'] ?? 0) ?></strong> expired</span>
                        <span><strong><?= e($counts['revoked'] ?? 0) ?></strong> revoked</span>
                    </p>
                <?php endif; ?>
            </div>
        </div>
        <?php if ($current !== null): ?>
            <article class="record-hero is-valid ws-tn-cert-card" aria-labelledby="tn-cert-title">
                <div class="record-main">
                    <h3 class="eyebrow eyebrow-plain" id="tn-cert-title">Your proof of residence</h3>
                    <div class="record-head">
                        <a class="record-ref" href="<?= e(url('/tenant/certificates/' . $current['id'])) ?>"><?= e($current['reference']) ?></a>
                        <?= status_badge('certificate', 'valid', null, 'badge-lg') ?>
                    </div>
                    <dl class="record-facts">
                        <div class="record-fact-wide"><dt>Property</dt><dd><?= e($property($current)) ?></dd></div>
                        <div><dt>Issued</dt><dd><?= e(format_date($current['issued_at'])) ?></dd></div>
                        <div><dt>Valid until</dt><dd><?= e(format_date($current['expires_at'])) ?></dd></div>
                        <div><dt>Tenancy</dt><dd class="ref"><?= e($current['tenancy_reference']) ?></dd></div>
                    </dl>
                    <div class="ws-tn-validity">
                        <?= Chart::meter('Validity left', $current['days_left'], $current['days_total'], [
                            'valueText' => $plural((int) $current['days_left'], 'day', 'days'),
                            'hint' => 'of ' . $current['days_total'] . ', until ' . format_date($current['expires_at']),
                            'unit' => 'days',
                            'id' => 'tn-certs-validity',
                        ]) ?>
                    </div>
                    <div class="actions">
                        <a class="btn btn-primary" href="<?= e(url('/tenant/certificates/' . $current['id'] . '/download')) ?>"><?= icon('download') ?>Download PDF</a>
                        <a class="btn" href="<?= e(url('/tenant/certificates/' . $current['id'])) ?>"><?= icon('qr') ?>QR code and consent codes</a>
                    </div>
                </div>
                <div class="record-media"><?= illustration('certificate-valid') ?></div>
            </article>
        <?php endif; ?>

        <?php if ($certificates === []): ?>
            <div class="card">
                <?php if ($canRequest): ?>
                    <div class="empty-state empty-state-compact">
                        <div class="empty-art"><?= illustration('empty-documents') ?></div>
                        <p>You have no certificates yet. Request one against the tenancy you live in now.</p>
                        <div class="actions"><a class="btn btn-small" href="<?= e(url('/tenant/certificates/new')) ?>">Request a certificate</a></div>
                    </div>
                <?php else: ?>
                    <p class="ws-tn-quiet">You have no certificates yet. An issued certificate appears here with its QR code.</p>
                <?php endif; ?>
            </div>
        <?php elseif ($history === []): ?>
            <p class="ws-tn-quiet">No earlier certificates: the one above is your first.</p>
        <?php else: ?>
            <?php
            // The newest earlier certificates as compact records, each with the drawing of its state; the
            // rest (a long tenancy history) open on request as a list.
            $shownCards = 4;
            $older = array_slice($history, $shownCards);
            ?>
            <h3 class="ws-tn-cert-history-title"><?= $current !== null ? 'Earlier certificates' : 'Your certificates' ?></h3>
            <div class="ws-tn-cert-cards">
                <?php foreach (array_slice($history, 0, $shownCards) as $certificate): ?>
                    <?php
                    $status = (string) $certificate['live_status'];
                    $revoked = $status === 'revoked' && $certificate['revoked_at'] !== null;
                    ?>
                    <article class="record-hero record-hero-compact is-<?= e($status) ?>" aria-label="<?= e('Certificate ' . $certificate['reference'] . ', ' . label($status)) ?>">
                        <div class="record-main">
                            <div class="record-head">
                                <a class="record-ref" href="<?= e(url('/tenant/certificates/' . $certificate['id'])) ?>"><?= e($certificate['reference']) ?></a>
                                <?= status_badge('certificate', $status) ?>
                            </div>
                            <dl class="record-facts">
                                <div class="record-fact-wide"><dt>Property</dt><dd><?= e($property($certificate)) ?></dd></div>
                                <div><dt>Issued</dt><dd><?= e(format_date($certificate['issued_at'])) ?></dd></div>
                                <div>
                                    <dt><?= $revoked ? 'Revoked' : ($status === 'valid' ? 'Valid until' : 'Expired') ?></dt>
                                    <dd><?= e(format_date($revoked ? $certificate['revoked_at'] : $certificate['expires_at'])) ?></dd>
                                </div>
                            </dl>
                        </div>
                        <div class="record-media"><?= illustration(match ($status) {
                            'revoked' => 'certificate-revoked',
                            'expired' => 'certificate-expired',
                            default => 'certificate-valid',
                        }) ?></div>
                    </article>
                <?php endforeach; ?>
            </div>
            <?php if ($older !== []): ?>
                <details class="details-flush ws-tn-cert-older">
                    <summary>Show <?= e($plural(count($older), 'older certificate', 'older certificates')) ?></summary>
                    <ul class="ws-tn-cert-history" aria-label="Older certificates, newest first">
                        <?php foreach ($older as $certificate): ?>
                            <?php $status = (string) $certificate['live_status']; ?>
                            <li>
                                <div class="ws-tn-cert-history-main">
                                    <p class="ws-tn-cert-history-ref">
                                        <a class="ref" href="<?= e(url('/tenant/certificates/' . $certificate['id'])) ?>"><?= e($certificate['reference']) ?></a>
                                        <?= status_badge('certificate', $status) ?>
                                    </p>
                                    <span class="ws-tn-sub"><?= e($property($certificate)) ?> · tenancy <span class="ref"><?= e($certificate['tenancy_reference']) ?></span></span>
                                </div>
                                <p class="ws-tn-cert-history-dates">
                                    <span>Issued <?= e(format_date($certificate['issued_at'])) ?></span>
                                    <?php if ($status === 'revoked' && $certificate['revoked_at'] !== null): ?>
                                        <span>Revoked <?= e(format_date($certificate['revoked_at'])) ?></span>
                                    <?php else: ?>
                                        <span><?= $status === 'valid' ? 'Valid until' : 'Expired' ?> <?= e(format_date($certificate['expires_at'])) ?></span>
                                    <?php endif; ?>
                                </p>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <section class="card span-12" aria-labelledby="tn-requests">
        <div class="section-head">
            <div>
                <h2 id="tn-requests">My certificate requests</h2>
                <p class="muted"><?= $open === [] ? 'None open.' : count($open) . ' open: the administrator checks the tenancy, the property and your identity.' ?></p>
            </div>
        </div>
        <?php if ($requests === []): ?>
            <p class="ws-tn-quiet">You have not requested a certificate yet.</p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th scope="col">Reference</th>
                        <th scope="col">Property</th>
                        <th scope="col">Submitted</th>
                        <th scope="col">Status</th>
                        <th scope="col">Certificate</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($requests as $row): ?>
                        <tr>
                            <td><a class="ref" href="<?= e(url('/tenant/certificates/requests/' . $row['id'])) ?>"><?= e($row['reference']) ?></a></td>
                            <td><?= e($property($row)) ?><span class="ws-tn-sub">Tenancy <span class="ref"><?= e($row['tenancy_reference']) ?></span></span></td>
                            <td class="nowrap"><?= e(format_date($row['created_at'])) ?></td>
                            <td><?= status_badge('request', (string) $row['status']) ?></td>
                            <td>
                                <?php if ($row['certificate_id'] !== null): ?>
                                    <a class="ref" href="<?= e(url('/tenant/certificates/' . $row['certificate_id'])) ?>"><?= e($row['certificate_reference']) ?></a>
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
