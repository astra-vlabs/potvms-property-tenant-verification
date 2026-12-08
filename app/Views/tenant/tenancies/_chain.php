<?php
/**
 * The tenant's side of the on-chain handshake (chain-tenancy; docs/CHAIN-ARCHITECTURE.md §5.3, §12 F1; TC29),
 * included by tenant/tenancies/show.php while the chain layer is on. The moment that matters: the landlord has
 * proposed the tenancy on chain and only the tenant's own wallet can make it a residence record. The panel says
 * what the tenant attests, the exact values the signature pins, and carries the step with its lifecycle
 * indicator (partials/chain-action.php). MySQL changes only once the chain has confirmed it.
 *
 * @var array<string, mixed> $tenancy
 * @var bool $identityPending
 * @var array<string, mixed> $onChain TenancyChainService::tenantPanel()
 */

use App\Services\Chain\ReasonCodes;
use App\Services\Dashboards\LandlordPropertyName;
use App\Services\TenancyChainService;

$facts = $onChain['facts'];
$pins = $onChain['pins'];
$wallet = $onChain['wallet'];
$status = (string) $tenancy['status'];
$stage = (string) $facts['stage'];
$chainAction = $onChain['action'];
$short = static fn (?string $hex, int $head = 8, int $tail = 6): string => $hex === null ? '—' : substr($hex, 0, $head) . '…' . substr($hex, -$tail);
$block = static fn (?array $anchor): string => ($anchor['block_number'] ?? null) !== null ? 'block ' . number_format((int) $anchor['block_number']) : 'on chain';
$landlord = (string) $tenancy['landlord_institution_name'];
$fieldClass = static fn (string $field): string => 'field' . (error($field) !== null ? ' has-error' : '');
$fieldError = static fn (string $field): string => error($field) !== null ? '<span class="error-text">' . e(error($field)) . '</span>' : '';
$today = date('Y-m-d');
$confirming = $facts['in_flight']['confirm_tenancy'] ?? null;
$confirmed = $facts['confirmation'] !== null;
$isMoment = $status === 'awaiting_tenant_confirmation' && in_array($stage, ['proposed', 'active'], true);
?>
<?php if ($status === 'awaiting_tenant_confirmation' && $stage === 'none'): ?>
    <?php // Not proposed on chain yet: say what the tenant can do meanwhile (link a wallet), honestly. ?>
    <section class="chain-att span-12" aria-labelledby="tn-chain-title">
        <div class="chain-att-head">
            <span class="chain-att-seal"><?= icon('nodes') ?></span>
            <div class="chain-att-copy">
                <p class="chain-att-kicker">Two-party attestation</p>
                <h2 class="chain-att-title" id="tn-chain-title">
                    <?= match ($wallet['state']) {
                        'unbound' => 'Link your wallet so you can confirm this tenancy on chain.',
                        'ready' => 'Waiting for your landlord to propose this tenancy on chain.',
                        default => 'Your wallet is linked; its tenant role is not on chain yet.',
                    } ?>
                </h2>
                <p class="chain-att-lead">
                    A tenancy becomes your residence record only when you confirm it on chain with your own wallet, after your landlord
                    has proposed it to that wallet. Neither of you can create it alone.
                </p>
            </div>
            <span class="badge badge-warning">Not on chain yet</span>
        </div>
        <ol class="chain-shake" aria-label="Who signs, in order">
            <li class="chain-party<?= $wallet['state'] === 'ready' ? ' is-current' : '' ?>"<?= $wallet['state'] === 'ready' ? ' aria-current="step"' : '' ?>>
                <span class="chain-party-dot"><?= icon('building') ?></span>
                <span class="chain-party-role">Landlord proposes</span>
                <span class="chain-party-name"><?= e($landlord) ?></span>
                <span class="chain-party-note">Names your wallet in the proposal</span>
            </li>
            <li class="chain-party<?= $wallet['state'] !== 'ready' ? ' is-current' : '' ?>"<?= $wallet['state'] !== 'ready' ? ' aria-current="step"' : '' ?>>
                <span class="chain-party-dot"><?= icon('user') ?></span>
                <span class="chain-party-role">You confirm</span>
                <span class="chain-party-name">Your wallet</span>
                <span class="chain-party-note"><?= $wallet['address'] !== null ? e($short($wallet['address'], 6, 4)) : 'Not linked yet' ?></span>
            </li>
            <li class="chain-party">
                <span class="chain-party-dot"><?= icon('home-check') ?></span>
                <span class="chain-party-role">Outcome</span>
                <span class="chain-party-name">Residence record</span>
                <span class="chain-party-note">Active in POTVMS once the chain confirms</span>
            </li>
        </ol>
        <div class="chain-att-body is-single">
            <div class="chain-att-main">
                <?php if ($wallet['state'] === 'unbound'): ?>
                    <p class="chain-att-note">Your landlord cannot propose the tenancy until you have linked a wallet: the proposal names it, and only that wallet can confirm. Linking costs nothing and sends no transaction.</p>
                    <div class="actions"><a class="btn btn-primary" href="<?= e(url('/account/wallet')) ?>"><?= icon('link') ?>Link a wallet</a></div>
                <?php elseif ($wallet['state'] !== 'ready'): ?>
                    <p class="chain-message"><?= icon('clock') ?><span><?= $identityPending
                        ? 'Your tenant role is granted on chain once an administrator has checked your identity.'
                        : 'Your tenant role is being granted on chain. This usually takes a minute.' ?></span></p>
                <?php else: ?>
                    <p class="chain-message"><?= icon('clock') ?><span><?= e($landlord) ?> has not proposed this tenancy on chain yet. When they do, you confirm it here with your wallet <span class="chain-code"><?= e($short($wallet['address'], 6, 4)) ?></span>.</span></p>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php elseif ($isMoment): ?>
    <?php // THE moment (TC29): the tenant's own signature makes the residence record. ?>
    <section class="chain-att is-moment span-12" aria-labelledby="tn-chain-title">
        <div class="chain-att-head">
            <span class="chain-att-seal"><?= icon('key') ?></span>
            <div class="chain-att-copy">
                <p class="chain-att-kicker">Your attestation · the second of two signatures</p>
                <h2 class="chain-att-title" id="tn-chain-title">
                    <?= $confirmed ? 'You confirmed this tenancy on chain.' : 'Confirm this tenancy with your own wallet.' ?>
                </h2>
                <p class="chain-att-lead">
                    <?= e($landlord) ?> proposed it on chain. It becomes your residence record only when your wallet signs: nobody can do
                    it for you, not your landlord and not POTVMS. Sign only if you live, or will live, at this address.
                </p>
            </div>
            <?php if ($confirmed): ?>
                <span class="badge badge-success badge-lg">Confirmed on chain</span>
            <?php elseif (($confirming['tx_hash'] ?? null) !== null): ?>
                <span class="badge badge-warning badge-lg">Waiting for the chain</span>
            <?php else: ?>
                <span class="badge badge-warning badge-lg">Awaiting your signature</span>
            <?php endif; ?>
        </div>
        <ol class="chain-shake" aria-label="Who signs, in order">
            <li class="chain-party is-done">
                <span class="chain-party-dot"><?= icon('check') ?></span>
                <span class="chain-party-role">Landlord proposed</span>
                <span class="chain-party-name"><?= e($landlord) ?></span>
                <span class="chain-party-note"><?= e(ucfirst($block($facts['proposal']))) ?> · <?= e($short($pins['landlord'] ?? null, 6, 4)) ?></span>
            </li>
            <li class="chain-party <?= $confirmed ? 'is-done' : 'is-current' . (($confirming['tx_hash'] ?? null) !== null ? ' is-busy' : '') ?>"<?= $confirmed ? '' : ' aria-current="step"' ?>>
                <span class="chain-party-dot"><?= icon($confirmed ? 'check' : 'key') ?></span>
                <span class="chain-party-role"><?= $confirmed ? 'You confirmed' : 'You confirm' ?></span>
                <span class="chain-party-name">Your wallet</span>
                <span class="chain-party-note"><?= $confirmed ? e(ucfirst($block($facts['confirmation']))) . ' · ' : '' ?><?= e($short($wallet['address'], 6, 4)) ?></span>
            </li>
            <li class="chain-party<?= $status === 'active' ? ' is-done' : '' ?>">
                <span class="chain-party-dot"><?= icon('home-check') ?></span>
                <span class="chain-party-role">Outcome</span>
                <span class="chain-party-name">Residence record</span>
                <span class="chain-party-note"><?= $status === 'active' ? 'Active in POTVMS' : 'Active once the chain confirms your signature' ?></span>
            </li>
        </ol>
        <div class="chain-att-body">
            <div class="chain-att-main">
                <h3 class="chain-att-subtitle">What you attest</h3>
                <dl class="record-facts chain-terms">
                    <div class="record-fact-wide">
                        <dt>Address</dt>
                        <dd><?= e(LandlordPropertyName::display($tenancy['stand_number'])) ?> · <?= e($tenancy['address']) ?>, <?= e($tenancy['city']) ?></dd>
                    </div>
                    <div><dt>Unit</dt><dd><?= $tenancy['unit_label'] !== null ? e($tenancy['unit_label']) : 'Whole property' ?></dd></div>
                    <div><dt>Landlord</dt><dd><?= e($landlord) ?></dd></div>
                    <div><dt>From</dt><dd><?= e(format_date($tenancy['start_date'])) ?></dd></div>
                    <div><dt>Until</dt><dd><?= $tenancy['end_date'] !== null ? e(format_date($tenancy['end_date'])) : 'Open-ended' ?></dd></div>
                </dl>

                <?php if ($pins !== null): ?>
                    <h3 class="chain-att-subtitle">What your signature pins on chain</h3>
                    <p class="chain-att-note">
                        POTVMS computed these from its own record of this tenancy. Your wallet signs exactly them; if anything changed since
                        the proposal, the contract refuses the confirmation instead of attesting something you were not shown. None of them
                        reveals your name or the address.
                    </p>
                    <dl class="chain-pins">
                        <div class="is-lead"><dt>Proposal digest</dt><dd class="chain-hash"><?= e($pins['digest'] ?? '—') ?></dd></div>
                        <div class="is-lead"><dt>Content commitment (salted hash of the tenancy record)</dt><dd class="chain-hash"><?= e($pins['content_hash'] ?? '—') ?></dd></div>
                        <div><dt>Tenancy key</dt><dd class="chain-hash" title="<?= e($pins['tenancy_key']) ?>"><?= e($short($pins['tenancy_key'], 12, 8)) ?></dd></div>
                        <div><dt>Space key</dt><dd class="chain-hash" title="<?= e($pins['space_key']) ?>"><?= e($short($pins['space_key'], 12, 8)) ?></dd></div>
                        <div><dt>Landlord's wallet</dt><dd class="chain-hash" title="<?= e((string) $pins['landlord']) ?>"><?= e($short($pins['landlord'], 10, 6)) ?></dd></div>
                        <div><dt>Your wallet</dt><dd class="chain-hash" title="<?= e((string) $wallet['address']) ?>"><?= e($short($wallet['address'], 10, 6)) ?></dd></div>
                        <div><dt>First day on chain</dt><dd><?= e(format_date($pins['start_date'])) ?> <span class="muted">00:00 Africa/Harare</span></dd></div>
                        <div><dt>Last day on chain</dt><dd><?= $pins['end_date'] !== null ? e(format_date($pins['end_date'])) : 'Open-ended' ?></dd></div>
                    </dl>
                    <?php if ($pins['matches'] === false): ?>
                        <p class="chain-message is-bad mt-1"><?= icon('alert-triangle') ?><span>This tenancy no longer matches what was proposed on chain, so it cannot be confirmed. Ask your landlord to check it.</span></p>
                    <?php endif; ?>
                <?php endif; ?>
            </div>
            <div class="chain-att-side">
                <?php if ($chainAction !== null): ?>
                    <?php require __DIR__ . '/../../partials/chain-action.php'; ?>
                <?php elseif ($onChain['offer']['confirm']): ?>
                    <div class="chain-offer">
                        <p class="chain-offer-title">Ready when you are</p>
                        <p>Prepare the confirmation, then sign it in MetaMask with the wallet ending <span class="chain-code"><?= e(substr((string) $wallet['address'], -4)) ?></span>. MetaMask shows the exact transaction before you sign.</p>
                        <?php if ($wallet['state'] !== 'ready'): ?>
                            <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span><?= $wallet['state'] === 'unbound'
                                ? 'Link your wallet first: the proposal names it, and only it can confirm.'
                                : 'Your wallet does not hold the tenant role on chain right now, so it cannot confirm.' ?></span></p>
                        <?php else: ?>
                            <form method="post" action="<?= e(url($onChain['urls']['confirm'])) ?>" class="chain-offer-form">
                                <?= csrf_field() ?>
                                <button type="submit" class="btn btn-primary"><?= icon('key') ?>Confirm on chain</button>
                            </form>
                        <?php endif; ?>
                        <p class="chain-fine">A development chain: no real fee. The tenancy stays awaiting your confirmation until the chain has confirmed your transaction.</p>
                    </div>
                    <?php if ($onChain['offer']['reject']): ?>
                        <form method="post" action="<?= e(url($onChain['urls']['reject'])) ?>" class="chain-offer" data-confirm="Decline this tenancy on chain? This cannot be undone.">
                            <?= csrf_field() ?>
                            <p class="chain-offer-title">Not your home?</p>
                            <div class="<?= e($fieldClass('rejection_reason')) ?>">
                                <label for="chain_rejection_reason">Why you decline <span class="req" aria-hidden="true">*</span></label>
                                <textarea id="chain_rejection_reason" name="rejection_reason" required minlength="5" maxlength="200" aria-describedby="chain_rejection_hint"><?= e(old('rejection_reason')) ?></textarea>
                                <span class="hint" id="chain_rejection_hint">Stays in POTVMS; the chain records only that you declined.</span>
                                <?= $fieldError('rejection_reason') ?>
                            </div>
                            <button type="submit" class="btn btn-danger">Decline on chain</button>
                        </form>
                    <?php endif; ?>
                <?php elseif ($status === 'active'): ?>
                    <p class="chain-message is-good"><?= icon('check-circle') ?><span>Both signatures are on chain and POTVMS has recorded the tenancy as active.</span></p>
                <?php else: ?>
                    <p class="chain-message"><?= icon('clock') ?><span>Your confirmation is on its way. This page shows the result once the chain has confirmed it.</span></p>
                <?php endif; ?>
            </div>
        </div>
    </section>
<?php elseif ($facts['on_chain']): ?>
    <?php // Active, ended or rejected on chain: the record of both signatures, and the end the tenant may sign. ?>
    <?php $ended = in_array($stage, ['ended', 'rejected'], true); ?>
    <section class="chain-att span-12" aria-labelledby="tn-chain-title">
        <div class="chain-att-head">
            <span class="chain-att-seal"><?= icon('nodes') ?></span>
            <div class="chain-att-copy">
                <p class="chain-att-kicker"><?= $facts['imported'] ? 'Imported record (pre-chain)' : 'Two-party attestation' ?></p>
                <h2 class="chain-att-title" id="tn-chain-title">
                    <?= match ($stage) {
                        'ended' => 'This tenancy has ended on chain.',
                        'rejected' => 'This proposal was closed on chain.',
                        default => $facts['two_party'] ? 'Attested on chain by your landlord and by you.' : 'On chain as an imported record.',
                    } ?>
                </h2>
                <p class="chain-att-lead">
                    <?= $facts['imported']
                        ? 'This tenancy existed before the blockchain layer. It was brought on chain by the platform and is labelled as imported: it is not a two-party attestation.'
                        : 'Anyone holding a certificate based on this tenancy can check it against the chain without trusting POTVMS.' ?>
                </p>
            </div>
            <?php if ($stage === 'active'): ?>
                <span class="badge badge-success">Active on chain</span>
            <?php else: ?>
                <span class="badge badge-muted"><?= $stage === 'ended' ? 'Ended on chain' : 'Closed on chain' ?></span>
            <?php endif; ?>
        </div>
        <?php if (!$facts['imported']): ?>
            <ol class="chain-shake" aria-label="Who signed">
                <li class="chain-party is-done">
                    <span class="chain-party-dot"><?= icon('check') ?></span>
                    <span class="chain-party-role">Landlord proposed</span>
                    <span class="chain-party-name"><?= e($landlord) ?></span>
                    <span class="chain-party-note"><?= e(ucfirst($block($facts['proposal']))) ?></span>
                </li>
                <li class="chain-party <?= $stage === 'rejected' ? 'is-ended' : 'is-done' ?>">
                    <span class="chain-party-dot"><?= icon($stage === 'rejected' ? 'x' : 'check') ?></span>
                    <span class="chain-party-role"><?= $stage === 'rejected' ? 'Closed' : 'You confirmed' ?></span>
                    <span class="chain-party-name">Your wallet</span>
                    <span class="chain-party-note"><?= e(ucfirst($block($facts['confirmation'] ?? $facts['rejection']))) ?></span>
                </li>
                <li class="chain-party <?= $stage === 'active' ? 'is-done' : 'is-ended' ?>">
                    <span class="chain-party-dot"><?= icon($stage === 'active' ? 'home-check' : 'logout') ?></span>
                    <span class="chain-party-role">Outcome</span>
                    <span class="chain-party-name"><?= $stage === 'active' ? 'Residence record' : ($stage === 'ended' ? 'Ended' : 'No record') ?></span>
                    <span class="chain-party-note"><?= $stage === 'ended' ? e(ucfirst($block($facts['end']))) : ($stage === 'active' ? 'Active' : '—') ?></span>
                </li>
            </ol>
        <?php endif; ?>
        <div class="chain-att-body<?= $ended || $status !== 'active' ? ' is-single' : '' ?>">
            <div class="chain-att-main">
                <dl class="chain-pins">
                    <div class="is-lead"><dt>Content commitment on chain</dt><dd class="chain-hash"><?= e($facts['commit']['content_hash'] ?? '—') ?></dd></div>
                    <div><dt>Tenancy key</dt><dd class="chain-hash" title="<?= e($facts['key']) ?>"><?= e($short($facts['key'], 12, 8)) ?></dd></div>
                    <div>
                        <dt><?= $facts['two_party'] ? 'Your confirmation' : 'Recorded' ?></dt>
                        <dd class="chain-hash"><?= e($short(($facts['confirmation'] ?? $facts['import'] ?? $facts['rejection'])['tx_hash'] ?? null, 10, 6)) ?></dd>
                    </div>
                    <?php if (($facts['end']['args']['reasonCode'] ?? null) !== null): ?>
                        <div><dt>End reason code</dt><dd><?= e(TenancyChainService::END_CODE_LABELS[(int) $facts['end']['args']['reasonCode']] ?? 'Code ' . $facts['end']['args']['reasonCode']) ?></dd></div>
                    <?php endif; ?>
                </dl>
                <?php if ($facts['matches'] === false && $stage === 'active'): ?>
                    <p class="chain-message mt-1"><?= icon('info') ?><span>POTVMS holds a newer version of this tenancy (for example a renewal) than the chain. Your landlord re-commits it.</span></p>
                <?php endif; ?>
            </div>
            <?php if (!$ended && $status === 'active'): ?>
                <div class="chain-att-side">
                    <?php if ($chainAction !== null): ?>
                        <?php require __DIR__ . '/../../partials/chain-action.php'; ?>
                    <?php elseif ($onChain['offer']['end']): ?>
                        <form method="post" action="<?= e(url($onChain['urls']['end'])) ?>" class="chain-offer chain-endform" data-confirm="Record your move-out on chain? Once the chain confirms it, the tenancy ends and certificates based on it are revoked.">
                            <?= csrf_field() ?>
                            <p class="chain-offer-title">I have moved out</p>
                            <p>Your wallet signs the end with a reason code. The date and your note stay in POTVMS.</p>
                            <fieldset class="chain-codes">
                                <legend>Reason</legend>
                                <?php foreach ($onChain['end_codes'] as $code): ?>
                                    <label class="checkbox"><input type="radio" name="end_code" value="<?= e($code) ?>"<?= (string) old('end_code', (string) ReasonCodes::TENANCY_LEASE_COMPLETED) === (string) $code ? ' checked' : '' ?>> <?= e(TenancyChainService::END_CODE_LABELS[$code]) ?></label>
                                <?php endforeach; ?>
                            </fieldset>
                            <div class="<?= e($fieldClass('moved_out_on')) ?>">
                                <label for="chain_moved_out_on">Move-out date <span class="req" aria-hidden="true">*</span></label>
                                <input id="chain_moved_out_on" name="moved_out_on" type="date" required max="<?= e($today) ?>" value="<?= e(old('moved_out_on', $today)) ?>">
                                <?= $fieldError('moved_out_on') ?>
                            </div>
                            <div class="<?= e($fieldClass('move_out_note')) ?>">
                                <label for="chain_move_out_note">Note</label>
                                <input id="chain_move_out_note" name="move_out_note" type="text" maxlength="200" value="<?= e(old('move_out_note')) ?>">
                            </div>
                            <button type="submit" class="btn btn-danger">End on chain</button>
                        </form>
                    <?php else: ?>
                        <p class="chain-message"><?= icon('clock') ?><span>A step on this tenancy is on its way to the chain. This page shows the result once it is confirmed.</span></p>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    </section>
<?php elseif (in_array($status, ['active', 'disputed', 'ended', 'terminated'], true)): ?>
    <p class="chain-message span-12"><?= icon('info') ?><span>This tenancy was recorded before the blockchain layer and is not on chain. POTVMS keeps it as before.</span></p>
<?php endif; ?>
