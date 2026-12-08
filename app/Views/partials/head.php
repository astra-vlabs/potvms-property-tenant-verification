<?php
/**
 * Document head shared by the layouts: meta, title, the font preload, stylesheets in cascade
 * order (tokens → app → illustrations → charts → public pages → workspace pages) and deferred scripts. Files that do not exist
 * yet are skipped; each URL carries its modification time so a changed file is refetched.
 *
 * @var string $title
 */
$assetFile = static function (string $path): ?string {
    $file = dirname(__DIR__, 3) . '/public/assets/' . $path;

    return is_file($file) ? asset($path) . '?v=' . filemtime($file) : null;
};
?>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e($title !== '' ? $title . ' · POTVMS' : 'POTVMS') ?></title>
    <meta name="description" content="POTVMS: Property Owners and Tenants Verification Management System.">
    <link rel="preload" href="<?= e(asset('fonts/manrope-latin-variable.woff2')) ?>" as="font" type="font/woff2" crossorigin>
<?php foreach (['css/tokens.css', 'css/app.css', 'css/illustrations.css', 'css/charts.css', 'css/public.css', 'css/workspace.css', 'css/chain.css'] as $sheet): ?>
<?php if (($href = $assetFile($sheet)) !== null): ?>
    <link rel="stylesheet" href="<?= e($href) ?>">
<?php endif; ?>
<?php endforeach; ?>
<?php foreach (['js/app.js', 'js/charts.js', 'js/chain/wallet.js'] as $script): ?>
<?php if (($src = $assetFile($script)) !== null): ?>
    <script src="<?= e($src) ?>" defer></script>
<?php endif; ?>
<?php endforeach; ?>
