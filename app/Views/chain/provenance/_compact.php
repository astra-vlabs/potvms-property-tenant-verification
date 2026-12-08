<?php
/**
 * The provenance timeline, compact (chain.css §5a): the steps behind a certificate as one row of nodes on the
 * tenant's dashboard hero (an ink panel), with one sentence and the way to the full timeline. Nothing renders while
 * $provenance is null (the chain layer is off). The row is decorative for assistive technology: the sentence and the
 * list's words say the same.
 *
 * @var array<string, mixed>|null $provenance ProvenanceService::certificate()
 * @var string $provenanceHref where the full timeline is (the certificate page's #provenance)
 */

if (($provenance ?? null) === null) {
    return;
}
$pvNodes = $provenance['nodes'];
$pvSummary = $provenance['summary'];
$pvGlyphs = [
    'check' => '<path class="pv-glyph" d="M11.4 16.3l3.1 3.1 6.1-6.6"/>',
    'both' => '<circle class="pv-glyph" cx="13.4" cy="16" r="3.4"/><circle class="pv-glyph" cx="18.6" cy="16" r="3.4"/>',
    'import' => '<path class="pv-glyph" d="M16 10.6v6.8M13 14.4l3 3 3-3M11.2 21.2h9.6"/>',
    'clock' => '<circle class="pv-glyph" cx="16" cy="16" r="5.4"/><path class="pv-glyph" d="M16 13.1v3.1l2.1 1.4"/>',
    'cross' => '<path class="pv-glyph" d="M12.6 12.6l6.8 6.8M19.4 12.6l-6.8 6.8"/>',
    'shield' => '<path class="pv-glyph" d="M16 10.1l5 1.9v3.7c0 3-2 5.2-5 6.2-3-1-5-3.2-5-6.2V12z"/><path class="pv-glyph" d="M13.8 16.2l1.6 1.6 2.9-3.1"/>',
    'alert' => '<path class="pv-glyph" d="M16 11.4v5.6M16 20.4v.2"/>',
    'dash' => '<path class="pv-glyph" d="M12.4 16h7.2"/>',
];
$pvGlyphOf = static fn (array $node): string => match ($node['state']) {
    'confirmed' => $node['both_parties'] ? 'both' : 'check',
    'imported' => 'import',
    'pending', 'derived' => 'clock',
    'failed' => 'cross',
    'verified' => 'shield',
    'mismatch' => 'alert',
    default => 'dash',
};
$pvParts = [];
$pvParts[] = $pvSummary['steps'] === 1 ? '1 step on chain' : $pvSummary['steps'] . ' steps on chain';
$pvParts[] = [
    'two_party' => 'two-party attested',
    'imported' => 'imported record (pre-chain)',
    'proposed' => 'awaiting the tenant',
    'none' => 'not attested yet',
][$pvSummary['attestation']] ?? 'not attested yet';
if (($pvSummary['integrity'] ?? null) === 'verified') {
    $pvParts[] = 'integrity verified';
} elseif (($pvSummary['integrity'] ?? null) === 'mismatch') {
    $pvParts[] = 'integrity mismatch';
}
if ($pvSummary['pending'] > 0) {
    $pvParts[] = $pvSummary['pending'] . ' on the way';
}
?>
<div class="pv-mini<?= count($pvNodes) > 6 ? ' is-dense' : '' ?>" aria-labelledby="pv-mini-title">
    <p class="pv-mini-head">
        <span class="pv-mini-title" id="pv-mini-title"><?= icon('nodes', 'icon-sm') ?>On the blockchain</span>
        <span class="pv-mini-text"><?= e(ucfirst(implode(' · ', $pvParts))) ?><?= $pvSummary['latest_block'] !== null ? e(', block ' . number_format((int) $pvSummary['latest_block'])) : '' ?>.</span>
    </p>
    <?php if ($pvNodes !== []): ?>
        <ol class="pv-mini-rail" aria-label="Its steps, oldest first">
            <?php foreach ($pvNodes as $pvNode): ?>
                <li class="is-<?= e($pvNode['state']) ?><?= $pvNode['both_parties'] ? ' is-both' : '' ?>">
                    <svg class="pv-dot" viewBox="0 0 32 32" width="24" height="24" aria-hidden="true" focusable="false"><circle class="pv-halo" cx="16" cy="16" r="14.5"/><circle class="pv-disc" cx="16" cy="16" r="11"/><?= $pvGlyphs[$pvGlyphOf($pvNode)] ?></svg>
                    <span class="pv-mini-word"><?= e($pvNode['short']) ?></span>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
    <a class="pv-mini-link" href="<?= e($provenanceHref) ?>">See its provenance <?= icon('arrow-right', 'icon-sm') ?></a>
</div>
