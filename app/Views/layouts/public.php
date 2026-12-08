<?php
/**
 * Marketing layout for public story pages (landing, about): the same top bar and brand stripe
 * as the workspace, but a full-bleed main column (pages compose .section / .container blocks
 * themselves) and the full public footer.
 *
 *   return $this->view->render('public/home', $data, 'Home', 200, 'layouts/public');
 *
 * @var string $title
 * @var string $content
 * @var \App\Core\AuthUser|null $user
 * @var string|null $flashSuccess
 * @var string|null $flashError
 * @var string $currentPath
 * @var array{enabled: bool, banner: array<string, mixed>|null} $chain chain layer: Wallet entry and dev-chain banner
 */
$hasNav = false;
$chain ??= ['enabled' => false, 'banner' => null];
$footerFull = true;
require __DIR__ . '/../partials/flash.php';
if ($flashHtml !== '') {
    $flashHtml = '<div class="container public-flash">' . $flashHtml . '</div>';
}
?><!DOCTYPE html>
<html lang="en">
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
</head>
<body class="is-public<?= $user === null ? ' is-guest' : ' is-user' ?>">
<a class="skip-link" href="#main">Skip to content</a>
<?php require __DIR__ . '/../partials/topbar.php'; ?>
<?php require __DIR__ . '/../partials/chain-banner.php'; ?>

<main class="public-main" id="main" tabindex="-1">
    <?= str_contains($content, '<!--flash-->') ? str_replace('<!--flash-->', $flashHtml, $content) : $flashHtml . $content ?>
</main>

<?php require __DIR__ . '/../partials/footer.php'; ?>
</body>
</html>
