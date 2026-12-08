<?php
/**
 * The landlord's side of the on-chain handshake (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §5.3, §12; TC29),
 * included by landlord/tenancies/show.php while the chain layer is on: propose the sent invitation to the
 * tenant's wallet (or say honestly what it waits for), then follow the tenant's confirmation; withdraw, end
 * (with a reason code) and re-commit a renewal on chain. Each step is signed with the landlord's own wallet
 * (partials/chain-action.php); MySQL changes only once the chain has confirmed it.
 *
 * @var array<string, mixed> $tenancy
 * @var array<string, mixed> $onChain TenancyChainService::landlordPanel()
 */

use App\Services\TenancyChainService;

$facts = $onChain['facts'];
$pins = $onChain['pins'];
$offer = $onChain['offer'];
$status = (string) $tenancy['status'];
$stage = (string) $facts['stage'];
$chainAction = $onChain['action'];
$short = static fn (?string $hex, int $head = 8, int $tail = 6): string => $hex === null ? '—' : substr($hex, 0, $head) . '…' . substr($hex, -$tail);
$block = static fn (?array $anchor): string => ($anchor['block_number'] ?? null) !== null ? 'Block ' . number_format((int) $anchor['block_number']) : 'On chain';
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$fieldError = static fn (string $field): string => error($field) !== null ? '<span class="error-text">' . e(error($field)) . '</span>' : '';
$today = date('Y-m-d');
$tenantName = $tenancy['invited_unregistered'] ? 'Invited by national ID' : (string) $tenancy['tenant_name'];
$proposing = $facts['in_flight']['propose_tenancy'] ?? null;
$confirming = $facts['in_flight']['confirm_tenancy'] ?? null;
$confirmed = $facts['confirmation'] !== null;

[$title, $badge, $tone] = match (true) {
    $stage === 'ended' => ['This tenancy has ended on chain.', 'Ended on chain', 'muted'],
    $stage === 'rejected' => ['The proposal was closed on chain.', 'Closed on chain', 'muted'],
    $stage === 'active' && $facts['imported'] => ['On chain as an imported record (pre-chain).', 'Imported', 'info'],
    $stage === 'active' => ['Attested on chain by you and by the tenant.', 'Two-party attested', 'success'],
    $stage === 'proposed' && ($confirming['tx_hash'] ?? null) !== null => ['The tenant has signed; the chain is confirming it.', 'Tenant signing', 'warning'],
    $stage === 'proposed' => ['Proposed on chain. Waiting for the tenant\'s own signature.', 'Awaiting the tenant', 'warning'],
    ($proposing['tx_hash'] ?? null) !== null => ['Your proposal is on its way to the chain.', 'Proposing', 'warning'],
    $status !== 'awaiting_tenant_confirmation' => ['This tenancy is not on chain.', 'Not on chain', 'muted'],
    $onChain['propose_blocker'] !== null => ['Not on chain yet: the proposal is waiting.', 'Waiting', 'warning'],
    default => ['Propose this tenancy on chain.', 'Ready to propose', 'info'],
};
$preChain = $stage === 'none' && $status !== 'awaiting_tenant_confirmation';
?>
<section class="chain-att span-12" aria-labelledby="ll-chain-title">
    <div class="chain-att-head">
        <span class="chain-att-seal"><?= icon('nodes') ?></span>
        <div class="chain-att-copy">
            <p class="chain-att-kicker"><?= $facts['imported'] ? 'Imported record (pre-chain)' : 'Two-party attestation on chain' ?></p>
            <h2 class="chain-att-title" id="ll-chain-title"><?= e($title) ?></h2>
            <p class="chain-att-lead">
                <?php if ($preChain): ?>
                    It was recorded before the blockchain layer. POTVMS keeps it, and its lifecycle, as before.
                <?php else: ?>
                    Your wallet proposes the tenancy to the tenant's wallet; it is a residence record only once the tenant confirms it with
                    their own. Neither of you can create it alone, and POTVMS records it only after the chain has confirmed both.
                <?php endif; ?>
            </p>
        </div>
        <span class="badge badge-<?= e($tone) ?>"><?= e($badge) ?></span>
    </div>

    <?php if (!$preChain && !$facts['imported']): ?>
        <ol class="chain-shake" aria-label="Who signs, in order">
            <li class="chain-party <?= $facts['proposal'] !== null ? 'is-done' : 'is-current' . (($proposing['tx_hash'] ?? null) !== null ? ' is-busy' : '') ?>"<?= $facts['proposal'] === null ? ' aria-current="step"' : '' ?>>
                <span class="chain-party-dot"><?= icon($facts['proposal'] !== null ? 'check' : 'building') ?></span>
                <span class="chain-party-role"><?= $facts['proposal'] !== null ? 'You proposed' : 'You propose' ?></span>
                <span class="chain-party-name"><?= e($tenancy['landlord_institution_name']) ?></span>
                <span class="chain-party-note"><?= $facts['proposal'] !== null ? e($block($facts['proposal'])) . ' · ' . e($short($facts['proposal']['signer'], 6, 4)) : e($short($onChain['wallet']['address'], 6, 4)) ?></span>
            </li>
            <?php $tenantState = $stage === 'rejected' ? 'is-ended' : ($confirmed ? 'is-done' : ($stage === 'proposed' ? 'is-current' . (($confirming['tx_hash'] ?? null) !== null ? ' is-busy' : '') : '')); ?>
            <li class="chain-party <?= e($tenantState) ?>"<?= str_contains($tenantState, 'is-current') ? ' aria-current="step"' : '' ?>>
                <span class="chain-party-dot"><?= icon($confirmed ? 'check' : ($stage === 'rejected' ? 'x' : 'user')) ?></span>
                <span class="chain-party-role"><?= $confirmed ? 'Tenant confirmed' : ($stage === 'rejected' ? 'Closed' : 'Tenant confirms') ?></span>
                <span class="chain-party-name"><?= e($tenantName) ?></span>
                <span class="chain-party-note">
                    <?php if ($confirmed): ?>
                        <?= e($block($facts['confirmation'])) ?>
                    <?php elseif ($stage === 'rejected'): ?>
                        <?= e($block($facts['rejection'])) ?>
                    <?php else: ?>
                        <?= e(match ($onChain['tenant_wallet']['state']) {
                            'ready' => 'Wallet linked, tenant role on chain',
                            'unbound' => 'No wallet linked yet',
                            default => 'Wallet linked, role not on chain yet',
                        }) ?>
                    <?php endif; ?>
                </span>
            </li>
            <li class="chain-party <?= $stage === 'active' && $status !== 'awaiting_tenant_confirmation' ? 'is-done' : ($stage === 'ended' ? 'is-ended' : '') ?>">
                <span class="chain-party-dot"><?= icon($stage === 'ended' ? 'logout' : 'home-check') ?></span>
                <span class="chain-party-role">Outcome</span>
                <span class="chain-party-name"><?= $stage === 'ended' ? 'Ended' : 'Residence record' ?></span>
                <span class="chain-party-note"><?= $stage === 'ended' ? e($block($facts['end'])) : ($stage === 'active' ? 'Active' : 'After both signatures') ?></span>
            </li>
        </ol>
    <?php endif; ?>

    <?php $hasSide = $chainAction !== null || in_array(true, $offer, true) || ($status === 'awaiting_tenant_confirmation' && $stage === 'none') || $facts['sent'] !== []; ?>
    <div class="chain-att-body<?= $hasSide ? '' : ' is-single' ?>">
        <div class="chain-att-main">
            <?php if ($pins !== null || $facts['commit'] !== null): ?>
                <dl class="chain-pins">
                    <?php if ($pins !== null): ?>
                        <div class="is-lead"><dt>Proposal digest (what the tenant confirms)</dt><dd class="chain-hash"><?= e($pins['digest'] ?? '—') ?></dd></div>
                    <?php endif; ?>
                    <div class="is-lead"><dt>Content commitment on chain</dt><dd class="chain-hash"><?= e($facts['commit']['content_hash'] ?? $pins['content_hash'] ?? '—') ?></dd></div>
                    <div><dt>Tenancy key</dt><dd class="chain-hash" title="<?= e($facts['key']) ?>"><?= e($short($facts['key'], 12, 8)) ?></dd></div>
                    <?php if ($pins !== null): ?>
                        <div><dt>Space key</dt><dd class="chain-hash" title="<?= e($pins['space_key']) ?>"><?= e($short($pins['space_key'], 12, 8)) ?></dd></div>
                        <div><dt>Term on chain</dt><dd><?= e(format_date($pins['start_date'])) ?> – <?= $pins['end_date'] !== null ? e(format_date($pins['end_date'])) : 'open-ended' ?></dd></div>
                        <div><dt>Proposal transaction</dt><dd class="chain-hash" title="<?= e((string) $pins['proposed_tx']) ?>"><?= e($short($pins['proposed_tx'], 10, 6)) ?></dd></div>
                    <?php endif; ?>
                    <?php if (($facts['end']['args']['reasonCode'] ?? null) !== null): ?>
                        <div><dt>End reason code</dt><dd><?= e(TenancyChainService::END_CODE_LABELS[(int) $facts['end']['args']['reasonCode']] ?? 'Code ' . $facts['end']['args']['reasonCode']) ?></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ($facts['matches'] === false && $stage === 'active'): ?>
                    <p class="chain-message mt-1"><?= icon('info') ?><span>POTVMS holds a newer version of this tenancy than the chain (a renewal saved since). Re-commit it so the chain holds the new end date too.</span></p>
                <?php elseif ($facts['matches'] === false): ?>
                    <p class="chain-message is-bad mt-1"><?= icon('alert-triangle') ?><span>This tenancy no longer hashes to what is on chain, so the tenant's confirmation would be refused.</span></p>
                <?php endif; ?>
            <?php elseif ($preChain): ?>
                <p class="chain-att-note mb-0">The lifecycle actions below work as they always have for a tenancy that is not on chain.</p>
            <?php else: ?>
                <p class="chain-att-note">Once the invitation is sent, your wallet proposes it: the property key, the space (the unit or the whole property), the tenant's wallet, a salted commitment to the tenancy record and the dates. No name, address or identity number goes on chain.</p>
            <?php endif; ?>
        </div>

        <?php if ($hasSide): ?>
            <div class="chain-att-side">
                <?php if ($chainAction !== null): ?>
                    <?php require __DIR__ . '/../../partials/chain-action.php'; ?>
                <?php elseif ($offer['propose']): ?>
                    <div class="chain-offer">
                        <?php if ($onChain['propose_blocker'] !== null): ?>
                            <p class="chain-offer-title">Waiting</p>
                            <p class="chain-message"><?= icon('clock') ?><span><?= e($onChain['propose_blocker']) ?></span></p>
                            <?php if ($onChain['property']['stage'] !== 'endorsed' && $onChain['tenant_wallet']['state'] === 'ready'): ?>
                                <a class="section-link" href="<?= e(url('/landlord/properties/' . $onChain['property']['id'])) ?>">Open the property's chain status <?= icon('arrow-right') ?></a>
                            <?php endif; ?>
                        <?php elseif ($onChain['wallet']['state'] !== 'ready'): ?>
                            <p class="chain-offer-title">Link your wallet</p>
                            <p class="chain-message"><?= icon('info') ?><span><?= $onChain['wallet']['state'] === 'unbound'
                                ? 'The proposal is signed with your own wallet. Link one to your account first.'
                                : 'Your wallet is linked; its landlord role is being granted on chain. Try again shortly.' ?></span></p>
                            <a class="btn" href="<?= e(url('/account/wallet')) ?>"><?= icon('link') ?>Wallet</a>
                        <?php else: ?>
                            <p class="chain-offer-title">Ready to propose</p>
                            <p>Your wallet names the tenant's wallet and pins the terms; the tenant then confirms with theirs.</p>
                            <form method="post" action="<?= e(url($onChain['urls']['propose'])) ?>" class="chain-offer-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-primary"><?= icon('key') ?>Propose on chain</button>
                            </form>
                            <p class="chain-fine">MetaMask shows the exact transaction before you sign it.</p>
                        <?php endif; ?>
                    </div>
                <?php elseif ($offer['withdraw']): ?>
                    <form method="post" action="<?= e(url($onChain['urls']['withdraw'])) ?>" class="chain-offer" data-confirm="Withdraw this proposal on chain? This cannot be undone.">
                        <?= csrf_field() ?>
                        <p class="chain-offer-title">Withdraw the proposal</p>
                        <div class="<?= e($fieldClass('withdraw_reason')) ?>">
                            <label for="chain_withdraw_reason">Reason <span class="req" aria-hidden="true">*</span></label>
                            <input id="chain_withdraw_reason" name="withdraw_reason" type="text" required minlength="5" maxlength="200" value="<?= e(old('withdraw_reason')) ?>" aria-describedby="chain_withdraw_hint">
                            <span class="hint" id="chain_withdraw_hint">Stays in POTVMS; the chain records only the withdrawal.</span>
                            <?= $fieldError('withdraw_reason') ?>
                        </div>
                        <button type="submit" class="btn btn-danger">Withdraw on chain</button>
                    </form>
                <?php elseif ($offer['end'] || $offer['recommit']): ?>
                    <?php if ($offer['recommit']): ?>
                        <div class="chain-offer">
                            <p class="chain-offer-title">Re-commit the renewal</p>
                            <p>The renewal is saved in POTVMS. Sign the new commitment so the chain holds the new end date too.</p>
                            <form method="post" action="<?= e(url($onChain['urls']['recommit'])) ?>" class="chain-offer-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-primary"><?= icon('refresh') ?>Re-commit on chain</button>
                            </form>
                        </div>
                    <?php endif; ?>
                    <?php if ($offer['end']): ?>
                        <form method="post" action="<?= e(url($onChain['urls']['end'])) ?>" class="chain-offer chain-endform" data-confirm="End this tenancy on chain? Once the chain confirms it, the tenancy ends and every certificate based on it is revoked.">
                            <?= csrf_field() ?>
                            <p class="chain-offer-title">End the tenancy on chain</p>
                            <fieldset class="chain-codes">
                                <legend>Reason (the code goes on chain)</legend>
                                <?php foreach ($onChain['end_codes'] as $i => $code): ?>
                                    <label class="checkbox"><input type="radio" name="end_code" value="<?= e($code) ?>"<?= (string) old('end_code', (string) $onChain['end_codes'][0]) === (string) $code ? ' checked' : '' ?>> <?= e(TenancyChainService::END_CODE_LABELS[$code]) ?></label>
                                <?php endforeach; ?>
                            </fieldset>
                            <div class="<?= e($fieldClass('end_moved_out_on')) ?>">
                                <label for="end_moved_out_on">Move-out date</label>
                                <input id="end_moved_out_on" name="end_moved_out_on" type="date" max="<?= e($today) ?>" value="<?= e(old('end_moved_out_on', $today)) ?>" aria-describedby="end_moved_out_hint">
                                <span class="hint" id="end_moved_out_hint">Required unless the tenancy is terminated early.</span>
                                <?= $fieldError('end_moved_out_on') ?>
                            </div>
                            <div class="<?= e($fieldClass('end_reason')) ?>">
                                <label for="end_reason">Explanation</label>
                                <textarea id="end_reason" name="end_reason" maxlength="200" aria-describedby="end_reason_hint"><?= e(old('end_reason')) ?></textarea>
                                <span class="hint" id="end_reason_hint">Required for an early termination or a dispute. Stays in POTVMS.</span>
                                <?= $fieldError('end_reason') ?>
                            </div>
                            <button type="submit" class="btn btn-danger">End on chain</button>
                        </form>
                    <?php endif; ?>
                <?php else: ?>
                    <p class="chain-message"><?= icon('clock') ?><span>A step on this tenancy is on its way to the chain. This page shows the result once it is confirmed.</span></p>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
</section>
