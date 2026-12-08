<?php
/**
 * The brand side panel of the public form pages (sign-in, two-step sign-in, registration,
 * recovery, certificate check): an eyebrow-free headline, a short lead, one illustration and
 * either a numbered list of what happens next or the trust facts. Required by those views:
 *
 *   <?php $panel = ['label' => 'About registering', 'title' => 'What happens next', 'art' => 'identity-check',
 *       'steps' => [['Confirm your email', 'Open the link …']], 'note' => ['lock', 'Stored encrypted.']];
 *   require __DIR__ . '/../auth/_panel.php'; ?>
 *
 * Nothing here is personal data; every string is escaped.
 *
 * @var array{label: string, title: string, art: string, artTitle?: string|null, lead?: string|null,
 *             eyebrow?: string|null, headline?: bool, steps?: list<array{0: string, 1: string}>,
 *             facts?: list<array{0: string, 1: string, 2: string}>, note?: array{0: string, 1: string}|null,
 *             sticky?: bool} $panel
 */
$panelSteps = $panel['steps'] ?? [];
$panelFacts = $panel['facts'] ?? [];
$panelNote = $panel['note'] ?? null;
?>
<aside class="auth-split-panel surface-canvas pub-panel<?= !empty($panel['sticky']) ? ' pub-panel-sticky' : '' ?>" aria-label="<?= e($panel['label']) ?>">
    <div class="pub-panel-head">
        <?php if (!empty($panel['eyebrow'])): ?>
            <p class="eyebrow"><?= e($panel['eyebrow']) ?></p>
        <?php endif; ?>
        <h2 class="<?= !empty($panel['headline']) ? 'text-headline' : 'pub-panel-title' ?>"><?= e($panel['title']) ?></h2>
        <?php if (!empty($panel['lead'])): ?>
            <p class="lead"><?= e($panel['lead']) ?></p>
        <?php endif; ?>
    </div>
    <div class="art-frame pub-panel-art"><?= illustration($panel['art'], ['title' => $panel['artTitle'] ?? null]) ?></div>
    <?php if ($panelSteps !== []): ?>
        <ol class="pub-steps">
            <?php foreach ($panelSteps as [$stepTitle, $stepText]): ?>
                <li><strong><?= e($stepTitle) ?></strong><span><?= e($stepText) ?></span></li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
    <?php if ($panelFacts !== []): ?>
        <ul class="trust-list">
            <?php foreach ($panelFacts as [$factIcon, $factTitle, $factText]): ?>
                <li><?= icon($factIcon) ?><strong><?= e($factTitle) ?></strong><?= e($factText) ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <?php if ($panelNote !== null): ?>
        <p class="pub-note"><?= icon($panelNote[0]) ?><span><?= e($panelNote[1]) ?></span></p>
    <?php endif; ?>
</aside>
