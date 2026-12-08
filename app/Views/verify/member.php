<?php
/**
 * Public: the result of an individual (member) proof of residence check (TC85), in the same full-width
 * answer stage as the certificate and household checks (verify/result.php, verify/household.php,
 * public.css .pub-result-*). Valid (green, a check), expired (gold, a clock), revoked (red, a cross) or
 * not found (neutral, a question mark).
 *
 * Status, references, dates and the relationship TYPE only: never a name, an address or an identity
 * number. The name is on the PDF the person chose to present.
 *
 * @var array{status: string, reference: string|null, household_reference: string|null, relationship: string|null,
 *     issued_at: string|null, valid_to: string|null, ends_on: string|null, checked_at: string} $result
 */
$status = in_array($result['status'], ['valid', 'expired', 'revoked'], true) ? $result['status'] : 'not_found';
[$word, $message, $endLabel] = [
    'valid' => ['Valid', 'This individual proof of residence is genuine and currently valid.', 'Valid until'],
    'expired' => ['Expired', 'This individual proof of residence was genuine but is no longer valid: it has expired, or the household\'s tenancy has ended. A new one must be generated.', 'Expired on'],
    'revoked' => ['Revoked', 'This individual proof of residence has been revoked: the person is no longer registered as a member of the household. It is not valid.', 'Revoked on'],
    'not_found' => ['Not found', 'No individual proof of residence matches this code. A proof that cannot be found here is not genuine.', ''],
][$status];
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
            <p class="pub-result-kicker"><?= icon('user-check') ?>Individual proof of residence check</p>

            <div class="pub-answer-head" role="status">
                <svg class="pub-answer-glyph" viewBox="0 0 96 96" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
                    <circle class="pub-answer-disc" cx="48" cy="48" r="48"/><g class="pub-answer-mark"><?= $mark ?></g>
                </svg>
                <h1 class="pub-answer-word" id="result-word"><?= e($word) ?></h1>
                <p class="pub-answer-text"><?= e($message) ?></p>
            </div>

            <?php if ($result['reference'] !== null): ?>
                <p class="pub-answer-ref"><span>Proof reference</span><span class="ref"><?= e($result['reference']) ?></span></p>
                <dl class="pub-answer-dates">
                    <div><dt>Issued</dt><dd><?= e(format_date($result['issued_at'])) ?></dd></div>
                    <div><dt><?= e($endLabel) ?></dt><dd><?= e(format_date($result['ends_on'])) ?></dd></div>
                    <div><dt>Relationship</dt><dd><?= e($result['relationship'] ?? '—') ?></dd></div>
                </dl>
                <p class="pub-answer-checked"><?= icon('home', 'icon-sm') ?>Household <span class="ref"><?= e($result['household_reference']) ?></span> · checked <?= e(format_date($result['checked_at'], true)) ?></p>
            <?php else: ?>
                <p class="pub-answer-checked"><?= icon('clock', 'icon-sm') ?>Checked <?= e(format_date($result['checked_at'], true)) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <div class="pub-result-foot">
        <p class="pub-result-note"><?= icon('eye-off') ?><span>The status is read live from the POTVMS register. This page never shows the person's name, the address or any identity number: compare the name on the document with the identity document of the person presenting it. The relationship is the person's relationship to the head of household.</span></p>
    </div>
</section>
