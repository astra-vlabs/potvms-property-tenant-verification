<?php
/**
 * Illustration "controls-settings" (320x240): settings: a control panel of sliders and a switch that is on, beside a gear.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('controls-settings', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><rect class="il-shade" x="68" y="60" width="160" height="136" rx="8"/>
<g><rect class="il-paper" x="60" y="52" width="160" height="136" rx="8"/><path class="il-text-ink" d="M76 72h48"/><path class="il-text" d="M76 98H204"/><path class="il-text-ink" d="M76 98H120"/><path class="il-text" d="M76 122H204"/><path class="il-text-ink" d="M76 122H164"/><path class="il-text" d="M76 146H204"/><path class="il-text-ink" d="M76 146H96"/><circle class="il-paper" cx="120" cy="98" r="7"/><circle class="il-paper" cx="96" cy="146" r="7"/><path class="il-text" d="M124 170h56"/></g>
<g class="il-pop il-d1"><circle class="il-stroke il-gold" cx="164" cy="122" r="7"/></g>
<g class="il-pop il-d2"><rect class="il-green" x="76" y="162" width="32" height="16" rx="8"/><circle class="il-fill-paper" cx="100" cy="170" r="5"/></g>
<g class="il-shift"><path class="il-ink" d="M235.65 140.53L236.25 134.3L243.75 134.3L244.35 140.53L249.27 142.57L254.11 138.58L259.42 143.89L255.43 148.73L257.47 153.65L263.7 154.25L263.7 161.75L257.47 162.35L255.43 167.27L259.42 172.11L254.11 177.42L249.27 173.43L244.35 175.47L243.75 181.7L236.25 181.7L235.65 175.47L230.73 173.43L225.89 177.42L220.58 172.11L224.57 167.27L222.53 162.35L216.3 161.75L216.3 154.25L222.53 153.65L224.57 148.73L220.58 143.89L225.89 138.58L230.73 142.57Z"/><circle class="il-white" cx="240" cy="158" r="8"/></g>
</svg>
