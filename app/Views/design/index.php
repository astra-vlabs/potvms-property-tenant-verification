<?php
/**
 * Design gallery shell (/_design, development only). Pulls in the component sheet, then the
 * workspace-pattern, illustration and chart sheets when they exist (each owns its own
 * <section class="ds-section" id="…">).
 *
 * @var list<string> $icons symbol names from public/assets/icons.svg
 * @var string|null $only   render just this section id (e.g. ?only=workspace); null = everything
 * @var array{size: int, path: string}|null $stageQr  the certificate stage sample's QR geometry (DesignController)
 */
$only ??= null;
$sheets = [
    'workspace' => ['file' => __DIR__ . '/workspace.php', 'label' => 'Workspace patterns'],
    'stage' => ['file' => __DIR__ . '/stage.php', 'label' => 'Certificate stage'],
    'illustrations' => ['file' => __DIR__ . '/illustrations.php', 'label' => 'Illustrations'],
    'charts' => ['file' => __DIR__ . '/charts.php', 'label' => 'Charts'],
    'chain' => ['file' => __DIR__ . '/chain.php', 'label' => 'Chain layer'],
    'integrity' => ['file' => __DIR__ . '/integrity.php', 'label' => 'Integrity panels'],
    'provenance' => ['file' => __DIR__ . '/provenance.php', 'label' => 'Provenance'],
    'zrp-monitor' => ['file' => __DIR__ . '/zrp-monitor.php', 'label' => 'Grant monitor'],
];
$sections = [
    'colour' => 'Colour',
    'type' => 'Typography',
    'brand' => 'Brand',
    'buttons' => 'Buttons & chips',
    'badges' => 'Badges',
    'alerts' => 'Alerts',
    'forms' => 'Forms',
    'stats' => 'Stat tiles',
    'cards' => 'Cards',
    'tables' => 'Tables',
    'lists' => 'Lists & timeline',
    'results' => 'Result panels',
    'empty' => 'Empty states',
    'icons' => 'Icons',
];
foreach ($sheets as $id => $sheet) {
    if (is_file($sheet['file'])) {
        $sections[$id] = $sheet['label'];
    }
}
?>
<div class="ds">
    <nav class="ds-nav" aria-label="Design system sections">
        <p class="ds-label">On this page</p>
        <ol>
            <?php foreach ($sections as $id => $text): ?>
                <li><a href="#<?= e($id) ?>"><?= e($text) ?></a></li>
            <?php endforeach; ?>
        </ol>
    </nav>

    <div class="ds-main">
        <header class="ds-hero">
            <p class="eyebrow">Design system · development only</p>
            <h1 class="text-headline">The POTVMS visual foundation.</h1>
            <p class="lead">Black and white first, the Zimbabwe flag as a restrained accent, Manrope throughout, pill-shaped
                controls and no gradients anywhere. Every state of every component, on one page.</p>
        </header>

        <?php if ($only === null || !isset($sheets[$only])): ?>
            <?php require __DIR__ . '/components.php'; ?>
        <?php endif; ?>

        <?php foreach ($sheets as $sheetId => $sheet): ?>
            <?php if (is_file($sheet['file']) && ($only === null || $only === $sheetId || !isset($sheets[$only]))): ?>
                <?php require $sheet['file']; ?>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
</div>
