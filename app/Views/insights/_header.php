<?php
/**
 * The page header of an insights page: the title, what the figures are and when they were computed, the CSV
 * export (for the same location as the page), and the location filter. Included, not rendered alone.
 *
 * @var string $pageTitle
 * @var string $pageLead
 * @var string $exportPath
 * @var array{date: string, computed_at: string}|null $snapshot
 * @var array{label: string, level: string, filtered: bool, query: array<string, string>} $scope
 * @var array<string, mixed> $filter
 * @var string $basePath  the page's own path (the filter and every drill-down link point at it)
 */

?>
<div class="page-header ws-an-header">
    <div>
        <h1><?= e($pageTitle) ?></h1>
        <p class="muted mb-0"><?= e($pageLead) ?>
            <?php if ($snapshot !== null): ?>
                Snapshot of <?= e(format_date($snapshot['date'])) ?>, computed <?= e(format_date($snapshot['computed_at'], true)) ?>.
            <?php endif; ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url($exportPath, $scope['query'])) ?>"><?= icon('download') ?>Export CSV<?= $scope['filtered'] ? ' · ' . e($scope['label']) : '' ?></a>
    </div>
</div>

<?php require __DIR__ . '/_location_filter.php'; ?>
