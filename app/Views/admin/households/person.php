<?php
/**
 * A person's household history, found by identity number (plan §3 rule 6; spec §4.7): the
 * household they are active in now, every membership they ever had (where, as what, who
 * delisted it and why) and refused attempts to register them elsewhere. The number is shown
 * masked; the search itself is audited as household.search with a keyed digest.
 *
 * @var array{found: bool, id_type: string, id_masked: string, current: array<string, mixed>|null,
 *     history: list<array<string, mixed>>, attempts: list<array<string, mixed>>} $result
 * @var array<string, string> $idTypes
 */
$current = $result['current'];
?>
<div class="page-header">
    <div>
        <h1>Household history</h1>
        <p class="muted mb-0"><?= e($idTypes[$result['id_type']] ?? '') ?> <span class="mono"><?= e($result['id_masked']) ?></span></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/households')) ?>">New search</a>
    </div>
</div>

<div class="dash">
    <?php if (!$result['found']): ?>
        <section class="card span-12">
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-search') ?></div>
                <p>No household has ever registered this identity number.<?= $result['attempts'] !== [] ? '' : ' It is free to join a household.' ?></p>
            </div>
        </section>
    <?php else: ?>
        <section class="record-hero<?= $current !== null ? ' is-valid' : '' ?> span-12" aria-labelledby="hh-person-now">
            <div class="record-main">
                <p class="eyebrow eyebrow-plain">Now</p>
                <?php if ($current !== null): ?>
                    <div class="record-head">
                        <a class="record-ref" id="hh-person-now" href="<?= e(url('/admin/households/' . $current['household_id'])) ?>"><?= e($current['household_reference']) ?></a>
                        <?= status_badge('household', $current['household_status'], null, 'badge-lg') ?>
                    </div>
                    <dl class="record-facts">
                        <div><dt>Registered as</dt><dd><?= e($current['name']) ?></dd></div>
                        <div><dt>Relationship</dt><dd><?= e($current['relationship_label']) ?></dd></div>
                        <div><dt>Head of household</dt><dd><?= e($current['head_name']) ?></dd></div>
                        <div><dt>Member since</dt><dd><?= e(format_date($current['registered_at'])) ?></dd></div>
                        <div><dt>Tenancy</dt><dd class="ref"><?= e($current['tenancy_reference']) ?></dd></div>
                        <div><dt>City</dt><dd><?= e($current['city']) ?></dd></div>
                    </dl>
                <?php else: ?>
                    <h2 class="focus-title" id="hh-person-now">Not active in any household</h2>
                    <p class="muted mb-0">Every membership below has ended, so this person can be registered in a household.</p>
                <?php endif; ?>
            </div>
        </section>

        <section class="card span-12" aria-labelledby="hh-person-history">
            <div class="section-head"><div><h2 id="hh-person-history">Every membership</h2><p class="muted">Newest first. Memberships are never deleted.</p></div></div>
            <ol class="ws-hh-history">
                <?php foreach ($result['history'] as $row): ?>
                    <li class="<?= $row['status'] === 'active' ? 'is-current' : '' ?>">
                        <span class="ws-hh-history-dot" aria-hidden="true"></span>
                        <div>
                            <p class="ws-hh-history-head"><a class="ref" href="<?= e(url('/admin/households/' . $row['household_id'])) ?>"><?= e($row['household_reference']) ?></a> <?= status_badge('member', $row['status']) ?></p>
                            <p class="ws-hh-history-line"><?= e($row['relationship_label']) ?> of <?= e($row['head_name']) ?>, <?= e($row['city']) ?> · registered as <?= e($row['name']) ?></p>
                            <p class="ws-hh-history-line muted"><?= e(format_date($row['registered_at'])) ?> – <?= $row['delisted_at'] !== null ? e(format_date((string) $row['delisted_at'])) : 'now' ?>
                                <?php if ($row['delisted_at'] !== null): ?> · delisted by <?= e($row['delisted_by_role'] === 'admin' ? 'administrator' . ($row['delisted_by_name'] !== null ? ' ' . $row['delisted_by_name'] : '') : ($row['delisted_by_role'] === 'system' ? 'the system' : 'the head of household')) ?><?php endif; ?></p>
                            <?php if ($row['reason'] !== null): ?><p class="ws-hh-history-reason"><?= e($row['reason']) ?></p><?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
    <?php endif; ?>

    <?php if ($result['attempts'] !== []): ?>
        <section class="card span-12" aria-labelledby="hh-person-attempts">
            <div class="section-head"><div><h2 id="hh-person-attempts">Refused registrations of this identity</h2><p class="muted">A head of household tried to register this person while they were active elsewhere.</p></div></div>
            <div class="table-wrap">
                <table class="table">
                    <thead><tr><th scope="col">When</th><th scope="col">Household that tried</th></tr></thead>
                    <tbody>
                    <?php foreach ($result['attempts'] as $attempt): ?>
                        <tr>
                            <td class="nowrap"><?= e(format_date((string) $attempt['created_at'], true)) ?></td>
                            <td><?php if ($attempt['household_reference'] !== null): ?><a class="ref" href="<?= e(url('/admin/households/' . $attempt['subject_id'])) ?>"><?= e($attempt['household_reference']) ?></a><?php else: ?>—<?php endif; ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</div>
