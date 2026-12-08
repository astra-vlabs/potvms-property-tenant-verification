<?php
/**
 * Landlord portfolio (§5.3): every property the institution manages as a card with its
 * endorsement status, units and how many of its lettable spaces have a tenant living there now
 * (LandlordPortfolioService: spaces = active units, or the property itself when single occupancy;
 * occupied = a tenancy active or disputed that has started).
 *
 * @var list<array<string, mixed>> $rows  PropertyRepository list columns + spaces, occupied, units_total
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var array<string, int> $endorsement_counts
 * @var array{status: string|null, q: string|null} $filters
 * @var string $retrieved_at
 */

use App\Core\Chart;
use App\Services\Dashboards\LandlordPropertyName;

$status = $filters['status'] ?? null;
$term = $filters['q'] ?? null;
$all = array_sum($endorsement_counts);
$chips = ['' => 'All', 'endorsed' => 'Endorsed', 'pending' => 'Awaiting endorsement', 'rejected' => 'Not endorsed'];
$plural = static fn (int $n, string $one, string $many): string => $n . ' ' . ($n === 1 ? $one : $many);
?>
<div class="page-header">
    <div>
        <h1>Properties</h1>
        <p class="muted mb-0">
            <?= e($plural($all, 'property', 'properties')) ?> managed by your institution · retrieved <?= e(format_date($retrieved_at, true)) ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e(url('/landlord/properties/new')) ?>"><?= icon('plus') ?>Register a property</a>
    </div>
</div>

<?php if ($all > 0): ?>
    <div class="toolbar">
        <nav class="chip-group" aria-label="Endorsement status">
            <?php foreach ($chips as $key => $text): ?>
                <?php
                $count = $key === '' ? $all : ($endorsement_counts[$key] ?? 0);
                $active = ($status ?? '') === $key;
                $query = array_filter(['status' => $key !== '' ? $key : null, 'q' => $term], static fn ($v) => $v !== null);
                ?>
                <a class="chip<?= $active ? ' is-active' : '' ?>" href="<?= e(url('/landlord/properties', $query)) ?>"<?= $active ? ' aria-current="true"' : '' ?>>
                    <?= e($text) ?> <span class="count"><?= e($count) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <form method="get" action="<?= e(url('/landlord/properties')) ?>" class="toolbar-search" role="search">
            <?php if ($status !== null): ?><input type="hidden" name="status" value="<?= e($status) ?>"><?php endif; ?>
            <label class="sr-only" for="q">Stand number or locality</label>
            <input id="q" name="q" type="search" maxlength="60" placeholder="Stand number or locality" value="<?= e($term ?? '') ?>">
            <button type="submit" class="btn"><?= icon('search') ?>Search</button>
            <?php if ($term !== null): ?>
                <a class="btn btn-link" href="<?= e(url('/landlord/properties', array_filter(['status' => $status], static fn ($v) => $v !== null))) ?>">Clear</a>
            <?php endif; ?>
        </form>
    </div>
<?php endif; ?>

<?php if ($rows === []): ?>
    <div class="card">
        <?php if ($all === 0): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('portfolio-occupancy') ?></div>
                <p>You have not registered any properties yet. Register a stand, add its units, then record who lives there.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/properties/new')) ?>">Register your first property</a></div>
            </div>
        <?php else: ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-search') ?></div>
                <p>No properties match these filters.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/landlord/properties')) ?>">Show all properties</a></div>
            </div>
        <?php endif; ?>
    </div>
<?php else: ?>
    <ul class="ws-ll-props" aria-label="Properties">
        <?php foreach ($rows as $row): ?>
            <?php
            $isMulti = $row['occupancy_type'] === 'multi';
            $href = url('/landlord/properties/' . $row['id']);
            $spaces = (int) $row['spaces'];
            $occupied = (int) $row['occupied'];
            ?>
            <li class="card ws-ll-prop">
                <div class="ws-ll-prop-head">
                    <?= status_badge('endorsement', (string) $row['endorsement_status'], match ((string) $row['endorsement_status']) {
                        'pending' => 'Awaiting endorsement',
                        'rejected' => 'Not endorsed',
                        default => null,
                    }) ?>
                    <?php if ($isMulti): ?><span class="ws-ll-prop-units"><?= e($plural((int) $row['units_total'], 'unit', 'units')) ?></span><?php endif; ?>
                </div>
                <a class="ws-ll-prop-ref" href="<?= e($href) ?>"><?= e(LandlordPropertyName::display($row['stand_number'])) ?></a>
                <p class="ws-ll-prop-where"><?= icon('map-pin', 'icon-sm') ?><?= e($row['city']) ?><?= $row['locality'] !== null ? ' · ' . e($row['locality']) : '' ?></p>
                <p class="ws-ll-prop-kind">
                    <?= e(label($row['property_type'])) ?> ·
                    <?= $isMulti ? 'Let per unit' . ($row['units_total'] > $row['active_units'] ? ' (' . e($row['active_units']) . ' active)' : '') : 'Single occupancy' ?>
                </p>
                <?php if ($spaces > 0): ?>
                    <?php // "A tenant lives there" is status good on every landlord page (the dashboard's occupancy chart too). ?>
                    <?= Chart::meter('Occupancy', $occupied, $spaces, ($occupied > 0 ? ['status' => 'good', 'statusLabel' => $occupied === $spaces ? 'Full' : 'Occupied'] : []) + [
                        'unit' => $spaces === 1 ? 'space' : 'spaces',
                        'hint' => $occupied . ' of ' . $plural($spaces, 'space', 'spaces') . ($occupied < $spaces ? ' · ' . ($spaces - $occupied) . ' vacant' : ' · full'),
                        'class' => 'ws-ll-prop-meter',
                    ]) ?>
                <?php else: ?>
                    <p class="ws-ll-prop-none">No active units to let yet.</p>
                <?php endif; ?>
                <div class="ws-ll-prop-foot">
                    <a class="section-link" href="<?= e($href) ?>">Open property <?= icon('arrow-right') ?></a>
                    <?php if ($isMulti): ?>
                        <a class="btn btn-small" href="<?= e(url('/landlord/properties/' . $row['id'] . '/units')) ?>">Units</a>
                    <?php endif; ?>
                </div>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>

<?php
$perPage = $per_page;
$path = '/landlord/properties';
$query = array_filter(['q' => $term, 'status' => $status], static fn ($v) => $v !== null);
require __DIR__ . '/../../partials/pagination.php';
?>
