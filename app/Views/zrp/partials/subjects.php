<?php
/**
 * Subjects of a request: label, identifier type and status. Identifiers are never shown.
 * "lapsed" = the addition was still awaiting a supervisor when the access ended.
 *
 * @var list<array<string, mixed>> $subjects
 */
$subjectTexts = [
    'pending' => 'Awaiting approval',
    'approved' => 'Approved',
    'denied' => 'Denied',
    'lapsed' => 'Lapsed (access ended)',
];
?>
<section class="card ws-zrp-subjects" aria-labelledby="request-subjects">
    <div class="section-head">
        <div>
            <h2 id="request-subjects">Subjects</h2>
            <p class="muted">Identifiers are never shown or stored, only a keyed hash.</p>
        </div>
    </div>
    <?php if ($subjects === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-search') ?></div>
            <p>No subjects.</p>
        </div>
    <?php else: ?>
        <ul class="ws-zrp-list">
            <?php foreach ($subjects as $subject): ?>
                <li>
                    <span class="ws-zrp-list-icon" aria-hidden="true"><?= icon($subject['identifier_type'] === 'passport' ? 'globe' : 'id-card') ?></span>
                    <div class="ws-zrp-list-main">
                        <p class="ws-zrp-list-title">
                            <strong><?= e($subject['display']) ?></strong>
                            <?= status_badge('review', $subject['status'] === 'lapsed' ? 'expired' : $subject['status'], $subjectTexts[$subject['status']] ?? null) ?>
                        </p>
                        <p class="ws-zrp-list-meta">
                            <?= e($subject['identifier_type'] === 'passport' ? 'Passport' : 'National ID') ?>
                            · added <?= e(format_date($subject['created_at'], true)) ?> by <?= e($subject['added_by_name']) ?>
                            <?php if ($subject['decided_at'] !== null): ?>
                                · decided <?= e(format_date($subject['decided_at'], true)) ?><?= $subject['decided_by_name'] !== null ? ' by ' . e($subject['decided_by_name']) : '' ?>
                            <?php endif; ?>
                        </p>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>
