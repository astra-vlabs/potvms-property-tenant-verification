<?php
/**
 * Tenant documents (§5.11): upload an identity document or certificate-request evidence, and
 * every document the tenant can open (their own uploads and their tenancies' lease agreements).
 *
 * @var list<array<string, mixed>> $documents
 * @var list<array{owner_type: string, owner_id: string, reference: string, detail: string|null}> $targets
 * @var array<string, list<string>> $types_by_owner
 * @var int $max_bytes
 * @var string $as_at
 */
$groups = [];
foreach ($targets as $target) {
    $groups[$target['owner_type']][] = $target;
}
$typeNames = [
    'national_id' => 'National ID copy',
    'passport' => 'Passport copy',
    'utility_bill' => 'Utility bill',
    'lease_agreement' => 'Lease agreement',
    'council_endorsement' => 'Council endorsement',
    'other' => 'Other supporting document',
];
$typeOptions = array_intersect_key($typeNames, array_flip(['national_id', 'passport', 'utility_bill', 'other']));
$typeHint = 'Your identity profile takes a national ID, passport, utility bill or other document; a certificate request takes other evidence.';
$groupLabel = static fn (string $ownerType): string => ['tenant_profile' => 'Your identity profile', 'verification_request' => 'Open certificate requests'][$ownerType] ?? label($ownerType);
$optionText = static fn (array $target): string => $target['reference'] . ($target['detail'] !== null ? ' (' . label($target['detail']) . ')' : '');
$action = '/tenant/documents';
$downloadBase = '/tenant/documents/';
$identity = count(array_filter($documents, static fn (array $d): bool => in_array($d['document_type'], ['national_id', 'passport'], true)));
?>
<div class="page-header">
    <div>
        <h1>Documents</h1>
        <p class="muted mb-0">Upload copies of your identity documents for review, or supporting evidence for a certificate request. Files are stored privately and only you, POTVMS administrators and — for a lease agreement — your landlord can open them.</p>
    </div>
</div>

<div class="dash">
    <section class="card span-12 ws-doc-upload" aria-labelledby="tn-doc-upload">
        <div class="section-head">
            <div>
                <h2 id="tn-doc-upload">Upload a document</h2>
                <p class="muted">An administrator checks an identity document against your details. Uploaded files cannot be deleted.</p>
            </div>
        </div>
        <?php require dirname(__DIR__, 2) . '/partials/form_errors.php'; ?>
        <?php if ($targets === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>You have no identity profile or open certificate request to attach documents to.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/tenant/profile')) ?>">View your profile</a></div>
            </div>
        <?php else: ?>
            <?php require dirname(__DIR__, 2) . '/landlord/documents/_upload.php'; ?>
        <?php endif; ?>
    </section>

    <section class="card span-12" aria-labelledby="tn-docs">
        <div class="section-head ws-doc-head">
            <div>
                <h2 id="tn-docs">Your documents</h2>
                <p class="kv-inline">
                    <span><strong><?= e($identity) ?></strong> identity <?= $identity === 1 ? 'document' : 'documents' ?></span>
                    <span><strong><?= e(count($documents) - $identity) ?></strong> other</span>
                </p>
            </div>
            <span class="ws-tn-count"><?= e(count($documents)) ?><span class="sr-only"> <?= count($documents) === 1 ? 'document' : 'documents' ?></span></span>
        </div>
        <?php if ($documents === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-documents') ?></div>
                <p>No documents yet. Upload a copy of your national ID or passport so an administrator can check your identity.</p>
            </div>
        <?php else: ?>
            <?php require dirname(__DIR__, 2) . '/landlord/documents/_list.php'; ?>
        <?php endif; ?>
        <p class="muted small mt-1 mb-0">Documents cannot be deleted: they form part of your record's history. The fingerprint is the start of the file's SHA-256 checksum. As at <?= e(format_date($as_at, true)) ?>.</p>
    </section>
</div>
