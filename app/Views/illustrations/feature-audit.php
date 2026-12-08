<?php
/**
 * Illustration "feature-audit" (320x240): audit: every access is written to an append-only log.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('feature-audit', ['title' => …]).
 *
 * @var string|null $title    accessible name; null or '' = decorative
 * @var string      $class    extra classes for the <svg>
 * @var bool        $animate  false = no reveal or float motion
 */
$title = isset($title) && $title !== '' ? (string) $title : null;
$classes = trim('il il-spot ' . ($class ?? '') . (($animate ?? true) ? '' : ' il-static'));
?>
<svg class="<?= e($classes) ?>" viewBox="0 0 320 240" xmlns="http://www.w3.org/2000/svg" <?= $title !== null ? 'role="img" aria-label="' . e($title) . '"' : 'aria-hidden="true" focusable="false"' ?>>
<?php if ($title !== null): ?><title><?= e($title) ?></title><?php endif; ?>
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-shade" x="60" y="60" width="168" height="136" rx="8"/>
<g><rect class="il-paper" x="52" y="52" width="168" height="136" rx="8"/><path class="il-text-ink" d="M72 76h48"/><circle class="il-ink" cx="76" cy="100" r="3"/><path class="il-text" d="M92 100h56"/><path class="il-text" d="M176 100h24"/><circle class="il-stroke il-gold" cx="76" cy="124" r="5"/><path class="il-text" d="M92 124h64"/><path class="il-text" d="M176 124h24"/><circle class="il-ink" cx="76" cy="148" r="3"/><path class="il-text" d="M92 148h56"/><path class="il-text" d="M176 148h24"/><circle class="il-ink" cx="76" cy="172" r="3"/><path class="il-text" d="M92 172h72"/><path class="il-text" d="M176 172h24"/><path class="il-stroke" d="M76 108V116M76 132V140M76 156V164"/></g>
<g class="il-shift"><path class="il-ink" d="M238.14 145.21L257.94 165.01A5 5 0 0 0 265.01 157.94L245.21 138.14Z"/><circle class="il-stroke il-white" cx="224" cy="124" r="24"/></g>
</svg>
