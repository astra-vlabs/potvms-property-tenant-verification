<?php
/**
 * One investigative request's on-chain record (docs/CHAIN-ZRP.md), for the request and review pages while the
 * blockchain layer is on (the viewer's own step to sign is chain_step.php): what the InvestigativeAccess
 * contract holds as the indexer last saw it: the state, where it disagrees with POTVMS, the request key, the
 * scope as a bitmask, the chain's expiry, the wallets and the on-chain steps, and the actions that prepare a
 * step (record the request, revoke on chain). Nothing here calls the node: the officer's case data is gated
 * live (ZrpChainGate); this is the record.
 *
 * MARKUP CONTRACT for the grant monitor (stage 7): section[data-zrp-chain] carries data-zrp-key (the request
 * key), data-zrp-state (not_on_chain | pending | active | suspended | denied | revoked | expired),
 * data-zrp-expires and data-zrp-start (unix seconds of the chain's expiry and of the decision; empty when
 * none), data-zrp-now (the server's unix time at render) and data-zrp-scope (the scope bits).
 *
 * @var array<string, mixed> $chain ZrpChainService::panel()
 * @var array<string, mixed> $request presented request
 */
$short = static fn (?string $hex, int $head = 8, int $tail = 6): string => $hex === null ? '—' : substr($hex, 0, $head) . '…' . substr($hex, -$tail);
?>
<?php if (!$chain['available']): ?>
    <section class="card zrp-chain is-off" aria-labelledby="zrp-chain-title">
        <div class="zrp-chain-head">
            <span class="zrp-chain-icon"><?= icon('nodes') ?></span>
            <div class="zrp-chain-copy">
                <p class="zrp-chain-kicker">Blockchain layer</p>
                <h2 class="zrp-chain-title" id="zrp-chain-title">On-chain record</h2>
                <p class="zrp-chain-summary"><?= e($chain['message']) ?></p>
            </div>
            <span class="badge badge-muted">Unavailable</span>
        </div>
    </section>
    <?php return; ?>
<?php endif; ?>
<?php
[$chainBadgeText, $chainBadgeTone] = $chain['badge'];
$chainState = (string) $chain['state'];
$chainMismatch = $chain['mismatch'];
$chainGranted = in_array($chainState, ['active', 'suspended', 'revoked', 'expired'], true);
$chainExpiry = $chainGranted ? $chain['expires_at'] : $chain['requested_expires_at'];
$stageTone = static fn (string $stage): string => match ($stage) {
    'applied', 'confirmed' => 'is-done',
    'failed' => 'is-failed',
    'pending' => 'is-busy',
    default => 'is-waiting',
};
?>
<section class="card zrp-chain zrp-chain-<?= e($chainState) ?>" aria-labelledby="zrp-chain-title"
         data-zrp-chain
         data-zrp-key="<?= e($chain['record_key']) ?>"
         data-zrp-state="<?= e($chainState) ?>"
         data-zrp-expires="<?= e($chain['expires_unix'] ?? '') ?>"
         data-zrp-start="<?= e($chain['start_unix'] ?? '') ?>"
         data-zrp-now="<?= e($chain['now_unix']) ?>"
         data-zrp-scope="<?= e($chain['scope_mask'] ?? '') ?>">
    <div class="zrp-chain-head">
        <span class="zrp-chain-icon"><?= icon('nodes') ?></span>
        <div class="zrp-chain-copy">
            <p class="zrp-chain-kicker">InvestigativeAccess contract · chain <?= e($chain['chain_id']) ?></p>
            <h2 class="zrp-chain-title" id="zrp-chain-title">On-chain record</h2>
            <p class="zrp-chain-summary"><?= e($chain['summary']) ?></p>
        </div>
        <span class="badge badge-<?= e($chainBadgeTone) ?> badge-lg"><?= e($chainBadgeText) ?></span>
    </div>

    <?php if ($chainMismatch !== null): ?>
        <p class="chain-message zrp-chain-mismatch<?= $chainMismatch['tone'] === 'danger' ? ' is-bad' : '' ?>" role="note">
            <?= icon('alert-triangle') ?>
            <span><strong>POTVMS and the chain disagree.</strong> <?= e($chainMismatch['text']) ?></span>
        </p>
    <?php endif; ?>

    <dl class="record-facts zrp-chain-facts">
        <div class="record-fact-wide"><dt>Request key</dt><dd class="chain-hash"><?= e($chain['record_key']) ?></dd></div>
    <?php if ($chain['requested_block'] === null): ?>
        <div><dt>Contract</dt><dd><span class="chain-hash" title="<?= e($chain['contract']) ?>"><?= e($short($chain['contract'])) ?></span></dd></div>
        <div><dt>Chain ID</dt><dd class="zrp-chain-num"><?= e($chain['chain_id']) ?></dd></div>
        <div>
            <dt>Your linked wallet</dt>
            <dd><?php if ($chain['wallet']['address'] !== null): ?><span class="chain-hash" title="<?= e($chain['wallet']['address']) ?>"><?= e($short($chain['wallet']['address'])) ?></span><?php else: ?>None linked<?php endif; ?></dd>
        </div>
        <div class="record-fact-prose"><dt>What goes on chain</dt><dd>The request key, a salted commitment of the request, the scope bits and the expiry. The docket, the lawful purpose and the subjects stay in POTVMS.</dd></div>
    <?php else: ?>
        <div>
            <dt><?= $chainGranted ? 'Scope granted on chain' : 'Scope requested on chain' ?></dt>
            <dd>
                <?php if ($chain['scope_mask'] === null): ?>—<?php else: ?>
                    <?php $maskBits = $chain['scope_bits']; require __DIR__ . '/chain_mask.php'; ?>
                    <span class="zrp-chain-note" aria-hidden="true"><?= e(ucfirst(implode(', ', $maskWords))) ?></span>
                <?php endif; ?>
            </dd>
        </div>
        <div>
            <dt><?= $chainGranted ? 'Chain expiry' : 'Expiry requested on chain' ?></dt>
            <dd><?= e($chainExpiry === null ? '—' : format_date($chainExpiry, true)) ?><?php if ($chain['extended'] > 0): ?> <span class="zrp-chain-note">extended <?= e($chain['extended']) ?>×</span><?php endif; ?></dd>
        </div>
        <div>
            <dt>Blocks</dt>
            <dd class="zrp-chain-num">
                <?= $chain['requested_block'] === null ? '—' : 'Requested #' . e(number_format((int) $chain['requested_block'])) ?>
                <?php if ($chain['decided_block'] !== null): ?><br>Decided #<?= e(number_format((int) $chain['decided_block'])) ?><?php endif; ?>
            </dd>
        </div>
        <div>
            <dt>Requesting officer's wallet</dt>
            <dd>
                <span class="chain-hash" title="<?= e($chain['officer_address'] ?? '') ?>"><?= e($short($chain['officer_address'])) ?></span>
                <?php if ($chain['officer_name'] !== null): ?><span class="zrp-chain-note"><?= e($chain['officer_name']) ?></span><?php endif; ?>
            </dd>
        </div>
        <div>
            <dt>Decided by wallet</dt>
            <dd><span class="chain-hash" title="<?= e($chain['supervisor_address'] ?? '') ?>"><?= e($short($chain['supervisor_address'])) ?></span></dd>
        </div>
        <div>
            <dt>Contract</dt>
            <dd><span class="chain-hash" title="<?= e($chain['contract']) ?>"><?= e($short($chain['contract'])) ?></span></dd>
        </div>
    <?php endif; ?>
    </dl>

    <?php if ($chain['history'] !== []): ?>
        <h3 class="zrp-chain-subtitle">On-chain steps</h3>
        <ol class="zrp-chain-history" aria-label="On-chain steps, newest first">
            <?php foreach ($chain['history'] as $chainStep): ?>
                <li class="<?= e($stageTone($chainStep['stage'])) ?>">
                    <span class="zrp-chain-history-label"><?= e($chainStep['label']) ?></span>
                    <span class="zrp-chain-history-meta">
                        <?php
                        $meta = [];
                        if ($chainStep['actor_name'] !== null) {
                            $meta[] = e($chainStep['actor_name']);
                        }
                        if ($chainStep['block'] !== null) {
                            $meta[] = 'block ' . e(number_format((int) $chainStep['block']));
                        }
                        if ($chainStep['at'] !== null) {
                            $meta[] = e(format_date(date('Y-m-d H:i:s', (int) $chainStep['at']), true));
                        }
                        ?>
                        <?= implode(' · ', $meta) ?>
                        <?php if ($chainStep['tx_hash'] !== null): ?><span class="chain-hash zrp-chain-tx" title="<?= e($chainStep['tx_hash']) ?>"><?= e($short($chainStep['tx_hash'], 10, 6)) ?></span><?php endif; ?>
                        <?php if ($chainStep['error'] !== null): ?><span class="chain-code"><?= e($chainStep['error']) ?></span><?php endif; ?>
                    </span>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>

    <?php if ($chain['can']['record_request'] || $chain['can']['revoke_on_chain']): ?>
        <div class="zrp-chain-foot">
            <?php if (!$chain['wallet']['linked']): ?>
                <p class="pub-note"><?= icon('key') ?><span>Steps on chain are signed with your own wallet, so that they are attributable to you and to no one else. Link one to your account first.</span></p>
                <div class="actions">
                    <a class="btn btn-primary" href="<?= e(url('/account/wallet')) ?>"><?= icon('key') ?>Link a wallet</a>
                </div>
            <?php else: ?>
                <?php if (!$chain['wallet']['role_ok']): ?>
                    <p class="pub-note"><?= icon('clock') ?><span>Your wallet is linked; its role is still being granted on chain. You can sign once it is.</span></p>
                <?php endif; ?>
                <div class="actions">
                    <?php if ($chain['can']['record_request']): ?>
                        <form method="post" action="<?= e(url('/zrp/requests/' . $request['id'] . '/chain/request')) ?>" class="inline">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-primary"><?= icon('key') ?>Prepare the request for signing</button>
                        </form>
                    <?php endif; ?>
                    <?php if ($chain['can']['revoke_on_chain']): ?>
                        <form method="post" action="<?= e(url('/zrp/requests/' . $request['id'] . '/chain/revoke')) ?>" class="inline"
                              data-confirm="Prepare the on-chain revocation of <?= e($request['reference']) ?>? You then sign it with your wallet.">
                            <?= csrf_field() ?>
                            <button type="submit" class="btn btn-danger"><?= icon('x-circle') ?>Revoke on chain</button>
                        </form>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </div>
    <?php endif; ?>
</section>
