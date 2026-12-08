<?php
/**
 * Supervisor review queue: pending requests of the supervisor's own institution, urgent first.
 *
 * @var list<array<string, mixed>> $requests
 */
$scopeText = static fn (array $scope): string => $scope === [] ? '—' : implode(', ', array_map('label', $scope));
$decidable = count(array_filter($requests, static fn (array $r): bool => !$r['own']));
?>
<div class="page-header">
    <div>
        <h1>Pending requests</h1>
        <p class="muted">Approve the full scope, approve a narrower scope or shorter expiry, or deny with a reason. Urgent requests are listed first.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/grants')) ?>">Active grants</a>
    </div>
</div>

<section class="card" aria-labelledby="zrp-queue-title">
    <div class="section-head">
        <div>
            <h2 id="zrp-queue-title"><?= e($decidable) ?> waiting for your decision</h2>
            <p class="muted">Your institution only. You can never decide a request you submitted.</p>
        </div>
    </div>
    <?php if ($requests === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No requests are awaiting a decision. New requests from your officers appear here as soon as they are submitted.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr>
                    <th scope="col">Reference</th>
                    <th scope="col">Officer</th>
                    <th scope="col">Docket</th>
                    <th scope="col">Requested scope</th>
                    <th scope="col">Subjects</th>
                    <th scope="col">Requested expiry</th>
                    <th scope="col">Submitted</th>
                    <th scope="col"><span class="sr-only">Action</span></th>
                </tr>
                </thead>
                <tbody>
                <?php foreach ($requests as $item): ?>
                    <tr>
                        <td class="nowrap">
                            <span class="ref"><?= e($item['reference']) ?></span>
                            <?php if ($item['urgent']): ?><span class="badge badge-danger">Urgent</span><?php endif; ?>
                            <?php if (($item['chain'] ?? null) !== null): ?>
                                <?php $strip = $item['chain']; $stripCompact = true; require __DIR__ . '/../partials/chain_strip.php'; ?>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap"><?= e($item['officer_name']) ?></td>
                        <td class="mono"><?= e($item['docket']) ?></td>
                        <td><?= e($scopeText($item['requested_scope'])) ?></td>
                        <td><?= e($item['subject_count']) ?></td>
                        <td class="nowrap"><?= e(format_date($item['requested_expires_at'], true)) ?></td>
                        <td class="nowrap"><?= e(format_date($item['created_at'], true)) ?></td>
                        <td class="nowrap text-right">
                            <?php if ($item['own']): ?>
                                <span class="badge badge-muted">Submitted by you</span>
                                <span class="muted small">Another supervisor must decide.</span>
                            <?php else: ?>
                                <a class="btn btn-small btn-primary" href="<?= e(url('/zrp/review/' . $item['id'])) ?>">Review <?= icon('arrow-right') ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
