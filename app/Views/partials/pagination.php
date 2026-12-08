<?php
/**
 * Previous/next pagination with the position on the left.
 *
 * @var int $page       current page (1-based)
 * @var int $perPage
 * @var int $total
 * @var string $path    base path
 * @var array<string, scalar> $query  other query parameters to keep
 */
$query ??= [];
$pages = max(1, (int) ceil($total / max(1, $perPage)));
if ($pages <= 1) {
    return;
}
?>
<nav class="pagination" aria-label="Pagination">
    <span class="pagination-status">Page <?= e($page) ?> of <?= e($pages) ?> (<?= e($total) ?> records)</span>
    <span class="pagination-controls">
        <?php if ($page > 1): ?>
            <a class="btn btn-small" href="<?= e(url($path, $query + ['page' => $page - 1])) ?>" rel="prev"><?= icon('chevron-left') ?>Previous</a>
        <?php else: ?>
            <span class="btn btn-small is-disabled" aria-disabled="true"><?= icon('chevron-left') ?>Previous</span>
        <?php endif; ?>
        <?php if ($page < $pages): ?>
            <a class="btn btn-small" href="<?= e(url($path, $query + ['page' => $page + 1])) ?>" rel="next">Next<?= icon('chevron-right') ?></a>
        <?php else: ?>
            <span class="btn btn-small is-disabled" aria-disabled="true">Next<?= icon('chevron-right') ?></span>
        <?php endif; ?>
    </span>
</nav>
