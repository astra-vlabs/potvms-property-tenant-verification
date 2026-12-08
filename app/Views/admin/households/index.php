<?php
/**
 * Households: the administrator's verification queue and registry (new-upgrade/IMPLEMENTATION-PLAN.md
 * §1 A6, §4). Search by identity number (masked everywhere, searched by its lookup hash) or by
 * household reference; households waiting for verification, oldest first; members added to
 * verified households since their verification (A10); recently changed households.
 *
 * @var list<array<string, mixed>> $pending
 * @var array<string, int> $counts
 * @var list<array<string, mixed>> $recent
 * @var list<array<string, mixed>> $additions
 * @var int $attempts  refused duplicate registrations, last 30 days
 * @var int $page
 * @var int $perPage
 * @var array<string, string> $idTypes
 */

use App\Core\Chart;
use App\Services\HouseholdPresenter;

$waiting = $counts['pending_verification'];
?>
<div class="page-header">
    <div>
        <h1>Households</h1>
        <p class="muted mb-0">Verify households, look up a person's household history and mandate a delisting when a membership is irregular.</p>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<div class="kpi-row">
    <?= Chart::statTile('Waiting for verification', $waiting, ['hint' => $waiting > 0 ? 'oldest first below' : 'nobody is waiting', 'attention' => true]) ?>
    <?= Chart::statTile('Active households', $counts['active'], ['hint' => 'verified, tenancy current', 'zero' => false]) ?>
    <?= Chart::statTile('Suspended', $counts['suspended'], ['hint' => 'the head\'s tenancy ended']) ?>
    <?= Chart::statTile('Refused duplicates', $attempts, ['hint' => 'last 30 days']) ?>
</div>

<section class="card ws-hh-search" aria-labelledby="hh-search">
    <div class="section-head">
        <div><h2 id="hh-search">Find a person or a household</h2><p class="muted">A search by identity number is recorded in the audit log as a digest, never as the number.</p></div>
    </div>
    <div class="grid grid-2">
        <form method="get" action="<?= e(url('/admin/households/search')) ?>" class="ws-hh-search-form" role="search" novalidate>
            <input type="hidden" name="by" value="identity">
            <p class="ws-hh-search-title"><?= icon('id-card') ?>By identity number</p>
            <div class="ws-hh-search-row">
                <label class="sr-only" for="hh-id-type">Identity document</label>
                <select id="hh-id-type" name="id_type">
                    <?php foreach ($idTypes as $value => $text): ?>
                        <option value="<?= e($value) ?>"><?= e($text) ?></option>
                    <?php endforeach; ?>
                </select>
                <label class="sr-only" for="hh-query">Identity number</label>
                <input id="hh-query" name="query" type="search" required maxlength="40" autocomplete="off" spellcheck="false" placeholder="63-123456 A 42">
                <button class="btn btn-primary" type="submit"><?= icon('search') ?>Search</button>
            </div>
        </form>
        <form method="get" action="<?= e(url('/admin/households/search')) ?>" class="ws-hh-search-form" role="search" novalidate>
            <input type="hidden" name="by" value="reference">
            <p class="ws-hh-search-title"><?= icon('home') ?>By household reference</p>
            <div class="ws-hh-search-row">
                <label class="sr-only" for="hh-ref-query">Household reference</label>
                <input id="hh-ref-query" name="query" type="search" required maxlength="40" autocomplete="off" spellcheck="false" placeholder="HH-XXXX-XXXX">
                <button class="btn" type="submit"><?= icon('search') ?>Open</button>
            </div>
        </form>
    </div>
</section>

<div class="dash">
    <section class="card span-8" aria-labelledby="hh-queue">
        <div class="section-head">
            <div><h2 id="hh-queue">Waiting for verification</h2><p class="muted">Check the head's identity, the tenancy and the member list, then verify.</p></div>
        </div>
        <?php if ($pending === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-inbox') ?></div>
                <p>No household is waiting for verification.</p>
            </div>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">Household</th><th scope="col">Head of household</th><th scope="col">Members</th><th scope="col">Registered</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($pending as $row): ?>
                        <tr>
                            <td><a class="ref" href="<?= e(url('/admin/households/' . $row['id'])) ?>"><?= e($row['reference']) ?></a><span class="ws-admin-cell-sub"><?= e($row['city']) ?> · <?= e($row['tenancy_reference']) ?></span></td>
                            <td><?= e($row['head_name']) ?><span class="ws-admin-cell-sub ref"><?= e($row['head_tvms_reference']) ?></span></td>
                            <td><?= e($row['active_members']) ?></td>
                            <td class="nowrap"><?= e(format_date($row['created_at'])) ?></td>
                            <td class="text-right"><a class="btn btn-small btn-primary" href="<?= e(url('/admin/households/' . $row['id'])) ?>">Review</a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php
            $total = $waiting;
            $path = '/admin/households';
            $query = [];
            require __DIR__ . '/../../partials/pagination.php';
            ?>
        <?php endif; ?>
    </section>

    <section class="span-4" aria-labelledby="hh-additions">
        <div class="section-head"><div><h2 id="hh-additions">Added after verification</h2></div></div>
        <?php if ($additions === []): ?>
            <p class="muted">No member has been added to a verified household since its verification.</p>
        <?php else: ?>
            <ol class="activity-feed">
                <?php foreach ($additions as $row): ?>
                    <li>
                        <span class="feed-icon<?= $row['status'] === 'active' ? '' : ' is-warning' ?>"><?= icon('plus') ?></span>
                        <p class="feed-text"><strong><?= e(HouseholdPresenter::relationshipLabel((string) $row['relationship'], $row['dependent_role'] ?? null)) ?></strong> added to <a class="ref" href="<?= e(url('/admin/households/' . $row['household_id'])) ?>"><?= e($row['household_reference']) ?></a></p>
                        <time class="feed-time" datetime="<?= e(str_replace(' ', 'T', (string) $row['registered_at'])) ?>"><?= e(format_date((string) $row['registered_at'])) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>
</div>

<section class="card" aria-labelledby="hh-recent">
    <div class="section-head"><div><h2 id="hh-recent">Recently changed</h2><p class="muted">Verified, suspended and dissolved households, latest change first.</p></div></div>
    <?php if ($recent === []): ?>
        <p class="muted mb-0">No household has been verified yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Household</th><th scope="col">Head of household</th><th scope="col">Members</th><th scope="col">Status</th><th scope="col">Changed</th></tr></thead>
                <tbody>
                <?php foreach ($recent as $row): ?>
                    <tr>
                        <td><a class="ref" href="<?= e(url('/admin/households/' . $row['id'])) ?>"><?= e($row['reference']) ?></a><span class="ws-admin-cell-sub"><?= e($row['city']) ?> · <?= e($row['tenancy_reference']) ?></span></td>
                        <td><?= e($row['head_name']) ?></td>
                        <td><?= e($row['active_members']) ?></td>
                        <td><?= status_badge('household', $row['status']) ?></td>
                        <td class="nowrap"><?= e(format_date($row['updated_at'])) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
