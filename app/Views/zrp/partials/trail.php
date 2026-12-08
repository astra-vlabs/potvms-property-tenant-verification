<?php
/**
 * Audit trail of one request (every submission, decision, view, note, extension and flag).
 *
 * @var list<array<string, mixed>> $trail
 */
?>
<section class="card ws-zrp-trail" aria-labelledby="request-trail">
    <div class="section-head">
        <div>
            <h2 id="request-trail">Audit trail</h2>
            <p class="muted">Every action on this request, as recorded in the append-only audit log.</p>
        </div>
    </div>
    <?php if ($trail === []): ?>
        <p class="muted small mb-0">No entries.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th scope="col">When</th><th scope="col">Event</th><th scope="col">By</th><th scope="col">Outcome</th></tr>
                </thead>
                <tbody>
                <?php foreach ($trail as $entry): ?>
                    <tr>
                        <td class="nowrap"><?= e(format_date($entry['created_at'], true)) ?></td>
                        <td><?= e($entry['action']) ?><?php if ($entry['detail'] !== null): ?> <span class="muted small">(<?= e(label($entry['detail'])) ?>)</span><?php endif; ?></td>
                        <td><?= e($entry['actor']) ?></td>
                        <td><?= status_badge('audit', $entry['outcome']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
