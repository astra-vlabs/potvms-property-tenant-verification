<?php
/**
 * Every supporting document on the platform, newest first (§5.11): filtered by the record it is
 * attached to. File names, types, sizes and fingerprints only; every download is audited.
 *
 * @var list<array<string, mixed>> $documents
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var string|null $owner_type
 * @var list<string> $ownerTypes
 * @var string $as_at
 */
$ownerLabels = ['property' => 'Property', 'tenancy' => 'Tenancy', 'tenant_profile' => 'Identity profile', 'verification_request' => 'Certificate request'];
$typeLabels = [
    'lease_agreement' => 'Lease agreement',
    'national_id' => 'National ID',
    'passport' => 'Passport',
    'council_endorsement' => 'Council endorsement',
    'utility_bill' => 'Utility bill',
    'other' => 'Other document',
];
$chipLabels = ['tenant_profile' => 'Identity profiles', 'verification_request' => 'Certificate requests', 'tenancy' => 'Tenancies', 'property' => 'Properties'];
// Chips only for the kinds of record documents can be attached to.
$chipLabels = array_intersect_key($chipLabels, array_flip($ownerTypes));
?>
<div class="page-header">
    <div>
        <h1>Documents</h1>
        <p class="muted mb-0">Supporting evidence tenants and landlords upload for identity and certificate review. Every download is recorded in the audit log.</p>
    </div>
</div>

<nav class="chip-group" aria-label="Filter documents by the record they are attached to">
    <a class="chip" href="<?= e(url('/admin/documents')) ?>"<?= $owner_type === null ? ' aria-current="true"' : '' ?>>Every document</a>
    <?php foreach (array_keys($chipLabels) as $type): ?>
        <a class="chip" href="<?= e(url('/admin/documents', ['owner_type' => $type])) ?>"<?= $owner_type === $type ? ' aria-current="true"' : '' ?>><?= e($chipLabels[$type]) ?></a>
    <?php endforeach; ?>
</nav>

<section class="card" aria-labelledby="documents-title">
    <div class="section-head">
        <div>
            <h2 id="documents-title"><?= e($owner_type !== null ? ($chipLabels[$owner_type] ?? label($owner_type)) : 'Every document') ?></h2>
            <p class="muted"><?= $total === 1 ? '1 document' : e(number_format($total)) . ' documents' ?>, newest first · as at <?= e(format_date($as_at, true)) ?>.</p>
        </div>
    </div>
    <?php if ($documents === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-documents') ?></div>
            <p><?= $owner_type !== null ? 'No documents are attached to this kind of record.' : 'No documents have been uploaded yet.' ?></p>
            <?php if ($owner_type !== null): ?>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/admin/documents')) ?>">Show every document</a></div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Document</th>
                    <th scope="col">Attached to</th>
                    <th scope="col">Uploaded</th>
                    <th scope="col">Size and fingerprint</th>
                    <th scope="col"><span class="sr-only">Action</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($documents as $document): ?>
                    <?php $owner = (string) $document['owner_type']; ?>
                    <tr>
                        <td>
                            <span class="ws-admin-break"><?= e($document['original_name']) ?></span>
                            <span class="ws-admin-cell-sub"><?= e($typeLabels[$document['document_type']] ?? label((string) $document['document_type'])) ?></span>
                        </td>
                        <td>
                            <span class="ref"><?= e($document['owner_label']) ?></span>
                            <span class="ws-admin-cell-sub"><?= e($ownerLabels[$owner] ?? label($owner)) ?></span>
                        </td>
                        <td>
                            <span class="nowrap"><?= e(format_date((string) $document['created_at'], true)) ?></span>
                            <span class="ws-admin-cell-sub"><?= e($document['uploaded_by_label']) ?></span>
                        </td>
                        <td>
                            <span class="nowrap"><?= e($document['size_label']) ?></span>
                            <span class="ws-admin-cell-sub"><span class="mono" title="The first 12 characters of the file's SHA-256 fingerprint"><?= e($document['fingerprint']) ?></span></span>
                        </td>
                        <td class="text-right"><a class="btn btn-small" href="<?= e(url('/admin/documents/' . $document['id'])) ?>"><?= icon('download') ?>Download</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    $path = '/admin/documents';
    $perPage = $per_page;
    $query = $owner_type !== null ? ['owner_type' => $owner_type] : [];
    require dirname(__DIR__, 2) . '/partials/pagination.php';
    ?>
</section>
