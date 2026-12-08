<?php
/**
 * Error page for every HttpException and server error (rendered by Kernel::errorPage):
 * a large status numeral, the heading, what to do next, and an illustration chosen by status.
 *
 * @var int $status
 * @var string $heading
 * @var string $message
 * @var \App\Core\AuthUser|null $user
 */
$status = (int) $status;
$hints = [
    403 => 'If you think you should have access, ask your administrator. Refused requests are recorded in the audit log.',
    404 => 'The page may have moved, or the address may be mistyped.',
    405 => 'That action is not available at this address.',
    419 => 'Forms expire to protect your account. Go back, reload the page and try again.',
    429 => 'Wait a few minutes before trying again.',
];
$hint = $hints[$status] ?? 'The problem has been logged. Please try again in a moment.';
// A specific message (e.g. "Tenancy not found.") leads and the hint follows as the next step;
// bare defaults that only repeat the heading give way to the hint. A server error keeps the
// calm hint and shows its (debug-only) detail underneath.
$generic = in_array($message, ['', 'Not found.', 'Method not allowed.'], true);
if ($status >= 500) {
    [$lead, $detail] = [$hint, $message];
} else {
    [$lead, $detail] = $generic ? [$hint, ''] : [$message, $hint];
}
$art = match (true) {
    $status === 404 || $status === 405 => 'error-404',
    in_array($status, [403, 419, 429], true) => 'error-403',
    default => 'error-generic',
};
$hasArt = is_file(__DIR__ . '/../illustrations/' . $art . '.php');
?>
<section class="error-page" aria-labelledby="error-title">
    <div class="error-copy">
        <p class="eyebrow eyebrow-plain">Error <?= e($status) ?></p>
        <p class="error-code" aria-hidden="true"><?= e($status) ?></p>
        <h1 id="error-title"><?= e($heading) ?></h1>
        <p class="lead"><?= e($lead) ?></p>
        <?php if ($detail !== ''): ?>
            <p class="error-detail<?= $status >= 500 ? ' mono' : '' ?>"><?= e($detail) ?></p>
        <?php endif; ?>
        <div class="actions">
            <?php if ($user !== null): ?>
                <a class="btn btn-primary" href="<?= e(url('/')) ?>"><?= icon('dashboard') ?>Go to your dashboard</a>
            <?php else: ?>
                <a class="btn btn-primary" href="<?= e(url('/login')) ?>"><?= icon('login') ?>Sign in</a>
                <a class="btn" href="<?= e(url('/verify')) ?>"><?= icon('qr') ?>Verify a certificate</a>
            <?php endif; ?>
            <button type="button" class="btn btn-ghost" data-back hidden><?= icon('arrow-left') ?>Go back</button>
        </div>
    </div>
    <?php if ($hasArt): ?>
        <div class="error-art"><?= illustration($art) ?></div>
    <?php endif; ?>
</section>
