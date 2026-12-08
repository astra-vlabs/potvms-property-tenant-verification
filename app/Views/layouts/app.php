<?php
/**
 * Workspace layout (the default for View::render).
 *
 * Signed in: sticky white top bar with the brand stripe, the role's sidebar (icon + label pills,
 * the active item a black pill), the content column and a black footer. Guests: the same top
 * bar with public links, a centred content column on the canvas plane and the public footer.
 *
 * Flash messages go where the page writes <!--flash-->, otherwise above the page content.
 *
 * @var string $title
 * @var string $content  already-rendered HTML of the page body
 * @var \App\Core\AuthUser|null $user
 * @var list<array{label: string, path: string, icon?: string, disabled?: bool, group?: string}> $nav
 * @var string|null $flashSuccess
 * @var string|null $flashError
 * @var string $currentPath
 * @var array{enabled: bool, banner: array<string, mixed>|null} $chain chain layer: Wallet entry and dev-chain banner
 */
$hasNav = $user !== null && $nav !== [];
$chain ??= ['enabled' => false, 'banner' => null];
require __DIR__ . '/../partials/flash.php';
// The active menu item is the one whose path matches the current path most specifically, so
// /zrp/requests/new highlights "New access request" and not also "My requests".
$activePath = null;
foreach ($nav as $item) {
    $matches = $currentPath === $item['path']
        || ($user !== null && $item['path'] !== $user->homePath() && str_starts_with($currentPath, $item['path'] . '/'));
    if ($matches && ($activePath === null || strlen($item['path']) > strlen($activePath))) {
        $activePath = $item['path'];
    }
}
$workspace = match (true) {
    $user === null => '',
    $user->isPlatformAdmin() => 'Platform administration',
    $user->isTenant() => 'Tenant',
    default => (string) ($user->institutionName ?? label($user->role)),
};
// Breadcrumb eyebrow above the page: workspace, then the menu section, then this page's title
// when it is deeper than the section. Every part already appears on the page (sidebar, <title>).
$crumbs = [];
if ($hasNav) {
    $section = null;
    foreach ($nav as $item) {
        if ($item['path'] === $activePath) {
            $section = $item;
        }
    }
    $atHome = $currentPath === $user->homePath();
    $crumbs[] = [$workspace, $atHome ? null : $user->homePath()];
    if ($section !== null && $section['path'] !== $user->homePath()) {
        $crumbs[] = [$section['label'], $currentPath === $section['path'] ? null : $section['path']];
    }
    if (!$atHome && $title !== '' && ($section === null || $currentPath !== $section['path'])) {
        $crumbs[] = [$title, null];
    }
}
?><!DOCTYPE html>
<html lang="en">
<head>
<?php require __DIR__ . '/../partials/head.php'; ?>
</head>
<body class="<?= $hasNav ? 'has-nav' : ($user !== null ? 'is-user' : 'is-guest') ?>">
<a class="skip-link" href="#main">Skip to content</a>
<?php require __DIR__ . '/../partials/topbar.php'; ?>
<?php require __DIR__ . '/../partials/chain-banner.php'; ?>

<div class="shell">
    <?php if ($hasNav): ?>
        <nav class="sidebar" id="sidebar" aria-label="Workspace">
            <div class="sidebar-inner">
                <p class="sidebar-label">Workspace<strong><?= e($workspace) ?></strong></p>
                <?php
                // Consecutive items with the same 'group' (config/navigation.php) share one list under a small
                // label, e.g. the admin's "Blockchain" pages; items without one stay in the unlabelled list.
                $navGroups = [];
                foreach ($nav as $item) {
                    $group = isset($item['group']) ? (string) $item['group'] : null;
                    $lastGroup = array_key_last($navGroups);
                    if ($lastGroup === null || $navGroups[$lastGroup]['group'] !== $group) {
                        $navGroups[] = ['group' => $group, 'items' => []];
                        $lastGroup = array_key_last($navGroups);
                    }
                    $navGroups[$lastGroup]['items'][] = $item;
                }
                ?>
                <?php foreach ($navGroups as $groupIndex => $navGroup): ?>
                    <?php if ($navGroup['group'] !== null): ?>
                        <p class="sidebar-group" id="nav-group-<?= e($groupIndex) ?>"><?= e($navGroup['group']) ?></p>
                    <?php endif; ?>
                    <ul<?= $navGroup['group'] !== null ? ' aria-labelledby="nav-group-' . e($groupIndex) . '"' : '' ?>>
                        <?php foreach ($navGroup['items'] as $item): ?>
                            <?php
                            // The one aria-current="page" is the breadcrumb's last item; the sidebar says
                            // "page" only when this IS the section's own page, and "true" (current section)
                            // on a page deeper inside it (a person, a record).
                            $active = $item['path'] === $activePath;
                            $currentAttr = !$active ? '' : ($currentPath === $item['path'] ? ' aria-current="page"' : ' aria-current="true"');
                            ?>
                            <li>
                                <?php if (!empty($item['disabled'])): ?>
                                    <span class="nav-link is-disabled" aria-disabled="true" title="Not yet available"><?= icon($item['icon'] ?? 'chevron-right') ?><span><?= e($item['label']) ?></span></span>
                                <?php else: ?>
                                    <a class="nav-link<?= $active ? ' is-active' : '' ?>" href="<?= e(url($item['path'])) ?>"<?= $currentAttr ?>><?= icon($item['icon'] ?? 'chevron-right') ?><span><?= e($item['label']) ?></span></a>
                                <?php endif; ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endforeach; ?>
                <div class="sidebar-note">
                    <?= icon('shield-check') ?>
                    <p><strong>Every access is logged</strong>Your activity is kept in an append-only audit trail.</p>
                </div>
            </div>
        </nav>
    <?php endif; ?>

    <main class="content" id="main" tabindex="-1">
        <div class="content-inner">
            <?php if ($crumbs !== []): ?>
                <nav class="crumbs" aria-label="Breadcrumb">
                    <ol>
                        <?php foreach ($crumbs as [$crumbText, $crumbHref]): ?>
                            <?php if ($crumbHref !== null): ?>
                                <li><a href="<?= e(url($crumbHref)) ?>"><?= e($crumbText) ?></a></li>
                            <?php else: ?>
                                <li aria-current="page"><?= e($crumbText) ?></li>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </ol>
                </nav>
            <?php endif; ?>
            <?= str_contains($content, '<!--flash-->') ? str_replace('<!--flash-->', $flashHtml, $content) : $flashHtml . $content ?>
        </div>
    </main>
</div>

<?php require __DIR__ . '/../partials/footer.php'; ?>
</body>
</html>
