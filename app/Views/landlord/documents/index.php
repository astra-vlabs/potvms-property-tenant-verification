<?php
/**
 * Landlord documents (§5.11): upload a council endorsement or lease agreement, and every document
 * on the institution's properties and tenancies.
 *
 * @var list<array<string, mixed>> $documents
 * @var list<array{owner_type: string, owner_id: string, reference: string, detail: string|null}> $targets
 * @var array<string, list<string>> $types_by_owner
 * @var int $max_bytes
 * @var string $as_at
 */

use App\Services\Dashboards\LandlordPropertyName;

$groups = [];
foreach ($targets as $target) {
    $groups[$target['owner_type']][] = $target;
}
$typeNames = ['lease_agreement' => 'Lease agreement', 'council_endorsement' => 'Council endorsement', 'other' => 'Other supporting document'];
$typeOptions = $typeNames;
$typeHint = 'A property takes a council endorsement or another document; a tenancy takes a lease agreement or another document.';
$groupLabel = static fn (string $ownerType): string => ['property' => 'Properties', 'tenancy' => 'Tenancies'][$ownerType] ?? label($ownerType);
// A stand reads as a name in the list ("Stand 1187, Highfield — Harare"); a tenancy by its reference.
$optionText = static fn (array $target): string => $target['owner_type'] === 'property'
    ? LandlordPropertyName::display($target['stand_number'] ?? $target['reference']) . ' — ' . $target['detail']
    : $target['reference'] . ' — ' . LandlordPropertyName::withUnit($target['stand_number'] ?? '', $target['unit_label'] ?? null)
        . (($target['status'] ?? null) !== null ? ' · ' . strtolower(label((string) $target['status'])) : '');
$action = '/landlord/documents';
$downloadBase = '/landlord/documents/';
$counts = array_count_values(array_map(static fn (array $d): string => (string) $d['owner_type'], $documents));
?>
<div class="page-header">
    <div>
        <h1>Documents</h1>
        <p class="muted mb-0">Attach council endorsements to your properties and lease agreements to your tenancies. Files are stored privately; the tenant of a tenancy can open its lease agreement, and POTVMS administrators can open any document for review.</p>
    </div>
</div>

<div class="dash">
    <section class="card span-12 ws-doc-upload" aria-labelledby="ll-doc-upload">
        <div class="section-head">
            <div>
                <h2 id="ll-doc-upload">Upload a document</h2>
                <p class="muted">It is attached to the property or tenancy you choose and cannot be deleted afterwards.</p>
            </div>
        </div>
        <?php require dirname(__DIR__, 2) . '/partials/form_errors.php'; ?>
        <?php if ($targets === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>Your institution has no properties or tenancies to attach documents to yet.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/properties/new')) ?>">Register a property</a></div>
            </div>
        <?php else: ?>
            <?php require __DIR__ . '/_upload.php'; ?>
        <?php endif; ?>
    </section>

    <section class="card span-12" aria-labelledby="ll-docs">
        <div class="section-head ws-doc-head">
            <div>
                <h2 id="ll-docs">Your institution's documents</h2>
                <p class="kv-inline">
                    <span><strong><?= e($counts['property'] ?? 0) ?></strong> on properties</span>
                    <span><strong><?= e($counts['tenancy'] ?? 0) ?></strong> on tenancies</span>
                </p>
            </div>
            <span class="ws-ll-count"><?= e(count($documents)) ?><span class="sr-only"> <?= count($documents) === 1 ? 'document' : 'documents' ?></span></span>
        </div>
        <?php if ($documents === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>No documents yet. A council endorsement or a signed lease uploaded above appears here.</p>
            </div>
        <?php else: ?>
            <?php require __DIR__ . '/_list.php'; ?>
        <?php endif; ?>
        <p class="muted small mt-1 mb-0">Documents cannot be deleted: they form part of the property and tenancy history. The fingerprint is the start of the file's SHA-256 checksum. As at <?= e(format_date($as_at, true)) ?>.</p>
    </section>
</div>
