<?php
/**
 * Document rows shared by the landlord and tenant document pages (included, not rendered alone):
 * a type icon, the file name, what it is attached to, its size, date and fingerprint, and one
 * download button. Who uploaded it is shown only when it was someone else.
 *
 * @var list<array<string, mixed>> $documents  DocumentService::workspace() rows
 * @var string $downloadBase  e.g. '/landlord/documents/'
 * @var array<string, string> $typeNames  document_type → name
 */

use App\Services\Dashboards\LandlordPropertyName;

$typeIcon = static fn (string $type): string => match ($type) {
    'lease_agreement', 'utility_bill' => 'file-text',
    'council_endorsement' => 'certificate',
    'national_id', 'passport' => 'id-card',
    default => 'file',
};
$attachedTo = static function (array $document): string {
    $label = (string) $document['owner_label'];

    return match ((string) $document['owner_type']) {
        'property' => 'Property · ' . LandlordPropertyName::display($label),
        'tenancy' => 'Tenancy ' . $label . (!empty($document['tenancy_stand_number'])
            ? ' · ' . LandlordPropertyName::display((string) $document['tenancy_stand_number']) : ''),
        'tenant_profile' => 'Identity profile ' . $label,
        'verification_request' => 'Certificate request ' . $label,
        default => label((string) $document['owner_type']) . ' ' . $label,
    };
};
?>
<ul class="ws-doc-list" aria-label="Documents, newest first">
    <?php foreach ($documents as $document): ?>
        <?php $type = (string) $document['document_type']; ?>
        <li class="ws-doc-row">
            <span class="ws-doc-icon"><?= icon($typeIcon($type)) ?></span>
            <div class="ws-doc-main">
                <p class="ws-doc-name"><?= e($document['original_name']) ?></p>
                <p class="ws-doc-meta">
                    <span class="ws-doc-type"><?= e($typeNames[$type] ?? label($type)) ?></span>
                    <span><?= e($attachedTo($document)) ?></span>
                    <?php if ($document['uploaded_by_label'] !== 'You'): ?>
                        <span>From <?= e($document['uploaded_by_label']) ?></span>
                    <?php endif; ?>
                </p>
            </div>
            <p class="ws-doc-facts">
                <time datetime="<?= e(date('c', strtotime((string) $document['created_at']))) ?>"><?= e(format_date((string) $document['created_at'], true)) ?></time>
                <span><?= e($document['size_label']) ?> · <span class="ref" title="Start of the file's SHA-256 checksum"><?= e($document['fingerprint']) ?></span></span>
            </p>
            <a class="btn btn-icon ws-doc-download" href="<?= e(url($downloadBase . $document['id'])) ?>"
               aria-label="<?= e('Download ' . $document['original_name']) ?>" title="Download"><?= icon('download') ?></a>
        </li>
    <?php endforeach; ?>
</ul>
