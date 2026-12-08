<?php
/**
 * The officer's own investigative access requests.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var string|null $status
 * @var list<string> $statuses
 * @var array<string, int> $counts the officer's own requests per display status (the filter chips)
 */

use App\Services\Dashboards\ZrpDashboardService;

$scopeText = static fn (array $scope): string => $scope === [] ? '—' : implode(', ', array_map('label', $scope));
// When access runs, or ran, until: only a decided request has access dates. A pending request shows the expiry it
// asks for (muted, it is not granted yet); a denied one never had access. A revoked or closed case ended when it
// was revoked or closed, not at the expiry it was granted.
// Each cell is [words, date or null, muted].
$accessCell = static function (array $item): array {
    $ended = static function (?string ...$times): array {
        $known = array_filter($times, static fn (?string $t): bool => $t !== null && $t !== '');

        return $known === [] ? ['—', null, true] : ['Ended', format_date(min($known), true), false];
    };

    return match ($item['status']) {
        'pending' => ['Requested until', format_date($item['requested_expires_at'], true), true],
        'approved' => ['Until', format_date($item['expires_at'], true), false],
        'revoked' => $ended($item['revoked_at'], $item['expires_at']),
        'closed' => $ended($item['closed_at'], $item['expires_at']),
        'expired' => $ended($item['expires_at']),
        default => ['—', null, true],
    };
};
$statusNames = ZrpDashboardService::STATUS_LABELS;
?>
<div class="page-header">
    <div>
        <h1>My access requests</h1>
        <p class="muted">
            Every request you have submitted, whatever its outcome<?= $status !== null ? '. Showing ' . e(mb_strtolower($statusNames[$status] ?? label($status))) . ' only' : '' ?>.
        </p>
    </div>
    <div class="actions">
        <a class="btn btn-primary" href="<?= e(url('/zrp/requests/new')) ?>"><?= icon('plus') ?>New access request</a>
    </div>
</div>

<?php // One click per status: chips (links) that keep the ?status= filter, each with the officer's own count. ?>
<div class="toolbar">
    <nav class="chip-group" aria-label="Filter my requests by status">
        <a class="chip" href="<?= e(url('/zrp/requests')) ?>"<?= $status === null ? ' aria-current="true"' : '' ?>>All <span class="count"><?= e(array_sum($counts)) ?></span></a>
        <?php foreach ($statuses as $option): ?>
            <a class="chip" href="<?= e(url('/zrp/requests', ['status' => $option])) ?>"<?= $status === $option ? ' aria-current="true"' : '' ?>><?= e($statusNames[$option] ?? label($option)) ?> <span class="count"><?= e($counts[$option] ?? 0) ?></span></a>
        <?php endforeach; ?>
    </nav>
</div>

<section class="card" aria-labelledby="zrp-requests-title">
    <div class="section-head">
        <div>
            <h2 id="zrp-requests-title"><?= e($total) ?> <?= $total === 1 ? 'request' : 'requests' ?></h2>
            <p class="muted">Newest first. Only requests you submitted.</p>
        </div>
    </div>
    <?php if ($rows === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration($status !== null ? 'empty-search' : 'empty-inbox') ?></div>
            <p>No requests<?= $status !== null ? ' with this status. Try all statuses.' : ' yet. A supervisor of your institution decides each one.' ?></p>
            <div class="actions">
                <?php if ($status !== null): ?>
                    <a class="btn btn-small" href="<?= e(url('/zrp/requests')) ?>">Show all statuses</a>
                <?php else: ?>
                    <a class="btn btn-small" href="<?= e(url('/zrp/requests/new')) ?>">New access request</a>
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Reference</th>
                    <th scope="col">Docket</th>
                    <th scope="col">Status</th>
                    <th scope="col">Scope</th>
                    <th scope="col">Subjects</th>
                    <th scope="col">Submitted</th>
                    <th scope="col">Access</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $item): ?>
                    <tr>
                        <td><a class="ref" href="<?= e(url('/zrp/requests/' . $item['id'])) ?>"><?= e($item['reference']) ?></a></td>
                        <td class="mono"><?= e($item['docket']) ?></td>
                        <td><?php $badgeStatus = $item['status']; require __DIR__ . '/../partials/status_badge.php'; ?></td>
                        <td><?= e($scopeText($item['approved_scope'] !== [] ? $item['approved_scope'] : $item['requested_scope'])) ?></td>
                        <td><?= e($item['subject_count']) ?></td>
                        <td class="nowrap"><?= e(format_date($item['created_at'], true)) ?></td>
                        <?php [$accessWords, $accessDate, $accessMuted] = $accessCell($item); ?>
                        <td<?= $accessMuted ? ' class="muted"' : '' ?>><?= e($accessWords) ?><?php if ($accessDate !== null): ?> <span class="nowrap"><?= e($accessDate) ?></span><?php endif; ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    $perPage = $per_page;
    $path = '/zrp/requests';
    $query = $status !== null ? ['status' => $status] : [];
    require __DIR__ . '/../../partials/pagination.php';
    ?>
</section>
