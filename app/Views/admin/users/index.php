<?php
/**
 * Account list (§5.2): the role in view as chips, its accounts by status as stat tiles, then a search
 * over names and sign-ins with a status filter, and the accounts, newest first.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $perPage
 * @var array<string, mixed> $filters
 * @var array{noun: string, total: int, active: int, pending: int, suspended: int, deactivated: int, flagged: int} $summary
 */

use App\Core\Chart;

$query = array_filter(['role' => $filters['role'], 'status' => $filters['status'], 'q' => $filters['q']], static fn ($v): bool => $v !== null);
$roles = ['tenant' => 'Tenants', 'landlord' => 'Landlords', 'institution' => 'Institution staff', 'platform_admin' => 'Administrators'];
$statuses = ['active' => 'Active', 'pending' => 'Awaiting email confirmation', 'suspended' => 'Suspended', 'deactivated' => 'Deactivated'];
$searching = $filters['status'] !== null || $filters['q'] !== null;
$heading = $filters['role'] !== null ? $roles[$filters['role']] : 'Every account';
$noun = $summary['noun'];
?>
<div class="page-header">
    <div>
        <h1>Accounts</h1>
        <p class="muted mb-0">Every account on the platform. Each change is recorded in the audit log with who made it and why.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/users/review')) ?>">Access review</a>
        <a class="btn btn-primary" href="<?= e(url('/admin/users/new')) ?>"><?= icon('plus') ?>New account</a>
    </div>
</div>

<nav class="chip-group" aria-label="Show accounts of one role">
    <a class="chip" href="<?= e(url('/admin/users', array_filter(['status' => $filters['status'], 'q' => $filters['q']], static fn ($v): bool => $v !== null))) ?>"<?= $filters['role'] === null ? ' aria-current="true"' : '' ?>>Every role</a>
    <?php foreach ($roles as $value => $text): ?>
        <a class="chip" href="<?= e(url('/admin/users', ['role' => $value] + array_filter(['status' => $filters['status'], 'q' => $filters['q']], static fn ($v): bool => $v !== null))) ?>"<?= $filters['role'] === $value ? ' aria-current="true"' : '' ?>><?= e($text) ?></a>
    <?php endforeach; ?>
</nav>

<div class="kpi-row" aria-label="<?= e(ucfirst($noun)) ?> by status">
    <?= Chart::statTile('Active ' . $noun, $summary['active'], [
        'hint' => 'of ' . Chart::number($summary['total']) . ' ' . ($summary['total'] === 1 ? 'account' : 'accounts'),
        'zero' => false,
    ]) ?>
    <?= Chart::statTile('Awaiting email confirmation', $summary['pending'], [
        'hint' => $summary['pending'] > 0 ? 'registration link not followed yet' : 'none waiting',
    ]) ?>
    <?= Chart::statTile('Suspended', $summary['suspended'], [
        'hint' => $summary['suspended'] > 0 ? 'cannot sign in until reactivated' : 'none suspended',
    ]) ?>
    <?= Chart::statTile('Deactivated', $summary['deactivated'], [
        'hint' => $summary['deactivated'] > 0 ? 'closed, kept for the record' : 'none closed',
    ]) ?>
    <?= Chart::statTile('Flagged for access review', $summary['flagged'], [
        'hint' => $summary['flagged'] > 0 ? 'not signed in for the set period' : 'nothing to review',
        'href' => url('/admin/users/review'),
        'attention' => true,
    ]) ?>
</div>

<form method="get" action="<?= e(url('/admin/users')) ?>" class="filters" role="search">
    <?php if ($filters['role'] !== null): ?>
        <input type="hidden" name="role" value="<?= e($filters['role']) ?>">
    <?php endif; ?>
    <div class="field">
        <label for="q">Name or sign-in</label>
        <input id="q" name="q" type="search" maxlength="100" value="<?= e($filters['q']) ?>">
    </div>
    <div class="field">
        <label for="status">Status</label>
        <select id="status" name="status">
            <option value="">Any status</option>
            <?php foreach ($statuses as $value => $text): ?>
                <option value="<?= e($value) ?>"<?= $filters['status'] === $value ? ' selected' : '' ?>><?= e($text) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="btn">Search</button>
    <?php if ($searching): ?>
        <a class="btn btn-link" href="<?= e(url('/admin/users', array_filter(['role' => $filters['role']], static fn ($v): bool => $v !== null))) ?>">Clear</a>
    <?php endif; ?>
</form>

<section class="card" aria-labelledby="accounts-title">
    <div class="section-head">
        <div>
            <h2 id="accounts-title"><?= e($heading) ?></h2>
            <p class="muted">
                <?= $total === 1 ? '1 account' : e(number_format($total)) . ' accounts' ?><?= $filters['status'] !== null ? ' ' . e(strtolower($statuses[$filters['status']])) : '' ?><?= $filters['q'] !== null ? ' matching “' . e($filters['q']) . '”' : '' ?>, newest first.
            </p>
        </div>
    </div>
    <?php if ($rows === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-search') ?></div>
            <p>No accounts match these filters.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/admin/users')) ?>">Show every account</a></div>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Sign-in</th>
                    <th scope="col">Role</th>
                    <th scope="col">Institution</th>
                    <th scope="col">Status</th>
                    <th scope="col">Last sign-in</th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($rows as $row): ?>
                    <?php $flagged = $row['review_flagged_at'] !== null && $row['status'] === 'active'; ?>
                    <tr>
                        <td><a href="<?= e(url('/admin/users/' . $row['id'])) ?>"><?= e($row['display_name']) ?></a></td>
                        <td class="ws-admin-break"><?= e($row['identifier']) ?></td>
                        <td><?= e(label(str_replace('.', ' ', (string) $row['role'] . ($row['institution_role'] !== null ? ' ' . $row['institution_role'] : '')))) ?></td>
                        <td><?= $row['institution_name'] !== null ? e($row['institution_name']) : '<span class="muted">—</span>' ?></td>
                        <td>
                            <?php // Almost every account is active: that reads as quiet text, and only the exceptions get a pill. ?>
                            <?php if ($row['status'] === 'active'): ?>
                                <span class="muted">Active</span>
                            <?php else: ?>
                                <?= status_badge('user', (string) $row['status']) ?>
                            <?php endif; ?>
                            <?php if ($flagged): ?>
                                <span class="badge badge-warning">Access review</span>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap"><?= $row['last_login_at'] !== null ? e(format_date((string) $row['last_login_at'], true)) : '<span class="muted">Never</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
    <?php
    $path = '/admin/users';
    require __DIR__ . '/../../partials/pagination.php';
    ?>
</section>
