<?php
/**
 * Platform administrator: every issued certificate (references, statuses and dates only).
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var string $status
 * @var string|null $q
 */
$filters = [
    'all' => 'All certificates',
    'valid' => 'Valid',
    'expired' => 'Expired',
    'revoked' => 'Revoked',
];
$filtered = $status !== 'all' || $q !== null;
?>
<div class="page-header">
    <div>
        <h1>Certificates</h1>
        <p class="muted mb-0">Every Proof of Residence Certificate issued on the platform, newest first. Status is shown as it is right now.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/verification-requests')) ?>">Certificate requests</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<nav class="chip-group" aria-label="Filter certificates by status">
    <?php foreach ($filters as $value => $text): ?>
        <a class="chip" href="<?= e(url('/admin/certificates', array_filter(['status' => $value === 'all' ? null : $value, 'q' => $q], static fn (?string $v): bool => $v !== null))) ?>"<?= $status === $value ? ' aria-current="true"' : '' ?>><?= e($text) ?></a>
    <?php endforeach; ?>
</nav>

<form method="get" action="<?= e(url('/admin/certificates')) ?>" class="filters" role="search">
    <?php if ($status !== 'all'): ?>
        <input type="hidden" name="status" value="<?= e($status) ?>">
    <?php endif; ?>
    <div class="field">
        <label for="q">Reference</label>
        <input id="q" name="q" type="search" maxlength="40" value="<?= e($q ?? '') ?>" placeholder="POR-, TN- or TVMS reference">
    </div>
    <button type="submit" class="btn">Search</button>
    <?php if ($filtered): ?>
        <a class="btn btn-link" href="<?= e(url('/admin/certificates')) ?>">Clear</a>
    <?php endif; ?>
</form>

<section class="card" aria-labelledby="certificates-title">
    <div class="section-head">
        <div>
            <h2 id="certificates-title"><?= e($filters[$status] ?? 'Certificates') ?></h2>
            <p class="muted"><?= $total === 1 ? '1 certificate' : e(number_format($total)) . ' certificates' ?><?= $q !== null ? ' matching “' . e($q) . '”' : '' ?>, newest first.</p>
        </div>
    </div>
    <?php if ($rows === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration($filtered ? 'empty-search' : 'empty-documents') ?></div>
            <p><?= $filtered ? 'No certificates match these filters.' : 'No certificates have been issued yet.' ?></p>
            <?php if ($filtered): ?>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/admin/certificates')) ?>">Show every certificate</a></div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Certificate</th>
                    <th scope="col">Status</th>
                    <th scope="col">Issued</th>
                    <th scope="col">Valid until</th>
                    <th scope="col">Tenancy</th>
                    <th scope="col">Holder</th>
                    <th scope="col"><span class="sr-only">Action</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $live = (string) $row['live_status']; ?>
                    <tr>
                        <td class="ref"><?= e($row['reference']) ?></td>
                        <td><?= status_badge('certificate', $live) ?></td>
                        <td class="nowrap"><?= e(format_date($row['issued_at'])) ?></td>
                        <td class="nowrap"><?= e(format_date($row['expires_at'])) ?></td>
                        <td class="ref"><?= e($row['tenancy_reference']) ?></td>
                        <td class="ref"><?= e($row['tvms_reference']) ?></td>
                        <td class="text-right">
                            <a class="btn btn-small" href="<?= e(url('/admin/verification-requests/' . $row['verification_request_id'])) ?>">
                                <?= $live === 'valid' ? 'Open / revoke' : 'Open' ?>
                            </a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    $perPage = $per_page;
    $path = '/admin/certificates';
    $query = array_filter(['status' => $status === 'all' ? null : $status, 'q' => $q], static fn (?string $value): bool => $value !== null);
    require __DIR__ . '/../../partials/pagination.php';
    ?>
</section>
