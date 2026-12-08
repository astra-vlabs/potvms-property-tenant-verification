<?php
/**
 * Active investigative access: ONLY the approved scope for APPROVED subjects (FR15).
 * The service leaves out every section that was not granted; this view renders what it gets.
 *
 * @var array<string, mixed> $request
 * @var list<string> $scope
 * @var list<array<string, mixed>> $subjects
 * @var list<array<string, mixed>> $notes
 * @var list<array<string, mixed>> $extensions
 * @var list<array<string, mixed>> $flags
 * @var bool $has_pending_extension
 * @var int $max_days
 * @var string $max_extension
 * @var list<string> $flag_types
 * @var string $viewed_at
 * @var string|null $subjects_locked why no one can be added (the blockchain layer is on, CHAIN-ARCHITECTURE.md §18)
 * @var array{value: int, max: int, unit: string, left_text: string, window_text: string, soon: bool} $window (ZrpGrantWindow)
 */

$shown = count(array_filter($subjects, static fn (array $s): bool => $s['status'] === 'approved'));
$subjectTexts = ['approved' => 'Approved', 'pending' => 'Awaiting approval', 'denied' => 'Not approved'];
?>
<div class="page-header">
    <div>
        <h1>Active case</h1>
        <p class="muted">Viewed <?= e(format_date($viewed_at, true)) ?>. This view has been recorded in the audit log, once per subject shown.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/requests/' . $request['id'])) ?>">Request details &amp; audit trail</a>
    </div>
</div>

<section class="record-hero ws-zrp-hero <?= $window['soon'] ? 'is-expired' : 'is-valid' ?>" aria-labelledby="case-ref">
    <div class="record-main">
        <p class="eyebrow eyebrow-plain">Investigative access · approved scope only</p>
        <div class="record-head">
            <p class="record-ref" id="case-ref"><?= e($request['reference']) ?></p>
            <?= status_badge('zrp', 'approved', 'Active') ?>
        </div>
        <dl class="record-facts">
            <div><dt>Docket</dt><dd class="mono"><?= e($request['docket']) ?></dd></div>
            <div><dt>Approved scope</dt><dd><?= e(implode(', ', array_map('label', $scope))) ?></dd></div>
            <div><dt>Subjects shown</dt><dd><?= e($shown) ?> of <?= e(count($subjects)) ?></dd></div>
            <div><dt>Access ends</dt><dd><?= e(format_date($request['expires_at'], true)) ?></dd></div>
        </dl>
        <?php
        $meterWindow = $window;
        $meterLabel = 'Time left';
        $meterHint = ucfirst($window['window_text']) . ', from the decision to the end of access';
        $meterClass = 'ws-zrp-hero-meter';
        require __DIR__ . '/../partials/grant_meter.php';
        ?>
    </div>
    <div class="record-media"><?= illustration('role-police') ?></div>
</section>

<?php foreach ($subjects as $subject): ?>
    <section class="card ws-zrp-subject" aria-labelledby="subject-<?= e($subject['id']) ?>">
        <div class="section-head">
            <div>
                <h2 id="subject-<?= e($subject['id']) ?>"><?= e($subject['display']) ?></h2>
                <p class="muted"><?= e($subject['identifier_type'] === 'passport' ? 'Passport' : 'National ID') ?></p>
            </div>
            <?= status_badge('review', $subject['status'], $subjectTexts[$subject['status']] ?? null) ?>
        </div>
        <?php if ($subject['status'] === 'pending'): ?>
            <p class="muted mb-0">Awaiting supervisor approval — no data is shown for this subject.</p>
        <?php elseif ($subject['status'] === 'denied'): ?>
            <p class="muted mb-0">The supervisor did not approve this subject — no data is shown.</p>
        <?php elseif ($subject['record'] === null): ?>
            <div class="result result-warning mb-0">
                <p class="result-title">No POTVMS record</p>
                <p class="mb-0">No tenant profile matches this identifier.</p>
            </div>
        <?php else: ?>
            <?php $record = $subject['record']; ?>
            <?php if (array_key_exists('identity', $record)): ?>
                <h3>Identity summary</h3>
                <dl class="record-facts ws-zrp-record">
                    <div><dt>Full name</dt><dd><?= e($record['identity']['full_name']) ?></dd></div>
                    <div><dt>POTVMS reference</dt><dd class="ref"><?= e($record['identity']['tvms_reference']) ?></dd></div>
                    <div><dt>Identity trust tier</dt><dd><?= e(label($record['identity']['trust_tier'])) ?></dd></div>
                </dl>
            <?php endif; ?>
            <?php if (array_key_exists('current_residence', $record)): ?>
                <h3 class="mt-1">Current residence</h3>
                <?php if ($record['current_residence'] === null): ?>
                    <p class="muted">No current tenancy on record.</p>
                <?php else: ?>
                    <dl class="record-facts ws-zrp-record">
                        <div class="record-fact-wide"><dt>Address</dt><dd><?= e($record['current_residence']['address']) ?></dd></div>
                        <?php if ($record['current_residence']['unit'] !== null): ?>
                            <div><dt>Unit</dt><dd><?= e($record['current_residence']['unit']) ?></dd></div>
                        <?php endif; ?>
                        <div><dt>Suburb</dt><dd><?= e($record['current_residence']['locality'] ?? '—') ?></dd></div>
                        <div><dt>City</dt><dd><?= e($record['current_residence']['city']) ?></dd></div>
                        <div><dt>Resident since</dt><dd><?= e(format_date($record['current_residence']['since'])) ?></dd></div>
                    </dl>
                <?php endif; ?>
            <?php endif; ?>
            <?php if (array_key_exists('household_panel', $record)): ?>
                <?php
                $panel = $record['household_panel'];
                $panelId = 'subject-' . $subject['id'] . '-household';
                $panelEmbedded = true;
                $panelAction = null;
                require __DIR__ . '/../../partials/household-panel.php';
                ?>
            <?php endif; ?>
            <?php if (array_key_exists('tenancy_history', $record)): ?>
                <h3 class="mt-1">Tenancy history</h3>
                <p class="muted small">The full residence timeline, newest first: every confirmed tenancy and every household membership<?= array_key_exists('identity', $record) ? '' : ' (members are named only with the identity summary scope)' ?>.</p>
                <?php
                $timeline = $record['timeline'] ?? [];
                $timelineLabel = 'Residence timeline of ' . $subject['display'];
                $timelineEmpty = 'No confirmed tenancies or household memberships on record.';
                require __DIR__ . '/../../partials/history-timeline.php';
                ?>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php endforeach; ?>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<div class="section-head section-head-lg ws-zrp-actions-head">
    <div>
        <h2>Work on this case</h2>
        <p class="muted">Additions and extensions wait for a supervisor; the current scope and expiry stand until then.</p>
    </div>
</div>
<div class="dash">
    <section class="card span-6" aria-labelledby="add-subject-title">
        <div class="section-head"><div><h3 id="add-subject-title">Add a subject</h3></div></div>
        <?php if (($subjects_locked ?? null) !== null): ?>
            <p class="muted mb-0"><?= e($subjects_locked) ?></p>
        <?php else: ?>
        <p class="muted small">The subject stays hidden until a supervisor approves the addition. The number itself is never stored, only a keyed hash; for security it is not kept after an error either, so enter it again.</p>
        <form method="post" action="<?= e(url('/zrp/cases/' . $request['id'] . '/subjects')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field<?= error('subject_type') !== null ? ' has-error' : '' ?>">
                <label for="subject_type">Identified by <span class="req" aria-hidden="true">*</span></label>
                <select id="subject_type" name="subject_type" required>
                    <option value="national_id" selected>National ID</option>
                    <option value="passport">Passport</option>
                </select>
                <?php if (error('subject_type') !== null): ?><span class="error-text"><?= e(error('subject_type')) ?></span><?php endif; ?>
            </div>
            <div class="field<?= error('subject_identifier') !== null ? ' has-error' : '' ?>">
                <label for="subject_identifier">ID or passport number <span class="req" aria-hidden="true">*</span></label>
                <input id="subject_identifier" name="subject_identifier" type="text" required maxlength="40" autocomplete="off">
                <?php if (error('subject_identifier') !== null): ?><span class="error-text"><?= e(error('subject_identifier')) ?></span><?php endif; ?>
            </div>
            <div class="field<?= error('subject_label') !== null ? ' has-error' : '' ?>">
                <label for="subject_label">Name or description</label>
                <input id="subject_label" name="subject_label" type="text" maxlength="120" autocomplete="off">
                <?php if (error('subject_label') !== null): ?><span class="error-text"><?= e(error('subject_label')) ?></span><?php endif; ?>
            </div>
            <button type="submit" class="btn btn-small">Request subject</button>
        </form>
        <?php endif; ?>
    </section>

    <section class="card span-6" aria-labelledby="extension-title">
        <div class="section-head"><div><h3 id="extension-title">Request an extension</h3></div></div>
        <?php if ($has_pending_extension): ?>
            <p class="muted mb-0">An extension request is already awaiting a supervisor.</p>
        <?php else: ?>
            <p class="muted small">The new expiry can be at most <?= e($max_days) ?> days from now. The current expiry stands until a supervisor approves.</p>
            <form method="post" action="<?= e(url('/zrp/cases/' . $request['id'] . '/extensions')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="field<?= error('requested_expires_at') !== null ? ' has-error' : '' ?>">
                    <label for="requested_expires_at">New expiry <span class="req" aria-hidden="true">*</span></label>
                    <input id="requested_expires_at" name="requested_expires_at" type="datetime-local" required max="<?= e($max_extension) ?>"
                           value="<?= e(old('requested_expires_at')) ?>">
                    <?php if (error('requested_expires_at') !== null): ?><span class="error-text"><?= e(error('requested_expires_at')) ?></span><?php endif; ?>
                </div>
                <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                    <label for="extension_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <textarea id="extension_reason" name="reason" required maxlength="1000"><?= e(old('reason')) ?></textarea>
                    <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-small">Request extension</button>
            </form>
        <?php endif; ?>
    </section>

    <section class="card span-6" aria-labelledby="flag-title">
        <div class="section-head"><div><h3 id="flag-title">Raise a flag</h3></div></div>
        <form method="post" action="<?= e(url('/zrp/cases/' . $request['id'] . '/flags')) ?>" novalidate>
            <?= csrf_field() ?>
            <input type="hidden" name="return_to" value="case">
            <div class="field<?= error('flag_type') !== null ? ' has-error' : '' ?>">
                <label for="flag_type">Type <span class="req" aria-hidden="true">*</span></label>
                <select id="flag_type" name="flag_type" required>
                    <?php foreach ($flag_types as $type): ?>
                        <option value="<?= e($type) ?>"<?= old('flag_type') === $type ? ' selected' : '' ?>><?= e(label($type)) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="field<?= error('flag_note') !== null ? ' has-error' : '' ?>">
                <label for="flag_note">Description <span class="req" aria-hidden="true">*</span></label>
                <textarea id="flag_note" name="flag_note" required maxlength="1000"><?= e(old('flag_note')) ?></textarea>
                <?php if (error('flag_note') !== null): ?><span class="error-text"><?= e(error('flag_note')) ?></span><?php endif; ?>
            </div>
            <button type="submit" class="btn btn-small">Raise flag</button>
        </form>
    </section>

    <section class="card span-6 ws-zrp-close" aria-labelledby="close-title">
        <div class="section-head"><div><h3 id="close-title">Close the case</h3></div></div>
        <p class="muted small">Closing ends your access immediately. It cannot be reopened; a new request would be needed. Tenants whose records you viewed are told after access ends.</p>
        <form method="post" action="<?= e(url('/zrp/cases/' . $request['id'] . '/close')) ?>" data-confirm="Close this case? Your access ends immediately.">
            <?= csrf_field() ?>
            <button type="submit" class="btn btn-danger">Close case</button>
        </form>
    </section>
</div>

<?php
$canNote = true;
$noteReturnTo = 'case';
require __DIR__ . '/../partials/activity.php';
?>
