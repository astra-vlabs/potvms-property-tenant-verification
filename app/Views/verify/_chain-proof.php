<?php
/**
 * Public: "Verify independently" under a certificate check (prompt feature 8; TC31; PublicChainVerification;
 * chain.css §5a). The register's answer and the chain's answer side by side, the block and transaction that anchored
 * the certificate, how it was attested in plain words (two-party, imported pre-chain history, or a demo
 * re-enactment), and the self-service kit a sceptical bank officer needs to repeat the check without trusting this
 * website at all: the key formula and value, the contract, the ABI fragment of verify(bytes32), the exact eth_call
 * JSON-RPC body (copyable), and the answer to expect, word by word. Then, honestly (CHAIN-ARCHITECTURE.md §18.3),
 * what the public chain still reveals to anyone holding the code.
 *
 * When the chain cannot be read it says so, the register's answer above stands, and the call to run is still given.
 * Keys, hashes, addresses, block numbers and codes only: never a name, an ID number or an address. The copy buttons
 * are a progressive enhancement (public/assets/js/chain/provenance.js); every value is selectable text without them.
 *
 * @var array<string, mixed> $proof PublicChainVerification::forToken()
 */

$viWords = [
    'valid' => ['Valid', 'success'],
    'expired' => ['Expired', 'warning'],
    'revoked' => ['Revoked', 'danger'],
    'unknown' => ['Not on chain', 'muted'],
    'not_found' => ['Not found', 'muted'],
];
$viReasons = [
    'chain_unreachable' => 'The chain node is not answering right now.',
    'chain_read_error' => 'The chain answered, but not as the published contract should.',
    'not_deployed' => 'The contracts are not deployed on the configured chain.',
];
$viChain = $proof['status'] ?? null;
[$viChainWord, $viChainTone] = $viWords[$viChain ?? 'unknown'] ?? $viWords['unknown'];
[$viRegisterWord, $viRegisterTone] = $viWords[$proof['register_status'] ?? 'not_found'] ?? $viWords['not_found'];
$viCalls = $proof['calls'];
$viContract = $proof['contract'];
$viAgree = $proof['available'] && $viChain !== 'unknown' ? $proof['agrees'] : null;
$viCopy = static fn (string $target): string => '<button type="button" class="vi-copy" data-copy="' . e($target) . '" hidden>' . icon('copy', 'icon-sm') . '<span>Copy</span></button>';
$viScript = dirname(__DIR__, 3) . '/public/assets/js/chain/provenance.js';
// Element ids (one panel per page; the design gallery shows several, each with its own prefix).
$viId = static fn (string $name): string => ($viIdPrefix ?? 'vi') . '-' . $name;
?>
<section class="vi-band" id="<?= e(($viIdPrefix ?? null) === null ? 'verify-independently' : $viIdPrefix) ?>" aria-labelledby="<?= e($viId('title')) ?>">
    <div class="vi<?= $proof['available'] ? '' : ' is-unavailable' ?>">
        <header class="vi-head">
            <span class="vi-seal" aria-hidden="true"><?= icon('nodes') ?></span>
            <div class="vi-head-copy">
                <p class="vi-kicker">On-chain proof</p>
                <h2 class="vi-title" id="<?= e($viId('title')) ?>">Verify independently</h2>
                <p class="vi-lead">You do not have to trust this website. The certificate is also recorded in a public smart contract, and anyone can ask it directly with a free, read-only call: no account, no wallet, nothing sent.</p>
            </div>
            <?php if ($proof['available']): ?>
                <span class="badge badge-<?= e($viChainTone) ?> badge-lg vi-badge"><?= e('Chain: ' . $viChainWord) ?></span>
            <?php else: ?>
                <span class="badge badge-muted badge-lg vi-badge">Chain check unavailable</span>
            <?php endif; ?>
        </header>

        <div class="vi-answers<?= $viAgree === true ? ' is-agree' : ($viAgree === false ? ' is-disagree' : '') ?>">
            <div class="vi-answer">
                <p class="vi-answer-who"><?= icon('institution', 'icon-sm') ?>The POTVMS register</p>
                <p class="vi-answer-word is-<?= e($viRegisterTone) ?>"><?= e($viRegisterWord) ?></p>
            </div>
            <div class="vi-link" aria-hidden="true">
                <svg viewBox="0 0 48 48" width="48" height="48" focusable="false">
                    <circle class="vi-link-disc" cx="24" cy="24" r="20"/>
                    <?php if ($viAgree === true): ?>
                        <path class="vi-link-glyph" d="M16 24.5l5.5 5.5L32 19"/>
                    <?php elseif ($viAgree === false): ?>
                        <path class="vi-link-glyph" d="M24 15v11M24 32v.3"/>
                    <?php else: ?>
                        <path class="vi-link-glyph" d="M17 24h14"/>
                    <?php endif; ?>
                </svg>
            </div>
            <div class="vi-answer">
                <p class="vi-answer-who"><?= icon('nodes', 'icon-sm') ?>CertificateRegistry on chain</p>
                <p class="vi-answer-word is-<?= e($proof['available'] ? $viChainTone : 'muted') ?>"><?= e($proof['available'] ? $viChainWord : 'Unavailable') ?></p>
            </div>
        </div>

        <?php if (!$proof['available']): ?>
            <p class="chain-message" role="status"><?= icon('info') ?><span><strong>On-chain check unavailable.</strong> <?= e($viReasons[$proof['reason'] ?? ''] ?? 'The chain cannot be read right now.') ?> The answer above comes from the POTVMS register. You can still ask the chain yourself with the call below.</span></p>
        <?php elseif ($viChain === 'unknown'): ?>
            <p class="chain-message" role="status"><?= icon('info') ?><span>The chain holds no certificate under this code<?= ($proof['register_status'] ?? null) === 'not_found' ? ' either' : '' ?>.<?= in_array($proof['register_status'] ?? null, ['valid', 'expired', 'revoked'], true) ? ' It may not have been anchored yet: the register\'s answer above stands until it is.' : '' ?></span></p>
        <?php elseif ($proof['agrees'] === true): ?>
            <p class="chain-message is-good"><?= icon('check-circle') ?><span>The chain agrees with the register.</span></p>
        <?php elseif ($proof['agrees'] === false): ?>
            <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span>The chain and the register disagree. Rely on the stricter answer: <strong><?= e($viWords[$proof['stricter'] ?? 'unknown'][0] ?? 'Not valid') ?></strong>. A change the register records reaches the chain once it is anchored.</span></p>
        <?php endif; ?>

        <?php if ($proof['available'] && $viChain !== 'unknown'): ?>
            <dl class="vi-facts">
                <div>
                    <dt>Anchored in block</dt>
                    <dd class="vi-figure"><?= $proof['block_number'] !== null ? e(number_format((int) $proof['block_number'])) : '—' ?></dd>
                </div>
                <div>
                    <dt>Anchored on</dt>
                    <dd><?= e(format_date($proof['issue']['anchored_at'] ?? null, true)) ?></dd>
                </div>
                <div>
                    <dt><?= e(['expired' => 'Expired on chain', 'revoked' => 'Expiry on chain'][$viChain] ?? 'Valid until (chain)') ?></dt>
                    <dd><?= e(format_date($proof['expires_at'], true)) ?></dd>
                </div>
                <div class="vi-fact-wide">
                    <dt>Transaction</dt>
                    <dd class="vi-hash"><?php if (($proof['issue']['tx_hash'] ?? null) !== null): ?><span id="<?= e($viId('tx')) ?>"><?= e($proof['issue']['tx_hash']) ?></span><?= $viCopy($viId('tx')) ?><?php else: ?>Not indexed yet<?php endif; ?></dd>
                </div>
                <?php if ($proof['revocation'] !== null): ?>
                    <div class="vi-fact-wide">
                        <dt>Revoked on chain</dt>
                        <dd>Block <?= e(number_format((int) $proof['revocation']['block_number'])) ?>, reason <span class="chain-code"><?= e($proof['revocation']['reason']) ?></span> <span class="vi-hash vi-hash-sm"><?= e($proof['revocation']['tx_hash']) ?></span></dd>
                    </div>
                <?php elseif ($viChain === 'revoked'): ?>
                    <div class="vi-fact-wide">
                        <dt>Revoked on chain</dt>
                        <dd>Its tenancy has ended on chain, so the contract reads it as revoked with no transaction of its own.</dd>
                    </div>
                <?php endif; ?>
            </dl>

            <?php
            [$viAttestTitle, $viAttestText, $viAttestClass] = match ($proof['provenance'] ?? 'unknown') {
                'two_party' => [
                    'Two-party attested',
                    'The landlord proposed the tenancy behind this certificate and the tenant confirmed it, each with their own wallet: neither could create the residence record alone. POTVMS then issued the certificate on chain. Both wallets were enrolled by the platform, so this protects against a lone landlord or a lone tenant, not against the platform operator.',
                    'is-two-party',
                ],
                'imported' => [
                    'Imported record (pre-chain)',
                    'This certificate existed before the blockchain layer. POTVMS brought it on chain as history, so the chain vouches that it has not changed since, but the parties did not sign it on chain.',
                    'is-imported',
                ],
                default => [
                    'Not attested on chain',
                    'The chain holds no attestation of the tenancy behind this certificate.',
                    'is-none',
                ],
            };
            ?>
            <div class="vi-attest <?= e($viAttestClass) ?>">
                <span class="vi-attest-mark" aria-hidden="true"><?= icon($viAttestClass === 'is-two-party' ? 'users' : ($viAttestClass === 'is-imported' ? 'download' : 'info')) ?></span>
                <div>
                    <p class="vi-attest-title"><?= e($viAttestTitle) ?><?php if ($proof['reenactment']): ?> <span class="badge badge-plain">Demo re-enactment</span><?php endif; ?></p>
                    <p class="vi-attest-text"><?= e($viAttestText) ?></p>
                    <?php if ($proof['reenactment']): ?>
                        <p class="vi-attest-text"><strong>Demo re-enactment:</strong> the signatures behind it were made with the development chain's published demonstration keys, re-enacting a record the register already held. They show the mechanism, not a real person's signature.</p>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>

        <div class="vi-kit">
            <h3 class="vi-kit-title">Check it yourself</h3>
            <p class="vi-kit-lead">Four steps, with any Ethereum tool or a plain HTTP request to a node of the same chain. Nothing here needs POTVMS.</p>
            <ol class="vi-steps">
                <li>
                    <h4 class="vi-step-title">Compute the key</h4>
                    <p>The code is the last part of the verification link, after <span class="mono">/verify/</span>. Hash it the way Ethereum does (keccak256, not SHA3-256):</p>
                    <p class="vi-formula mono"><?= e($proof['key_formula']) ?></p>
                    <div class="vi-code"><pre id="<?= e($viId('key')) ?>"><?= e($proof['key']) ?></pre><?= $viCopy($viId('key')) ?></div>
                </li>
                <?php if ($viContract !== null && $viCalls !== []): ?>
                    <li>
                        <h4 class="vi-step-title">Find the contract</h4>
                        <p>CertificateRegistry on chain <?= e((string) $viContract['chain_id']) ?> (<?= e($viContract['network']) ?>), at:</p>
                        <div class="vi-code"><pre id="<?= e($viId('contract')) ?>"><?= e($viContract['address']) ?></pre><?= $viCopy($viId('contract')) ?></div>
                        <p>The function to call, as an ABI fragment:</p>
                        <div class="vi-code"><pre id="<?= e($viId('abi')) ?>"><?= e($viCalls['verify']['abi']) ?></pre><?= $viCopy($viId('abi')) ?></div>
                    </li>
                    <li>
                        <h4 class="vi-step-title">Ask the contract</h4>
                        <p><span class="mono"><?= e($viCalls['verify']['signature']) ?></span> is a free <span class="mono">view</span> call. Send this JSON-RPC request to any node of the chain:</p>
                        <div class="vi-code"><pre id="<?= e($viId('call')) ?>"><?= e($viCalls['verify']['request']) ?></pre><?= $viCopy($viId('call')) ?></div>
                        <?php if ($viCalls['verify']['curl'] !== null): ?>
                            <p class="vi-fine">On the development chain, from this computer:</p>
                            <div class="vi-code"><pre id="<?= e($viId('curl')) ?>"><?= e($viCalls['verify']['curl']) ?></pre><?= $viCopy($viId('curl')) ?></div>
                        <?php endif; ?>
                    </li>
                    <li>
                        <h4 class="vi-step-title">Read the answer</h4>
                        <?php if (($proof['answer'] ?? []) !== []): ?>
                            <p>The result is four 32-byte words. Read at <?= e(format_date($proof['checked_at'], true)) ?>, the contract answered:</p>
                            <div class="table-wrap vi-words-wrap">
                                <table class="table vi-words">
                                    <thead><tr><th scope="col">Word</th><th scope="col">Value</th><th scope="col">Means</th></tr></thead>
                                    <tbody>
                                    <?php foreach ($proof['answer'] as $viI => $viWord): ?>
                                        <tr>
                                            <td class="nowrap"><?= e((string) ($viI + 1)) ?> · <span class="mono"><?= e($viWord['name']) ?></span></td>
                                            <td class="mono"><?= e($viWord['value']) ?></td>
                                            <td><?= e($viWord['means']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                    </tbody>
                                </table>
                            </div>
                            <details class="details-flush vi-raw">
                                <summary>The raw result, as a node returns it</summary>
                                <div class="vi-code"><pre id="<?= e($viId('raw')) ?>"><?= e((string) $proof['raw_result']) ?></pre><?= $viCopy($viId('raw')) ?></div>
                            </details>
                        <?php else: ?>
                            <p>It returns four values: the status (0 unknown, 1 valid, 2 expired, 3 revoked), the issue and expiry times in unix seconds, and the block that anchored it.</p>
                        <?php endif; ?>
                        <p class="vi-fine">Who attested it: <span class="mono"><?= e($viCalls['provenanceOf']['signature']) ?></span> answers 1 for two-party attested and 2 for imported history, with this request:</p>
                        <div class="vi-code"><pre id="<?= e($viId('prov')) ?>"><?= e($viCalls['provenanceOf']['request']) ?></pre><?= $viCopy($viId('prov')) ?></div>
                    </li>
                <?php endif; ?>
            </ol>
        </div>

        <div class="vi-disclose">
            <h3 class="vi-disclose-title"><?= icon('eye', 'icon-sm') ?>What the public chain still shows about this code</h3>
            <ul>
                <li>Anyone holding this code can follow it on the public chain to the tenancy the certificate rests on: that tenancy's start and end dates, and the two pseudonymous wallet addresses that signed it.</li>
                <li>A tenant's wallet appears on every tenancy it confirmed, so that wallet links the same person's tenancies.</li>
                <li>The chain never holds a name, an ID number or an address. The property appears only as a key and a stand hash blinded with a POTVMS secret, so the land parcel cannot be worked out from it.</li>
            </ul>
            <p>Pseudonymous is not anonymous. What POTVMS claims is "tamper-evident, with no personal data on chain", never "unlinkable".</p>
        </div>
    </div>
</section>
<?php if (is_file($viScript)): ?>
    <script src="<?= e(asset('js/chain/provenance.js') . '?v=' . filemtime($viScript)) ?>" defer></script>
<?php endif; ?>
