<?php
/**
 * Illustration "feature-encryption" (320x240): encryption: readable data goes in, sealed ciphertext comes out.
 *
 * Grammar: docs/design-system.md §4. Colours come only from the .il-* classes in
 * public/assets/css/illustrations.css. Render with illustration('feature-encryption', ['title' => …]).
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
<rect class="il-canvas" x="40" y="72" width="240" height="136" rx="8"/><path class="il-grid" d="M64 72V208M88 72V208M112 72V208M136 72V208M160 72V208M184 72V208M208 72V208M232 72V208M256 72V208M40 96H280M40 120H280M40 144H280M40 168H280"/><path class="il-text" d="M52 124h44"/><path class="il-text" d="M52 140h32"/><path class="il-text" d="M52 156h40"/><path class="il-stroke" d="M106 134l6 6-6 6M206 134l6 6-6 6"/><path class="il-paper" d="M135.52 116V94.86A24.48 24.48 0 0 1 184.48 94.86V116H176.48V94.86A16.48 16.48 0 0 0 143.52 94.86V116Z"/><rect class="il-ink" x="124" y="112" width="72" height="64" rx="8"/><circle class="il-gold" cx="160" cy="138.88" r="6.48"/><rect class="il-gold" x="156.76" y="138.88" width="6.48" height="19.2" rx="3.24"/><path class="il-ink" d="M224 120h8v8h-8zM240 120h8v8h-8zM264 120h8v8h-8zM232 136h8v8h-8zM248 136h8v8h-8zM264 136h8v8h-8zM224 152h8v8h-8zM256 152h8v8h-8z"/>
</svg>
