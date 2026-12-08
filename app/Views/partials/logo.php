<?php
/**
 * POTVMS brand mark: a house outline enclosing a check, standing on the four-colour flag
 * stripe (green, gold, red, black) as its foundation. Optional "POTVMS" wordmark beside it.
 *
 *   <?php $logoVariant = 'on-dark'; require __DIR__ . '/../partials/logo.php'; ?>
 *
 * @var string|null $logoVariant  'ink' (default, on white) or 'on-dark' (on black: white lines,
 *                                white fourth segment so the stripe still reads as four blocks)
 * @var bool|null   $logoWordmark show the wordmark and descriptor (default true)
 * @var string|null $logoTag      descriptor under the wordmark
 */
$logoVariant = ($logoVariant ?? 'ink') === 'on-dark' ? 'on-dark' : 'ink';
$logoWordmark = $logoWordmark ?? true;
$logoTag = $logoTag ?? 'Property & tenant verification';
?>
<span class="logo logo-<?= e($logoVariant) ?>">
    <svg class="logo-mark" viewBox="0 0 40 40" aria-hidden="true" focusable="false">
        <path class="logo-line" d="M6.5 17.5 20 6l13.5 11.5"/>
        <path class="logo-line" d="M10 14.5V29.5M30 14.5V29.5"/>
        <path class="logo-line" d="m14.5 21.5 4 4 7-7.5"/>
        <rect class="logo-seg-1" x="6" y="32" width="7" height="4.5"/>
        <rect class="logo-seg-2" x="13" y="32" width="7" height="4.5"/>
        <rect class="logo-seg-3" x="20" y="32" width="7" height="4.5"/>
        <rect class="logo-seg-4" x="27" y="32" width="7" height="4.5"/>
    </svg>
    <?php if ($logoWordmark): ?>
        <span class="logo-type">
            <span class="logo-name">POTVMS</span>
            <?php if ($logoTag !== ''): ?><span class="logo-tag"><?= e($logoTag) ?></span><?php endif; ?>
        </span>
    <?php endif; ?>
</span>
