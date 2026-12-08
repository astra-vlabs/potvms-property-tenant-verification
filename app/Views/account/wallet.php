<?php
/**
 * The signed-in user's wallet binding (docs/CHAIN-ARCHITECTURE.md §16): what a binding is, the linked wallet
 * with its role on chain and that role's chain lifecycle, and the link / relink / unlink flow.
 *
 * With JavaScript and MetaMask, wallet.js drives [data-wallet-bind] (connect, switch to the chain, sign the
 * challenge, verified). Without them the same flow works by hand: ask for a challenge for an address, sign the
 * message in any wallet, paste the signature ("Link without MetaMask").
 *
 * @var array<string, mixed> $wallet WalletBindingService::status()
 * @var array{nonce: string, message: string, expires_at: string, address: string, chain_id: int}|null $challenge
 */

$network = $wallet['network'];
$binding = $wallet['binding'];
$anchor = $wallet['role_anchor'];
$short = static fn (string $address): string => substr($address, 0, 6) . '…' . substr($address, -4);
$roleStates = [
    'granted' => ['Granted', 'success'],
    'granting' => ['Being granted', 'warning'],
    'revoking' => ['Being revoked', 'warning'],
    'waiting' => ['Waiting to be granted', 'warning'],
    'grant_failed' => ['Grant failed', 'danger'],
    'not_eligible' => ['No role for this account', 'muted'],
    'deployer' => ['Deployer (platform administrator)', 'info'],
    'not_applicable' => ['No role: the administrator acts through the deployer wallet', 'muted'],
    'unbound' => ['Not linked', 'muted'],
];
[$roleText, $roleTone] = $roleStates[$wallet['role_state']] ?? ['Unknown', 'muted'];
?>
<div class="page-header">
    <div>
        <h1>Wallet</h1>
        <p class="muted mb-0">The wallet you sign attestations with on the POTVMS chain.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/account/mfa')) ?>"><?= icon('shield-check') ?>Two-step sign-in</a>
    </div>
</div>

<!--flash-->

<?php if (!$wallet['enabled']): ?>
    <section class="focus-panel chain-off" aria-labelledby="wallet-off-title">
        <div class="focus-copy">
            <p class="eyebrow eyebrow-plain">Blockchain layer</p>
            <h2 class="focus-title" id="wallet-off-title">The blockchain layer is switched off.</h2>
            <p class="focus-lead">Records are kept in POTVMS as usual. When the platform turns the layer on, you can link a wallet here so that what you attest is also signed by you on chain.</p>
            <?php if ($wallet['guard_problem'] !== null): ?>
                <p class="pub-note mt-3"><?= icon('alert-triangle') ?><span><?= e($wallet['guard_problem']) ?></span></p>
            <?php endif; ?>
        </div>
        <div class="focus-media"><?= illustration('chain-wallet') ?></div>
    </section>
    <?php return; ?>
<?php endif; ?>

<div class="chain-wallet">
    <section class="card card-featured chain-wallet-main" aria-labelledby="wallet-title">
        <?php if ($binding === null): ?>
            <p class="chain-kicker" id="wallet-title">Your wallet</p>
            <p class="chain-wallet-state"><?= status_badge('user', 'pending', 'Not linked', 'badge-lg') ?></p>
            <p class="chain-wallet-big">Link a wallet so that what you attest on chain is signed by you, and by no one else.</p>
        <?php else: ?>
            <p class="chain-kicker" id="wallet-title">Linked wallet</p>
            <div class="record-head chain-wallet-head">
                <p class="record-ref chain-wallet-ref mono" title="<?= e($binding['address']) ?>"><?= e($short($binding['address'])) ?></p>
                <?php if ($binding['source'] === 'signature'): ?>
                    <span class="badge badge-success badge-lg">Proven by signature</span>
                <?php else: ?>
                    <span class="badge badge-warning badge-lg">Demo key</span>
                <?php endif; ?>
            </div>
            <dl class="record-facts chain-wallet-facts">
                <div class="record-fact-wide"><dt>Address</dt><dd class="chain-hash"><?= e($binding['address']) ?></dd></div>
                <div><dt>Linked</dt><dd><?= e(format_date($binding['verified_at'], true)) ?></dd></div>
                <div><dt>Role on chain</dt><dd><?= e($binding['role_label']) ?></dd></div>
                <div><dt>Role status</dt><dd><span class="badge badge-<?= e($roleTone) ?>"><?= e($roleText) ?></span></dd></div>
                <?php if ($binding['source'] !== 'signature'): ?>
                    <div class="record-fact-prose"><dt>Proof</dt><dd>This is one of the published Ganache test keys, linked by the demo seed. It re-enacts the demo on the development chain; link a wallet you hold to prove it by signature.</dd></div>
                <?php endif; ?>
                <?php if ($wallet['role_state'] === 'not_eligible' && ($wallet['derived']['reason'] ?? null) !== null): ?>
                    <div class="record-fact-prose"><dt>Why no role</dt><dd><?= e(ucfirst((string) $wallet['derived']['reason'])) ?>.</dd></div>
                <?php endif; ?>
            </dl>

            <?php if ($anchor !== null): ?>
                <?php
                $stage = $anchor['stage'];
                $order = ['queued' => 1, 'signing' => 1, 'pending' => 2, 'confirmed' => 3, 'applied' => 4];
                $reached = $order[$stage] ?? 0;
                $isRevoke = $anchor['action'] === 'revoke_role';
                $steps = [
                    [$isRevoke ? 'Revocation queued' : 'Grant queued', format_date($anchor['created_at'], true)],
                    ['Sent to the chain', $anchor['tx_hash'] !== null ? $short($anchor['tx_hash']) : ''],
                    ['Confirmed', $anchor['block_number'] !== null ? 'Block ' . number_format($anchor['block_number']) : ''],
                    ['Recorded in POTVMS', $anchor['applied_at'] !== null ? format_date((string) $anchor['applied_at'], true) : ''],
                ];
                ?>
                <h3 class="chain-subtitle">Role on the chain</h3>
                <ol class="chain-steps" aria-label="<?= e($isRevoke ? 'Role revocation' : 'Role grant') ?> progress">
                    <?php foreach ($steps as $i => [$stepLabel, $stepNote]): ?>
                        <?php
                        $n = $i + 1;
                        $class = $stage === 'failed' && $n === max(1, $reached + 1) ? 'is-failed'
                            : ($n <= $reached ? 'is-done' : ($n === $reached + 1 ? 'is-current' : ''));
                        ?>
                        <li class="<?= e($class) ?>"<?= $class === 'is-current' ? ' aria-current="step"' : '' ?>>
                            <span class="chain-step-label"><?= e($stepLabel) ?></span>
                            <span class="chain-step-note"><?= e($stepNote) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($anchor['error_text'] !== null): ?>
                    <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span><?= e($anchor['error_text']) ?> <span class="chain-code"><?= e($anchor['error']) ?></span></span></p>
                <?php endif; ?>
            <?php endif; ?>
        <?php endif; ?>

        <div class="chain-bind" data-wallet-bind
             data-nonce-url="<?= e(url('/account/wallet/nonce')) ?>"
             data-bind-url="<?= e(url('/account/wallet')) ?>"
             data-chain-id="<?= e($network['chain_id']) ?>"
             data-chain-hex="<?= e($network['chain_hex']) ?>"
             data-chain-name="<?= e($network['name']) ?>"
             data-chain-rpc="<?= e($network['rpc_url']) ?>"
             data-chain-currency="<?= e($network['currency']) ?>"
             data-bound="<?= e($binding['address'] ?? '') ?>">
            <?= csrf_field() ?>
            <?php if ($binding !== null): ?>
                <h3 class="chain-subtitle chain-bind-title">Use another wallet</h3>
            <?php endif; ?>
            <ol class="chain-steps chain-steps-compact" data-wallet-steps aria-label="Linking steps">
                <li data-step="connect"><span class="chain-step-label">Connect</span><span class="chain-step-note">MetaMask</span></li>
                <li data-step="network"><span class="chain-step-label">Network</span><span class="chain-step-note">Chain <?= e($network['chain_id']) ?></span></li>
                <li data-step="sign"><span class="chain-step-label">Sign</span><span class="chain-step-note">No fee, no transaction</span></li>
                <li data-step="verify"><span class="chain-step-label">Verified</span><span class="chain-step-note">By the server</span></li>
            </ol>
            <p class="chain-message" data-wallet-message role="status" aria-live="polite">
                <?= icon('info') ?><span>Linking needs MetaMask in this browser. Without it, use “Link without MetaMask” below.</span>
            </p>
            <div class="actions">
                <button type="button" class="btn <?= $binding === null ? 'btn-primary' : '' ?>" data-wallet-connect hidden>
                    <?= icon('link') ?><?= $binding === null ? 'Connect MetaMask' : 'Link a different wallet' ?>
                </button>
                <?php if ($binding !== null): ?>
                    <form method="post" action="<?= e(url('/account/wallet/unbind')) ?>" class="inline" data-confirm="Unlink this wallet? Any role it holds on chain will be revoked.">
                        <?= csrf_field() ?>
                        <button type="submit" class="btn btn-ghost"><?= icon('x') ?>Unlink wallet</button>
                    </form>
                <?php endif; ?>
            </div>
            <p class="chain-fine">Your account code is <span class="mono"><?= e($wallet['account_code']) ?></span>. The message your wallet asks you to sign names it and this site; sign it only when both are right.</p>
            <?php if ($wallet['demo_wallet'] !== null): ?>
                <p class="pub-note chain-demo-hint"><?= icon('key') ?><span>Demo account: in MetaMask select Ganache account <?= e($wallet['demo_wallet']['account_index']) ?> (<?= e($wallet['demo_wallet']['label']) ?>, <span class="mono"><?= e($short($wallet['demo_wallet']['address'])) ?></span>).</span></p>
            <?php endif; ?>
        </div>

        <details class="details-flush chain-manual"<?= $challenge !== null ? ' open' : '' ?>>
            <summary>Link without MetaMask</summary>
            <?php if ($challenge === null): ?>
                <p class="muted">Any Ethereum wallet that can sign a message works. First ask for a one-time challenge for your address; it lasts ten minutes.</p>
                <form method="post" action="<?= e(url('/account/wallet/nonce')) ?>" class="chain-manual-form" novalidate>
                    <?= csrf_field() ?>
                    <div class="field">
                        <label for="wallet-address">Wallet address</label>
                        <input id="wallet-address" name="address" type="text" class="mono" inputmode="text" autocomplete="off" spellcheck="false" maxlength="42" placeholder="0x…" required>
                    </div>
                    <button type="submit" class="btn">Get a challenge</button>
                </form>
            <?php else: ?>
                <p class="muted">Sign this message exactly as shown with the wallet <span class="mono"><?= e($short($challenge['address'])) ?></span> (personal_sign), then paste the signature. The challenge expires at <?= e(format_date($challenge['expires_at'], true)) ?>.</p>
                <pre class="chain-message-box" tabindex="0"><?= e($challenge['message']) ?></pre>
                <form method="post" action="<?= e(url('/account/wallet')) ?>" class="chain-manual-form" novalidate>
                    <?= csrf_field() ?>
                    <input type="hidden" name="address" value="<?= e($challenge['address']) ?>">
                    <input type="hidden" name="nonce" value="<?= e($challenge['nonce']) ?>">
                    <div class="field">
                        <label for="wallet-signature">Signature</label>
                        <input id="wallet-signature" name="signature" type="text" class="mono" autocomplete="off" spellcheck="false" maxlength="132" placeholder="0x…" required>
                    </div>
                    <button type="submit" class="btn btn-primary">Verify and link</button>
                </form>
            <?php endif; ?>
        </details>
    </section>

    <aside class="card chain-wallet-side" aria-labelledby="wallet-about-title">
        <div class="chain-wallet-art"><?= illustration('chain-wallet') ?></div>
        <h2 id="wallet-about-title">What a wallet binding is</h2>
        <ul class="list-check chain-list">
            <li>You prove you hold the wallet by signing a one-time message. POTVMS never sees your private key.</li>
            <li>Signing costs nothing and sends no transaction.</li>
            <li>The chain only ever sees the address and a role. Who you are stays in POTVMS.</li>
            <li>Attestations you make (a tenancy confirmation, an endorsement, a decision) then count only when your own wallet signs them.</li>
            <li>One wallet per account. Linking another replaces it, and the old one loses its role.</li>
        </ul>
        <h3 class="chain-subtitle">Network in MetaMask</h3>
        <dl class="dl chain-network">
            <dt>Network name</dt><dd><?= e($network['name']) ?></dd>
            <dt>RPC URL</dt><dd class="mono"><?= e($network['rpc_url']) ?></dd>
            <dt>Chain ID</dt><dd class="mono"><?= e($network['chain_id']) ?></dd>
            <dt>Currency</dt><dd><?= e($network['currency']) ?></dd>
        </dl>
        <?php if ($wallet['dev_chain']): ?>
            <p class="pub-note"><?= icon('alert-triangle') ?><span>This is a local development chain. Its demo keys are public and worth nothing; never use them, or this network, for anything real.</span></p>
        <?php endif; ?>
        <?php if (!$wallet['deployed']): ?>
            <p class="pub-note"><?= icon('info') ?><span>The contracts are not deployed yet, so roles are queued until they are.</span></p>
        <?php endif; ?>
    </aside>
</div>
