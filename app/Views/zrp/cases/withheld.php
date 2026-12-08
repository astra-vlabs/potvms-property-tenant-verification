<?php
/**
 * The officer's case, withheld because the chain did not confirm the grant (docs/CHAIN-ZRP.md; ZrpChainGate).
 * Status 403, and no case data at all: only the officer's own request facts, what POTVMS asked the chain, the
 * honest reason, and why investigative access fails closed while certificates do not.
 *
 * @var array<string, mixed> $request presented request (the officer's own)
 * @var string $reason not_on_chain | pending | denied | revoked | expired | paused | officer_inactive | scope | inactive | unreachable
 *                     | record_changed | subjects_unpinned (the chain says active, but not for the request POTVMS holds now)
 * @var string $message
 * @var string $record_key
 * @var int $required_scope
 * @var list<array{bit: int, on: bool, scope: string}> $scope_bits
 * @var string $checked_at
 */
$unreachable = $reason === 'unreachable';
// The chain said yes, but its commitment does not cover the request POTVMS holds now (CHAIN-ARCHITECTURE.md §18).
$notThisRequest = in_array($reason, ['record_changed', 'subjects_unpinned'], true);
$answer = match (true) {
    $unreachable => 'No answer',
    $notThisRequest => 'true, for another request',
    default => 'false: not active',
};
?>
<div class="page-header">
    <div>
        <h1>Case data withheld</h1>
        <p class="muted">Checked against the blockchain at <?= e(format_date($checked_at, true)) ?>. This refusal has been recorded in the audit log.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/cases')) ?>">Active cases</a>
    </div>
</div>

<section class="focus-panel zrp-withheld<?= $unreachable ? ' is-unreachable' : '' ?>" aria-labelledby="withheld-title">
    <div class="focus-copy">
        <p class="eyebrow eyebrow-plain">Investigative access · <?= e($request['reference']) ?></p>
        <h2 class="focus-title" id="withheld-title"><?= e(match (true) {
            $unreachable => 'The blockchain could not be reached.',
            $notThisRequest => 'The chain\'s grant does not cover this request as it stands.',
            default => 'The blockchain did not confirm this grant.',
        }) ?></h2>
        <p class="focus-lead"><?= e($message) ?></p>
        <div class="actions">
            <?php if ($unreachable): ?>
                <a class="btn btn-primary" href="<?= e(url('/zrp/cases/' . $request['id'])) ?>"><?= icon('refresh') ?>Check again</a>
                <a class="btn" href="<?= e(url('/zrp/requests/' . $request['id'])) ?>">Request details</a>
            <?php else: ?>
                <a class="btn btn-primary" href="<?= e(url('/zrp/requests/' . $request['id'])) ?>">Request details <?= icon('arrow-right') ?></a>
            <?php endif; ?>
        </div>
    </div>
    <div class="focus-media"><?= illustration($unreachable ? 'feature-encryption' : 'feature-privacy') ?></div>
</section>

<div class="dash">
    <section class="card span-7 zrp-withheld-call" aria-labelledby="withheld-call-title">
        <div class="section-head">
            <div>
                <h2 id="withheld-call-title">What POTVMS asked the chain</h2>
                <p class="muted">A free read of the InvestigativeAccess contract, made before any case data is shown. POTVMS records this grant as <?= e(label($request['status'])) ?>; the chain has the last word.</p>
            </div>
        </div>
        <dl class="record-facts zrp-chain-facts">
            <div class="record-fact-wide"><dt>Call</dt><dd class="zrp-chain-call">InvestigativeAccess.<wbr>isAccessActive(key, requiredScope)</dd></div>
            <div class="record-fact-wide"><dt>Request key</dt><dd class="chain-hash"><?= e($record_key === '' ? '—' : $record_key) ?></dd></div>
            <div>
                <dt>Scope asked for</dt>
                <dd>
                    <?php $maskBits = $scope_bits; require __DIR__ . '/../partials/chain_mask.php'; ?>
                    <span class="zrp-chain-note" aria-hidden="true"><?= e(ucfirst(implode(', ', $maskWords))) ?></span>
                </dd>
            </div>
            <div><dt>Answer</dt><dd><span class="badge badge-<?= $unreachable ? 'warning' : 'danger' ?>"><?= e($answer) ?></span></dd></div>
            <div><dt>Access ends in POTVMS</dt><dd><?= e(format_date($request['expires_at'], true)) ?></dd></div>
        </dl>
    </section>
    <section class="card span-5 zrp-withheld-why" aria-labelledby="withheld-why-title">
        <h2 id="withheld-why-title">Why this fails closed</h2>
        <p>Investigative access needs both POTVMS and the chain to say yes. Either one saying no, or the chain not answering, is enough to withhold the data.</p>
        <p>Certificates work the other way: when the chain cannot be reached, a verifier still gets POTVMS's own answer, because a check only says yes or no about a document its holder chose to show, and refusing to answer would hurt the tenant it serves.</p>
        <p class="mb-0">Releasing investigative data discloses a person's identity and address without their knowledge. A wrong release cannot be taken back; a withheld one is only a delay.</p>
    </section>
</div>
