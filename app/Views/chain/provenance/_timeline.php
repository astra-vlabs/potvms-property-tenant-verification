<?php
/**
 * The Certificate Provenance Timeline (prompt "Visual and interactive features" 1; chain.css §5a; ProvenanceService):
 * a record's chain of custody as a vertical SVG timeline. Included (require) by the tenant's certificate page, the
 * administrator's certificate request page, the landlord's tenancy page and the council's property page. Nothing
 * renders while $provenance is null (the chain layer is off).
 *
 * Progressive enhancement (public/assets/js/chain/provenance.js): with JavaScript, a timeline with a step on its way
 * asks GET {status_url} every few seconds and swaps its live part when the chain moves, so a pending node settles
 * in place. Without it the page is complete as served. Steps draw in once on screen, and pending nodes pulse, only
 * under prefers-reduced-motion: no-preference.
 *
 * @var array<string, mixed>|null $provenance ProvenanceService::certificate() / tenancy() / property()
 * @var array{title?: string, lead?: string, id?: string, class?: string}|null $provenanceOptions
 */

if (($provenance ?? null) === null) {
    return;
}
$pvType = (string) $provenance['type'];
$pvOptions = ($provenanceOptions ?? []) + [
    'title' => [
        'certificate' => 'Provenance on the blockchain',
        'tenancy' => 'This tenancy on the blockchain',
        'property' => 'This property on the blockchain',
    ][$pvType],
    'lead' => [
        'certificate' => 'Every step behind this certificate, in the order the chain recorded it: who signed, in which block, and the exact hash that was committed.',
        'tenancy' => 'Every step of this tenancy and its property, in the order the chain recorded it: who signed, in which block, and the exact hash that was committed.',
        'property' => 'Every step of this property, in the order the chain recorded it: who signed, in which block, and the exact hash that was committed.',
    ][$pvType] . ' The chain holds keys and hashes only, never a name, an ID number or an address.',
    'id' => 'provenance',
    'class' => '',
];
$pvSummary = $provenance['summary'];
[$pvSeal, $pvSealTone] = $pvType === 'property'
    ? ($pvSummary['endorsed'] ? ['Council endorsed on chain', 'success'] : ($pvSummary['steps'] > 0 ? ['Awaiting endorsement', 'warning'] : ['Not on chain yet', 'muted']))
    : ([
        'two_party' => ['Two-party attested', 'success'],
        'imported' => ['Imported record (pre-chain)', 'info'],
        'proposed' => ['Awaiting the tenant', 'warning'],
        'none' => ['Not attested on chain', 'muted'],
    ][$pvSummary['attestation']] ?? ['Not attested on chain', 'muted']);
$pvScript = dirname(__DIR__, 4) . '/public/assets/js/chain/provenance.js';
$pvTitleId = $pvOptions['id'] . '-title';
?>
<section class="pv<?= $pvOptions['class'] !== '' ? ' ' . e($pvOptions['class']) : '' ?>" id="<?= e($pvOptions['id']) ?>" aria-labelledby="<?= e($pvTitleId) ?>"
         data-pv data-pv-status="<?= e(url($provenance['status_url'])) ?>">
    <header class="pv-head">
        <span class="pv-seal" aria-hidden="true"><?= icon('nodes') ?></span>
        <div class="pv-head-copy">
            <p class="pv-kicker">Chain of custody</p>
            <h2 class="pv-title" id="<?= e($pvTitleId) ?>"><?= e($pvOptions['title']) ?></h2>
            <p class="pv-lead"><?= e($pvOptions['lead']) ?></p>
        </div>
        <div class="pv-badges">
            <span class="badge badge-<?= e($pvSealTone) ?>"><?= e($pvSeal) ?></span>
            <?php if ($pvSummary['reenactment']): ?>
                <span class="badge badge-plain">Demo re-enactment</span>
            <?php endif; ?>
        </div>
    </header>

    <?php require __DIR__ . '/_timeline-live.php'; ?>

    <div class="pv-foot">
        <?php if ($pvType !== 'property' && $pvSummary['attestation'] === 'two_party'): ?>
            <p><strong>Two-party attested</strong> means the landlord's wallet proposed this tenancy and the tenant's own wallet confirmed it: neither could create the residence record alone. Both wallets were enrolled by POTVMS, so it protects against a lone landlord or tenant, not against the platform operator.</p>
        <?php elseif ($pvType !== 'property' && $pvSummary['attestation'] === 'imported'): ?>
            <p><strong>Imported record (pre-chain)</strong> means this tenancy existed before the blockchain layer. POTVMS brought it on chain as history; the parties did not sign it.</p>
        <?php endif; ?>
        <?php if ($pvSummary['reenactment']): ?>
            <p><strong>Demo re-enactment:</strong> these signatures were made with the development chain's published demonstration keys, re-enacting records the register already held. They show the mechanism, not a real person's signature.</p>
        <?php endif; ?>
    </div>
    <p class="sr-only" aria-live="polite" data-pv-announce></p>
</section>
<?php if (is_file($pvScript)): ?>
    <script src="<?= e(asset('js/chain/provenance.js') . '?v=' . filemtime($pvScript)) ?>" defer></script>
<?php endif; ?>
