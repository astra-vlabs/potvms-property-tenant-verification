<?php
/**
 * Public: the result of a certificate check (§5.8, TC22), rendered in layouts/public so the stage
 * can run full width (PublicVerifyController). The answer IS the page: a full-width
 * stage on the status's soft tint, centred in the viewport, with a 96px status glyph, the status
 * word at display size, the reference as a large .ref and a row of three dates; then the privacy
 * note and the next step. Each status has its own treatment: valid (green, a check), expired
 * (gold, a clock), revoked (red, a cross) and not found (neutral, a question mark, no reference
 * block at all, and the check form again so a mistyped code can be retried at once).
 *
 * Status, reference and dates only, never personal data. While the chain layer is on, the on-chain proof
 * follows the answer (verify/_chain-proof.php: the chain's own answer, its block and transaction, and the
 * call to repeat it independently; TC31).
 *
 * @var array{status: string, reference: string|null, issued_at: string|null, expires_at: string|null, checked_at: string,
 *     chain?: array<string, mixed>|null} $result
 */
$status = in_array($result['status'], ['valid', 'expired', 'revoked'], true) ? $result['status'] : 'not_found';
[$word, $message, $expiryLabel] = [
    'valid' => ['Valid', 'This certificate is genuine and currently valid.', 'Valid until'],
    'expired' => ['Expired', 'This certificate was genuine but has expired. It is no longer proof of residence; the holder must obtain a new one.', 'Expired on'],
    'revoked' => ['Revoked', 'This certificate has been revoked and is not valid.', 'Expiry date'],
    'not_found' => ['Not found', 'No certificate matches this code. Check that it was scanned or typed correctly. A certificate that cannot be found here is not genuine.', ''],
][$status];
// The glyph's mark, drawn on a 96px disc (viewBox 0 0 96 96).
$mark = [
    'valid' => '<path d="M29 49.5l12.5 12.5L67.5 35"/>',
    'expired' => '<circle cx="48" cy="48" r="21"/><path d="M48 36v13l8.5 5.5"/>',
    'revoked' => '<path d="M34 34l28 28M62 34L34 62"/>',
    'not_found' => '<path d="M38.5 38a9.5 9.5 0 1 1 13.3 8.7c-2.4 1.05-3.8 3.4-3.8 6v1.8"/><path d="M48 64.5v.01"/>',
][$status];
?>
<section class="pub-result pub-result-<?= e($status) ?>" aria-labelledby="result-word">
    <div class="pub-answer">
        <div class="pub-answer-inner">
            <p class="pub-result-kicker"><?= icon('qr') ?>Certificate check</p>

            <div class="pub-answer-head" role="status">
                <svg class="pub-answer-glyph" viewBox="0 0 96 96" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
                    <circle class="pub-answer-disc" cx="48" cy="48" r="48"/><g class="pub-answer-mark"><?= $mark ?></g>
                </svg>
                <h1 class="pub-answer-word" id="result-word"><?= e($word) ?></h1>
                <p class="pub-answer-text"><?= e($message) ?></p>
            </div>

            <?php if ($result['reference'] !== null): ?>
                <p class="pub-answer-ref"><span>Certificate reference</span><span class="ref"><?= e($result['reference']) ?></span></p>
                <dl class="pub-answer-dates">
                    <div><dt>Issued</dt><dd><?= e(format_date($result['issued_at'])) ?></dd></div>
                    <div><dt><?= e($expiryLabel) ?></dt><dd><?= e(format_date($result['expires_at'])) ?></dd></div>
                    <div><dt>Checked</dt><dd><?= e(format_date($result['checked_at'], true)) ?></dd></div>
                </dl>
            <?php else: ?>
                <p class="pub-answer-checked"><?= icon('clock', 'icon-sm') ?>Checked <?= e(format_date($result['checked_at'], true)) ?></p>
                <form class="pub-answer-retry" method="get" action="<?= e(url('/verify')) ?>" novalidate>
                    <label for="code">Try the link or code again</label>
                    <div class="pub-answer-retry-row">
                        <input id="code" name="code" type="text" required maxlength="300" autocomplete="off" spellcheck="false"
                               placeholder="Verification link or code">
                        <button type="submit" class="btn btn-primary">Check <?= icon('arrow-right') ?></button>
                    </div>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if (($result['chain'] ?? null) !== null): ?>
        <?php $proof = $result['chain']; require __DIR__ . '/_chain-proof.php'; ?>
    <?php endif; ?>

    <div class="pub-result-foot">
        <p class="pub-result-note"><?= icon('eye-off') ?><span>The status is read live from the POTVMS register, so a revoked or expired certificate shows as such even if the paper copy looks intact. This page never shows the holder’s name, address or ID number.</span></p>
        <?php if ($status !== 'not_found'): ?>
            <div class="pub-actions pub-result-actions">
                <a class="btn btn-primary btn-large" href="<?= e(url('/verify')) ?>"><?= icon('qr') ?>Check another certificate</a>
            </div>
        <?php endif; ?>
    </div>
</section>
