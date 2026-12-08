<?php
/**
 * Supervisor approvals: subject additions and extensions on active grants, and open flags.
 *
 * @var list<array<string, mixed>> $subjects
 * @var list<array<string, mixed>> $extensions
 * @var list<array<string, mixed>> $flags
 * @var string $generated_at
 * @var bool $chain the blockchain layer is on (an approved extension is signed on chain first)
 */
$urgent = count(array_filter($flags, static fn (array $f): bool => $f['flag_type'] === 'urgent'));
?>
<div class="page-header">
    <div>
        <h1>Extensions &amp; subjects</h1>
        <p class="muted">Each subject addition and extension needs your approval. As of <?= e(format_date($generated_at, true)) ?>.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/grants')) ?>">Active grants</a>
    </div>
</div>

<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<ul class="queue-list ws-zrp-jump">
    <?php foreach ([
        ['#subject-additions', 'user-check', 'Subject additions', 'Subjects officers asked to add to an active case', count($subjects)],
        ['#extension-requests', 'calendar', 'Extension requests', 'Officers asking for more time on a grant', count($extensions)],
        ['#open-flags', 'flag', 'Open flags', $urgent > 0 ? $urgent . ' urgent' : 'Raised by officers on their cases', count($flags)],
    ] as [$href, $icon, $text, $hint, $n]): ?>
        <li<?= $n === 0 ? ' class="is-zero"' : '' ?>>
            <a href="<?= e($href) ?>">
                <span class="queue-icon"><?= icon($icon) ?></span>
                <span class="queue-text"><strong><?= e($text) ?></strong><span class="queue-hint"><?= e($hint) ?></span></span>
                <span class="queue-count"><?= $n > 0 ? e($n) : 'Clear' ?></span>
            </a>
        </li>
    <?php endforeach; ?>
</ul>

<section class="card" id="subject-additions" aria-labelledby="subject-additions-title">
    <div class="section-head">
        <div>
            <h2 id="subject-additions-title">Subject additions</h2>
            <p class="muted"><?= e(($chain ?? false)
                ? 'With the blockchain layer on, a grant covers only the people recorded on chain with its request, so an addition can only be denied: the officer submits a new request for anyone else.'
                : 'A subject stays hidden from the officer until you approve it.') ?></p>
        </div>
    </div>
    <?php if ($subjects === []): ?>
        <p class="muted mb-0">No subject additions are waiting.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th scope="col">Case</th><th scope="col">Subject</th><th scope="col">Requested</th><th scope="col">Grant ends</th><th scope="col">Decision</th></tr>
                </thead>
                <tbody>
                <?php foreach ($subjects as $subject): ?>
                    <tr>
                        <td><a class="ref" href="<?= e(url('/zrp/requests/' . $subject['request_id'])) ?>"><?= e($subject['request_reference']) ?></a></td>
                        <td><?= e($subject['label'] ?? 'Unnamed subject') ?><br><span class="muted small"><?= e($subject['identifier_type'] === 'passport' ? 'Passport' : 'National ID') ?></span></td>
                        <td><?= e(format_date($subject['created_at'], true)) ?><br><span class="muted small"><?= e($subject['added_by_name']) ?></span></td>
                        <td class="nowrap"><?= e(format_date($subject['request_expires_at'], true)) ?></td>
                        <td class="nowrap">
                            <?php if ($subject['can_decide']): ?>
                                <?php if (!($chain ?? false)): ?>
                                <form method="post" action="<?= e(url('/zrp/approvals/subjects/' . $subject['id'])) ?>" class="inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="decision" value="approve">
                                    <button type="submit" class="btn btn-small btn-primary">Approve</button>
                                </form>
                                <?php endif; ?>
                                <form method="post" action="<?= e(url('/zrp/approvals/subjects/' . $subject['id'])) ?>" class="inline" data-confirm="Deny this subject?">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="decision" value="deny">
                                    <button type="submit" class="btn btn-small btn-danger">Deny</button>
                                </form>
                            <?php else: ?>
                                <span class="muted small">Requested by you</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>

<section class="card" id="extension-requests" aria-labelledby="extension-requests-title">
    <div class="section-head">
        <div>
            <h2 id="extension-requests-title">Extension requests</h2>
            <?php if ($chain ?? false): ?>
                <p class="muted">The current expiry stands until you approve a new one. Approving prepares the extension for your signature on chain; the new expiry takes effect once the chain confirms it.</p>
            <?php else: ?>
                <p class="muted">The current expiry stands until you approve a new one.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($extensions === []): ?>
        <p class="muted mb-0">No extension requests are waiting.</p>
    <?php else: ?>
        <ul class="ws-zrp-list">
            <?php foreach ($extensions as $extension): ?>
                <li>
                    <span class="ws-zrp-list-icon" aria-hidden="true"><?= icon('calendar') ?></span>
                    <div class="ws-zrp-list-main">
                        <p class="ws-zrp-list-title">
                            <a class="ref" href="<?= e(url('/zrp/requests/' . $extension['request_id'])) ?>"><?= e($extension['request_reference']) ?></a>
                            <span class="muted small">Requested <?= e(format_date($extension['created_at'], true)) ?> by <?= e($extension['requested_by_name']) ?></span>
                        </p>
                        <dl class="record-facts ws-zrp-record">
                            <div><dt>Current expiry</dt><dd><?= e(format_date($extension['current_expires_at'], true)) ?></dd></div>
                            <div><dt>Requested expiry</dt><dd><?= e(format_date($extension['requested_expires_at'], true)) ?></dd></div>
                            <div class="record-fact-prose"><dt>Reason</dt><dd><?= nl2br(e($extension['reason'])) ?></dd></div>
                        </dl>
                        <?php if ($extension['can_decide']): ?>
                            <form method="post" action="<?= e(url('/zrp/approvals/extensions/' . $extension['id'])) ?>" class="ws-zrp-decide" novalidate>
                                <?= csrf_field() ?>
                                <div class="field">
                                    <label for="note-<?= e($extension['request_reference']) ?>">Note to the officer</label>
                                    <textarea id="note-<?= e($extension['request_reference']) ?>" name="note" maxlength="1000"></textarea>
                                </div>
                                <div class="actions">
                                    <button type="submit" name="decision" value="approve" class="btn btn-primary btn-small">Approve extension</button>
                                    <button type="submit" name="decision" value="deny" class="btn btn-danger btn-small">Deny extension</button>
                                </div>
                            </form>
                        <?php else: ?>
                            <p class="muted small mb-0">You requested this extension; another supervisor must decide.</p>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</section>

<section class="card" id="open-flags" aria-labelledby="open-flags-title">
    <div class="section-head">
        <div>
            <h2 id="open-flags-title">Open flags</h2>
            <p class="muted">Resolve a flag once it has been dealt with; the officer sees it as resolved.</p>
        </div>
    </div>
    <?php if ($flags === []): ?>
        <p class="muted mb-0">No open flags.</p>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead><tr><th scope="col">Case</th><th scope="col">Type</th><th scope="col">Description</th><th scope="col">Raised</th><th scope="col"><span class="sr-only">Action</span></th></tr></thead>
                <tbody>
                <?php foreach ($flags as $flag): ?>
                    <tr>
                        <td><a class="ref" href="<?= e(url('/zrp/requests/' . $flag['request_id'])) ?>"><?= e($flag['request_reference']) ?></a></td>
                        <td><span class="badge <?= $flag['flag_type'] === 'urgent' ? 'badge-danger' : 'badge-info' ?>"><?= e(label($flag['flag_type'])) ?></span></td>
                        <td><?= nl2br(e($flag['note'])) ?></td>
                        <td><?= e(format_date($flag['created_at'], true)) ?><br><span class="muted small"><?= e($flag['raised_by_name']) ?></span></td>
                        <td class="text-right">
                            <form method="post" action="<?= e(url('/zrp/approvals/flags/' . $flag['id'] . '/resolve')) ?>" data-confirm="Mark this flag resolved?">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-small">Resolve</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
