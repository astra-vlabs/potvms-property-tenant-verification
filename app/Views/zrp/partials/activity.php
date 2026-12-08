<?php
/**
 * Case activity: notes (with an optional add-note form), then extension requests and flags.
 *
 * @var list<array<string, mixed>> $notes
 * @var list<array<string, mixed>> $extensions
 * @var list<array<string, mixed>> $flags
 * @var array<string, mixed> $request
 * @var bool $canNote
 * @var string $noteReturnTo request|case|review
 * @var string|null $flagFormReturn when set, a folded "Raise a flag" form closes the flags list (return_to value)
 */
$flagFormReturn ??= null;
$extensionTexts = ['pending' => 'Awaiting a supervisor', 'lapsed' => 'Lapsed (access ended)'];
?>
<div class="dash ws-zrp-activity">
    <section class="card span-7" aria-labelledby="case-notes">
        <div class="section-head">
            <div>
                <h2 id="case-notes">Case notes</h2>
                <p class="muted">Encrypted; visible to the officer and the supervisors of your institution.</p>
            </div>
        </div>
        <?php if ($canNote): ?>
            <form method="post" action="<?= e(url('/zrp/requests/' . $request['id'] . '/notes')) ?>" class="ws-zrp-note-form" novalidate>
                <?= csrf_field() ?>
                <input type="hidden" name="return_to" value="<?= e($noteReturnTo) ?>">
                <div class="field<?= error('note') !== null ? ' has-error' : '' ?>">
                    <label for="note">Add a note <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="note" name="note" required maxlength="2000"><?= e(old('note')) ?></textarea>
                    <?php if (error('note') !== null): ?><span class="error-text"><?= e(error('note')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-small">Add note</button>
            </form>
        <?php endif; ?>
        <?php if ($notes === []): ?>
            <p class="muted small mb-0">No notes yet.</p>
        <?php else: ?>
            <ol class="activity-feed mb-0">
                <?php foreach ($notes as $note): ?>
                    <li>
                        <span class="feed-icon"><?= icon('file-text') ?></span>
                        <p class="feed-text">
                            <strong><?= e($note['author_name']) ?></strong> <span class="muted">(<?= e(label($note['author_role'])) ?>)</span>
                            <span class="ws-zrp-note"><?= nl2br(e($note['note'])) ?></span>
                        </p>
                        <time class="feed-time" datetime="<?= e(str_replace(' ', 'T', $note['created_at'])) ?>"><?= e(format_date($note['created_at'], true)) ?></time>
                    </li>
                <?php endforeach; ?>
            </ol>
        <?php endif; ?>
    </section>

    <section class="card span-5" aria-labelledby="case-followups">
        <div class="section-head">
            <div>
                <h2 id="case-followups">Extensions and flags</h2>
                <p class="muted">Each extension needs a supervisor; flags stay open until one resolves them.</p>
            </div>
        </div>
        <h3 class="ws-zrp-subhead">Extension requests</h3>
        <?php if ($extensions === []): ?>
            <p class="muted small">No extension requests.</p>
        <?php else: ?>
            <ul class="ws-zrp-list">
                <?php foreach ($extensions as $extension): ?>
                    <li>
                        <span class="ws-zrp-list-icon" aria-hidden="true"><?= icon('calendar') ?></span>
                        <div class="ws-zrp-list-main">
                            <p class="ws-zrp-list-title">
                                <strong>Until <?= e(format_date($extension['requested_expires_at'], true)) ?></strong>
                                <?= status_badge('review', $extension['status'] === 'lapsed' ? 'expired' : $extension['status'], $extensionTexts[$extension['status']] ?? null) ?>
                            </p>
                            <p class="ws-zrp-list-body"><?= nl2br(e($extension['reason'])) ?></p>
                            <p class="ws-zrp-list-meta">
                                Asked <?= e(format_date($extension['created_at'], true)) ?> by <?= e($extension['requested_by_name']) ?>
                                <?php if ($extension['decided_at'] !== null): ?>
                                    · decided <?= e(format_date($extension['decided_at'], true)) ?> by <?= e($extension['decided_by_name']) ?>
                                <?php endif; ?>
                            </p>
                            <?php if ($extension['decision_note'] !== null): ?>
                                <p class="ws-zrp-list-meta">Supervisor's note: <?= e($extension['decision_note']) ?></p>
                            <?php endif; ?>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <h3 class="ws-zrp-subhead">Flags</h3>
        <?php if ($flags === []): ?>
            <p class="muted small<?= $flagFormReturn === null ? ' mb-0' : '' ?>">No flags raised.</p>
        <?php else: ?>
            <ul class="ws-zrp-list">
                <?php foreach ($flags as $flag): ?>
                    <li>
                        <span class="ws-zrp-list-icon" aria-hidden="true"><?= icon('flag') ?></span>
                        <div class="ws-zrp-list-main">
                            <p class="ws-zrp-list-title">
                                <span class="badge <?= $flag['flag_type'] === 'urgent' ? 'badge-danger' : 'badge-info' ?>"><?= e(label($flag['flag_type'])) ?></span>
                                <?= status_badge('flag', $flag['status'], $flag['status'] === 'open' ? 'Open' : 'Resolved') ?>
                            </p>
                            <p class="ws-zrp-list-body"><?= nl2br(e($flag['note'])) ?></p>
                            <p class="ws-zrp-list-meta">
                                Raised <?= e(format_date($flag['created_at'], true)) ?> by <?= e($flag['raised_by_name']) ?>
                                <?php if ($flag['status'] !== 'open'): ?>
                                    · resolved <?= e(format_date($flag['resolved_at'], true)) ?> by <?= e($flag['resolved_by_name']) ?>
                                <?php endif; ?>
                            </p>
                        </div>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php if ($flagFormReturn !== null): ?>
            <div class="ws-zrp-flag-form">
            <details class="details-flush"<?= error('flag_note') !== null || error('flag_type') !== null ? ' open' : '' ?>>
                <summary>Raise a flag</summary>
                <form method="post" action="<?= e(url('/zrp/cases/' . $request['id'] . '/flags')) ?>" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="return_to" value="<?= e($flagFormReturn) ?>">
                    <div class="field<?= error('flag_type') !== null ? ' has-error' : '' ?>">
                        <label for="flag_type">Type <span class="req" aria-hidden="true">*</span></label>
                        <select id="flag_type" name="flag_type" required>
                            <?php foreach (['urgent', 'data_quality', 'scope_concern', 'other'] as $type): ?>
                                <option value="<?= e($type) ?>"<?= old('flag_type') === $type ? ' selected' : '' ?>><?= e(label($type)) ?></option>
                            <?php endforeach; ?>
                        </select>
                        <?php if (error('flag_type') !== null): ?><span class="error-text"><?= e(error('flag_type')) ?></span><?php endif; ?>
                    </div>
                    <div class="field<?= error('flag_note') !== null ? ' has-error' : '' ?>">
                        <label for="flag_note">Description <span class="req" aria-hidden="true">*</span></label>
                        <textarea id="flag_note" name="flag_note" required maxlength="1000"><?= e(old('flag_note')) ?></textarea>
                        <span class="hint">An urgent flag moves a pending request to the top of the review queue.</span>
                        <?php if (error('flag_note') !== null): ?><span class="error-text"><?= e(error('flag_note')) ?></span><?php endif; ?>
                    </div>
                    <button type="submit" class="btn btn-small">Raise flag</button>
                </form>
            </details>
            </div>
        <?php endif; ?>
    </section>
</div>
