<?php
/**
 * Supervisor: tenant notices of the institution's ended grants (§5.9 notification policy),
 * with deferral. There is deliberately no way to cancel a notice.
 *
 * @var list<array<string, mixed>> $notices
 * @var int $waiting_count
 * @var int $notice_days
 * @var int $max_deferral_days
 * @var string $min_deferral_date
 * @var string $max_deferral_date
 * @var int $min_reason
 * @var string $generated_at
 */
$waiting = array_values(array_filter($notices, static fn (array $n): bool => $n['status'] !== 'sent'));
$sent = array_values(array_filter($notices, static fn (array $n): bool => $n['status'] === 'sent'));
$deferred = count(array_filter($waiting, static fn (array $n): bool => $n['status'] === 'deferred'));
$emailText = static fn (?string $status): string => match ($status) {
    'sent' => 'Emailed',
    'suppressed' => 'Email suppressed',
    'failed' => 'Email failed',
    default => 'Workspace only',
};
?>
<div class="page-header">
    <div>
        <h1>Tenant notices</h1>
        <p class="muted">Every tenant whose record was viewed is told when investigative access ends. A notice cannot be cancelled. As of <?= e(format_date($generated_at, true)) ?>.</p>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php // The policy, not a focal block: a focus panel is a dashboard's one "what matters now" (design system §8). ?>
<section class="card card-canvas ws-zrp-policy" aria-labelledby="notice-policy">
    <div class="ws-zrp-policy-copy">
        <p class="eyebrow eyebrow-plain">How tenant notices work</p>
        <h2 id="notice-policy">Tenants are told <?= e($notice_days) ?> <?= $notice_days === 1 ? 'day' : 'days' ?> after access ends.</h2>
        <p>
            The notice says which institution looked, the request reference, what was viewed and when. Tenants see nothing before it is sent.
            You may defer a notice with a legal reason, by at most <?= e($max_deferral_days) ?> days at a time.
        </p>
        <p class="kv-inline mb-0">
            <span><strong><?= e($waiting_count) ?></strong> waiting</span>
            <span><strong><?= e($deferred) ?></strong> deferred</span>
            <span><strong><?= e(count($sent)) ?></strong> sent</span>
        </p>
    </div>
    <div class="ws-zrp-policy-art"><?= illustration('feature-notice') ?></div>
</section>

<section class="card" aria-labelledby="notices-waiting">
    <div class="section-head">
        <div>
            <h2 id="notices-waiting">Waiting to be sent</h2>
            <p class="muted">Scheduled notices go out on the date shown; deferred ones on their new date.</p>
        </div>
    </div>
    <?php if ($waiting === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No tenant notices are waiting.</p>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th scope="col">Case</th><th scope="col">Subject</th><th scope="col">Status</th><th scope="col">Goes out</th><th scope="col">Deferral</th><th scope="col">Defer</th></tr>
                </thead>
                <tbody>
                <?php foreach ($waiting as $index => $notice): ?>
                    <tr>
                        <td><a class="ref" href="<?= e(url('/zrp/requests/' . $notice['request_id'])) ?>"><?= e($notice['request_reference']) ?></a></td>
                        <td><?= e($notice['subject']) ?></td>
                        <td>
                            <?= status_badge('notice', $notice['status'], $notice['status'] === 'deferred' ? 'Deferred' : 'Scheduled') ?>
                            <?php if ($notice['status'] === 'deferred'): ?>
                                <br><span class="muted small"><?= e($notice['deferral_count']) ?> <?= (int) $notice['deferral_count'] === 1 ? 'deferral' : 'deferrals' ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="nowrap">
                            <?= e(format_date($notice['effective_due_at'], true)) ?>
                            <?php if ($notice['status'] === 'deferred'): ?>
                                <br><span class="muted small">Originally <?= e(format_date($notice['due_at'], true)) ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($notice['deferral_reason'] !== null): ?>
                                <?= nl2br(e($notice['deferral_reason'])) ?>
                                <br><span class="muted small">
                                    <?= e($notice['deferred_by_name'] ?? 'Unknown') ?>, <?= e(format_date($notice['deferred_at'], true)) ?>
                                </span>
                            <?php else: ?>
                                <span class="muted">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($notice['can_defer']): ?>
                                <details class="details-flush">
                                    <summary>Defer…</summary>
                                    <form method="post" action="<?= e(url('/zrp/notices/' . $notice['id'] . '/defer')) ?>"
                                          data-confirm="Defer the tenant notice for <?= e($notice['request_reference']) ?>? The deferral and its reason are recorded." novalidate>
                                        <?= csrf_field() ?>
                                        <div class="field">
                                            <label for="deferred-until-<?= e($index) ?>">Send on <span class="req" aria-hidden="true">*</span></label>
                                            <input type="date" id="deferred-until-<?= e($index) ?>" name="deferred_until" required
                                                   min="<?= e($min_deferral_date) ?>" max="<?= e($max_deferral_date) ?>">
                                            <p class="hint">At the latest <?= e(format_date($max_deferral_date)) ?>.</p>
                                        </div>
                                        <div class="field">
                                            <label for="deferral-reason-<?= e($index) ?>">Legal reason <span class="req" aria-hidden="true">*</span></label>
                                            <textarea id="deferral-reason-<?= e($index) ?>" name="reason" required
                                                      minlength="<?= e($min_reason) ?>" maxlength="1000"></textarea>
                                            <p class="hint">At least <?= e($min_reason) ?> characters, e.g. the ongoing investigation the notice would prejudice.</p>
                                        </div>
                                        <button type="submit" class="btn btn-small btn-primary">Defer notice</button>
                                    </form>
                                </details>
                            <?php else: ?>
                                <span class="muted small">Not available</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" aria-labelledby="notices-sent">
    <div class="section-head">
        <div>
            <h2 id="notices-sent">Sent</h2>
            <p class="muted">The tenant can read these in their workspace.</p>
        </div>
    </div>
    <?php if ($sent === []): ?>
        <p class="muted mb-0">No tenant notices have been sent yet.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Case</th><th scope="col">Subject</th><th scope="col">Sent</th><th scope="col">Delivery</th><th scope="col">Deferrals</th></tr></thead>
                <tbody>
                <?php foreach ($sent as $notice): ?>
                    <tr>
                        <td><a class="ref" href="<?= e(url('/zrp/requests/' . $notice['request_id'])) ?>"><?= e($notice['request_reference']) ?></a></td>
                        <td><?= e($notice['subject']) ?></td>
                        <td class="nowrap"><?= e(format_date($notice['sent_at'], true)) ?></td>
                        <td><?= e($emailText($notice['email_status'])) ?></td>
                        <td><?= e($notice['deferral_count']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
