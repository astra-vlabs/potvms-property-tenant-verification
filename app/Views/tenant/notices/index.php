<?php
/**
 * Tenant: notices that an investigating institution accessed the tenant's record (§5.9).
 * Only notices already sent are listed.
 *
 * @var list<array<string, mixed>> $notices
 * @var int $unread
 * @var string $as_at
 */
?>
<div class="page-header">
    <div>
        <h1>Notices</h1>
        <p class="muted mb-0">
            When the police (ZRP) view information from your POTVMS record during an investigation, you are told here after the
            access has ended: who looked, what they saw and for how long. Every such access needs a supervisor's approval, is
            limited in scope and time, and is recorded in the audit log.
        </p>
    </div>
</div>

<section class="card" aria-labelledby="tn-notices">
    <div class="section-head ws-doc-head">
        <div>
            <h2 id="tn-notices">Your notices</h2>
            <p class="muted"><?= $notices === [] ? 'None so far.' : 'Newest first. Open one to see what was viewed and for how long.' ?></p>
        </div>
        <?php if ($unread > 0): ?>
            <span class="badge badge-warning"><?= e($unread) ?> unread</span>
        <?php elseif ($notices !== []): ?>
            <span class="ws-tn-count"><?= e(count($notices)) ?><span class="sr-only"> <?= count($notices) === 1 ? 'notice' : 'notices' ?></span></span>
        <?php endif; ?>
    </div>
    <?php if ($notices === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('feature-notice') ?></div>
            <p>You have no notices. If the police view your record during an investigation, you are told here once the access has ended.</p>
        </div>
    <?php else: ?>
        <?php // The same row pattern as the document list: icon, what it is, when, one action. ?>
        <ul class="ws-doc-list" aria-label="Notices, newest first">
            <?php foreach ($notices as $notice): ?>
                <li class="ws-doc-row ws-tn-notice-row">
                    <span class="ws-doc-icon"><?= icon('bell') ?></span>
                    <div class="ws-doc-main">
                        <p class="ws-doc-name">
                            <?= e($notice['institution_name']) ?> viewed your record
                            <?php if ($notice['read_at'] === null): ?><span class="badge badge-warning">New</span><?php endif; ?>
                        </p>
                        <p class="ws-doc-meta">
                            <span class="ref"><?= e($notice['request_reference']) ?></span>
                            <span class="ws-doc-type"><?= e(implode(', ', array_map('label', $notice['scopes']))) ?></span>
                            <span><?= e(format_date($notice['access_from'])) ?> to <?= e(format_date($notice['access_until'])) ?></span>
                        </p>
                    </div>
                    <p class="ws-doc-facts">
                        <span>Received</span>
                        <time datetime="<?= e(date('c', strtotime((string) $notice['sent_at']))) ?>"><?= e(format_date($notice['sent_at'])) ?></time>
                    </p>
                    <a class="btn btn-small" href="<?= e(url('/tenant/notices/' . $notice['id'])) ?>"
                       aria-label="<?= e('Read the notice from ' . $notice['institution_name'] . ', ' . $notice['request_reference']) ?>">Read</a>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
    <p class="muted small mt-1 mb-0">As at <?= e(format_date($as_at, true)) ?>.</p>
</section>
