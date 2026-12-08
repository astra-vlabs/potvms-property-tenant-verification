<?php
/**
 * One investigative access request: the head (status, facts, lifecycle), the details, the
 * subjects, the supervisor's actions, activity and the audit trail.
 *
 * @var array<string, mixed> $request
 * @var list<array<string, mixed>> $subjects
 * @var list<array<string, mixed>> $notes
 * @var list<array<string, mixed>> $extensions
 * @var list<array<string, mixed>> $flags
 * @var list<array<string, mixed>> $trail
 * @var int|null $docket_matches
 * @var array<string, bool> $can
 * @var int $max_days
 * @var string $viewed_at
 * @var AuthUser $user
 * @var array<string, mixed>|null $chain ZrpChainService::panel() (null with the blockchain layer off)
 */

use App\Core\AuthUser;

$statusMessages = [
    'pending' => 'Awaiting a supervisor\'s decision. No subject data is available yet.',
    'approved' => 'Access is active until ' . format_date($request['expires_at'], true) . '.',
    'denied' => 'This request was denied. No subject data can be viewed.',
    'revoked' => 'A supervisor revoked this access. No subject data can be viewed.',
    'expired' => 'This access has expired. No subject data can be viewed.',
    'closed' => 'This case is closed. No subject data can be viewed.',
];
$isSupervisor = $user->isInstitution(AuthUser::INSTITUTION_SUPERVISOR);
$heroContext = 'request';
?>
<div class="page-header">
    <div>
        <h1>Access request</h1>
        <p class="muted"><?= e($statusMessages[$request['status']] ?? label($request['status'])) ?> Viewed <?= e(format_date($viewed_at, true)) ?> · this view is logged.</p>
    </div>
    <div class="actions">
        <?php if ($isSupervisor): ?>
            <a class="btn" href="<?= e(url('/zrp/grants')) ?>">Active grants</a>
        <?php else: ?>
            <a class="btn" href="<?= e(url('/zrp/requests')) ?>">My requests</a>
        <?php endif; ?>
    </div>
</div>

<?php if ($docket_matches !== null && $docket_matches > 0): ?>
    <div class="alert alert-info">This docket reference appears on <?= e($docket_matches) ?> other request(s) of your institution.</div>
<?php endif; ?>

<?php require __DIR__ . '/../partials/request_hero.php'; ?>

<?php if (($chain ?? null) !== null): ?>
    <?php require __DIR__ . '/../partials/chain_step.php'; ?>
    <?php require __DIR__ . '/../partials/chain_record.php'; ?>
<?php endif; ?>

<div class="dash">
    <div class="span-7"><?php require __DIR__ . '/../partials/request_summary.php'; ?></div>
    <div class="span-5"><?php require __DIR__ . '/../partials/subjects.php'; ?></div>
</div>

<?php
$canNote = $can['note'];
$noteReturnTo = 'request';
$flagFormReturn = $can['flag'] ? 'request' : null;
require __DIR__ . '/../partials/activity.php';
require __DIR__ . '/../partials/trail.php';
?>
