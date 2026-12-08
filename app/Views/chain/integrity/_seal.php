<?php
/**
 * The integrity seal (chain.css §5c): a shield in the illustration grammar (a 2px ink outline, flat fills) holding one
 * status disc, so the verdict reads at a glance: a green check (matches the chain), a gold clock (awaiting its
 * anchor), a red cross (tampered) or a neutral dash (not anchored). Colour never works alone: the glyph differs and
 * the panel beside it says the state in words. Decorative (aria-hidden) unless a label is given.
 *
 * @var array{state: string, size?: string, label?: string|null} $seal
 */

$sealState = in_array($seal['state'], ['match', 'pending', 'mismatch', 'failed', 'empty'], true) ? $seal['state'] : 'failed';
$sealSize = $seal['size'] ?? 'md';
$sealLabel = $seal['label'] ?? null;
?>
<svg class="iv-seal iv-seal-<?= e($sealSize) ?> is-<?= e($sealState) ?>" viewBox="0 0 64 64" focusable="false"<?= $sealLabel === null ? ' aria-hidden="true"' : ' role="img" aria-label="' . e($sealLabel) . '"' ?>>
    <path class="iv-seal-shade" d="M32 5 L54 13 V30 C54 44.5 44.8 54.6 32 59 Z"/>
    <path class="iv-seal-shield" d="M32 5 L54 13 V30 C54 44.5 44.8 54.6 32 59 C19.2 54.6 10 44.5 10 30 V13 Z" vector-effect="non-scaling-stroke"/>
    <circle class="iv-seal-disc" cx="32" cy="31" r="13"/>
    <?php if ($sealState === 'match'): ?>
        <path class="iv-seal-glyph" d="M25.5 31.5 L30 36 L38.5 27"/>
    <?php elseif ($sealState === 'mismatch'): ?>
        <path class="iv-seal-glyph" d="M27 26 L37 36 M37 26 L27 36"/>
    <?php elseif ($sealState === 'pending'): ?>
        <circle class="iv-seal-glyph" cx="32" cy="31" r="7"/>
        <path class="iv-seal-glyph" d="M32 27 V31 L35 33"/>
    <?php else: ?>
        <path class="iv-seal-glyph" d="M26 31 H38"/>
    <?php endif; ?>
</svg>
