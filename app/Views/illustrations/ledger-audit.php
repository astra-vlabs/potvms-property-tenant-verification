<?php
/**
 * Illustration "ledger-audit" (320x240): an append-only ledger: an open book of entries, locked with a gold padlock.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('ledger-audit', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-shade" d="M168 76C192 68 228 66 264 72V184C228 178 192 180 168 188Z"/><path class="il-paper" d="M160 68C136 60 100 58 64 64V176C100 170 136 172 160 180Z"/><path class="il-paper" d="M160 68C184 60 220 58 256 64V176C220 170 184 172 160 180Z"/><path class="il-stroke" d="M160 68V180"/>
<g class="il-fade"><circle class="il-ink" cx="80" cy="88" r="3"/><path class="il-text" d="M90 88h48"/><circle class="il-ink" cx="80" cy="106" r="3"/><path class="il-text" d="M90 106h40"/><circle class="il-ink" cx="80" cy="124" r="3"/><path class="il-text" d="M90 124h52"/><circle class="il-ink" cx="80" cy="142" r="3"/><path class="il-text" d="M90 142h36"/><path class="il-stroke" d="M80 94V100M80 112V118M80 130V136"/><path class="il-text-ink" d="M176 84h40"/><path class="il-text" d="M176 102h60"/><path class="il-text" d="M176 118h48"/><path class="il-text" d="M176 134h56"/></g>
<g class="il-pop il-d2"><path class="il-stroke" d="M226 166V158a10 10 0 0 1 20 0V166"/><rect class="il-stroke il-gold" x="218" y="164" width="36" height="30" rx="4"/><path class="il-stroke il-stroke-ink" d="M236 174V184"/></g>
</svg>
