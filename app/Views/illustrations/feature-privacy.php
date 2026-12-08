<?php
/**
 * Illustration "feature-privacy" (320x240): privacy: personal data is redacted by default and protected.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('feature-privacy', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-shade" x="108" y="60" width="96" height="128" rx="8"/>
<g><rect class="il-paper" x="100" y="52" width="96" height="128" rx="8"/><path class="il-text-ink" d="M116 76h40"/><path class="il-text" d="M116 92h64"/><rect class="il-ink" x="116" y="102" width="44" height="8" rx="2"/><path class="il-text" d="M116 124h56"/><rect class="il-ink" x="116" y="134" width="60" height="8" rx="2"/><path class="il-text" d="M116 156h32"/></g>
<g class="il-pop il-d2"><path class="il-green" d="M200 132L224 141.6V159.6C224 176.4 212 186 200 192C188 186 176 176.4 176 159.6V141.6Z"/><path class="il-stroke il-stroke-paper" d="M191.53 160L197.58 166.05L208.87 153.55"/></g>
</svg>
