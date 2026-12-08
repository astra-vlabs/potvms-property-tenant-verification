<?php
/**
 * One property as the council attests it (docs/CHAIN-ARCHITECTURE.md §2 C9, §5.2, §12 F1): the facts a council
 * vouches for (stand, address, kind of property, who manages it, by type when it is a person), and on chain the
 * commitment the landlord anchored and the endorsement the endorser signs with the council's own wallet
 * (partials/chain-action.php). MySQL records the endorsement once the chain has confirmed it.
 *
 * @var array<string, mixed> $property  CouncilEndorsementService (no individual landlord's name)
 * @var string $address
 * @var bool $enabled
 * @var array<string, mixed>|null $onChain  facts, readiness, wallet, action, keys, post_url
 * @var string $retrieved_at
 */

use App\Services\Dashboards\LandlordPropertyName;

$status = (string) $property['endorsement_status'];
$short = static fn (?string $hex, int $head = 8, int $tail = 6): string => $hex === null ? '—' : substr($hex, 0, $head) . '…' . substr($hex, -$tail);
$block = static fn (?array $anchor): string => ($anchor['block_number'] ?? null) !== null ? 'Block ' . number_format((int) $anchor['block_number']) : 'On chain';
$edge = ['endorsed' => 'is-valid', 'pending' => 'is-expired', 'rejected' => 'is-revoked'][$status] ?? '';
$isMulti = $property['occupancy_type'] === 'multi';
?>
<div class="page-header">
    <div>
        <h1>Endorsement</h1>
        <p class="muted mb-0">
            Submitted <?= e(format_date($property['submitted_at'])) ?><?php if ($property['endorsed_at'] !== null): ?> · endorsed <?= e(format_date($property['endorsed_at'], true)) ?><?php endif; ?>
        </p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/council')) ?>"><?= icon('arrow-left') ?>Back to the queue</a>
    </div>
</div>

<?php require __DIR__ . '/../partials/form_errors.php'; ?>

<div class="dash">
    <section class="record-hero <?= e($edge) ?> span-12" aria-labelledby="council-prop-ref">
        <div class="record-main">
            <p class="eyebrow eyebrow-plain">What the council attests</p>
            <div class="record-head">
                <p class="record-ref" id="council-prop-ref"><?= e(LandlordPropertyName::display($property['stand_number'])) ?></p>
                <?= status_badge('endorsement', $status, $status === 'pending' ? 'Awaiting endorsement' : null, 'badge-lg') ?>
            </div>
            <dl class="record-facts">
                <div><dt>Stand/cadastre number</dt><dd class="ref"><?= e($property['stand_number']) ?></dd></div>
                <div><dt>City/town</dt><dd><?= e($property['city']) ?></dd></div>
                <div><dt>Suburb/locality</dt><dd><?= e($property['locality'] ?? '—') ?></dd></div>
                <div class="record-fact-wide"><dt>Street address</dt><dd><?= e($address) ?></dd></div>
                <div><dt>Property type</dt><dd><?= e(label($property['property_type'])) ?></dd></div>
                <div><dt>Occupancy</dt><dd><?= $isMulti ? 'Let per unit' : 'Let as a whole' ?></dd></div>
                <div><dt>Managed by</dt><dd><?= $property['manager'] !== null ? e($property['manager']) : 'An individual landlord' ?></dd></div>
            </dl>
        </div>
    </section>

    <?php if (!$enabled || $onChain === null): ?>
        <section class="focus-panel focus-panel-canvas span-12" aria-labelledby="council-off">
            <div class="focus-copy">
                <p class="eyebrow eyebrow-plain">Endorsement on chain is off</p>
                <h2 class="focus-title" id="council-off">The platform administrator endorses properties while the blockchain layer is off.</h2>
                <p class="focus-lead">Check the stand number and the address against the council's own record. When the layer is on, you endorse here with the council's wallet.</p>
            </div>
        </section>
    <?php else: ?>
        <?php
        $facts = $onChain['facts'];
        $wallet = $onChain['wallet'];
        $chainAction = $onChain['action'];
        $readiness = (string) $onChain['readiness'];
        $endorsedHere = $status === 'endorsed' || $facts['endorsed'];
        [$title, $lead, $badge, $tone] = match (true) {
            $endorsedHere && $facts['stage'] === 'endorsed_changed' => [
                'Endorsed on chain in an earlier version.',
                'The register changed after the council endorsed this property on chain. The platform administrator re-commits it before it can be endorsed again.',
                'Changed since endorsed', 'danger',
            ],
            $endorsedHere => [
                'Endorsed on chain by the council.',
                'The chain holds the council\'s endorsement of exactly the stand and details below.',
                'Endorsed on chain', 'success',
            ],
            $readiness === 'ready' => [
                'Endorse this property with the council\'s wallet.',
                'Check the facts above against the council\'s own record first. Your signature pins the stand hash and the commitment below: if either changes on chain before your transaction lands, the contract refuses it rather than vouch for details you were not shown.',
                'Ready to endorse', 'success',
            ],
            $readiness === 'not_anchored' => [
                'Waiting for the landlord to anchor this property on chain.',
                'There is nothing on chain to endorse yet. The property appears as ready in your queue as soon as its landlord anchors it.',
                'Not anchored', 'muted',
            ],
            $readiness === 'changed' => [
                'Changed since the landlord anchored it.',
                'The register no longer matches the commitment on chain. It can be endorsed once the landlord re-commits the new details.',
                'Re-commit needed', 'warning',
            ],
            default => [
                'A step on this property is on its way to the chain.',
                'This page shows the result once the chain has confirmed it.',
                'In progress', 'info',
            ],
        };
        ?>
        <section class="chain-att span-12" aria-labelledby="council-chain">
            <div class="chain-att-head">
                <span class="chain-att-seal"><?= icon('institution') ?></span>
                <div class="chain-att-copy">
                    <p class="chain-att-kicker">Council endorsement on chain</p>
                    <h2 class="chain-att-title" id="council-chain"><?= e($title) ?></h2>
                    <p class="chain-att-lead"><?= e($lead) ?></p>
                </div>
                <span class="badge badge-<?= e($tone) ?>"><?= e($badge) ?></span>
            </div>

            <ol class="chain-shake" aria-label="The endorsement, in order">
                <li class="chain-party <?= $facts['anchored'] ? 'is-done' : 'is-current' ?>"<?= $facts['anchored'] ? '' : ' aria-current="step"' ?>>
                    <span class="chain-party-dot"><?= icon($facts['anchored'] ? 'check' : 'building') ?></span>
                    <span class="chain-party-role"><?= $facts['imported'] ? 'Imported' : ($facts['anchored'] ? 'Landlord anchored' : 'Landlord anchors') ?></span>
                    <span class="chain-party-name"><?= $property['manager'] !== null ? e($property['manager']) : 'The landlord' ?></span>
                    <span class="chain-party-note"><?= $facts['anchored'] ? e($block($facts['commit'])) . ($facts['commit']['signer'] !== null ? ' · ' . e($short($facts['commit']['signer'], 6, 4)) : '') : 'Not on chain yet' ?></span>
                </li>
                <?php $councilClass = $endorsedHere ? 'is-done' : ($facts['anchored'] ? 'is-current' . ($readiness === 'in_progress' ? ' is-busy' : '') : ''); ?>
                <li class="chain-party <?= e($councilClass) ?>"<?= str_contains($councilClass, 'is-current') ? ' aria-current="step"' : '' ?>>
                    <span class="chain-party-dot"><?= icon($endorsedHere ? 'check' : 'key') ?></span>
                    <span class="chain-party-role"><?= $endorsedHere ? 'Council endorsed' : 'Council endorses' ?></span>
                    <span class="chain-party-name">Your council wallet</span>
                    <span class="chain-party-note"><?= $facts['endorsement'] !== null ? e($block($facts['endorsement'])) : e($short($wallet['address'], 6, 4)) ?></span>
                </li>
                <li class="chain-party<?= $endorsedHere ? ' is-done' : '' ?>">
                    <span class="chain-party-dot"><?= icon('home-check') ?></span>
                    <span class="chain-party-role">Outcome</span>
                    <span class="chain-party-name">Endorsed property</span>
                    <span class="chain-party-note">Tenancies can be proposed on chain</span>
                </li>
            </ol>

            <div class="chain-att-body">
                <div class="chain-att-main">
                    <h3 class="chain-att-subtitle">What your signature pins</h3>
                    <p class="chain-att-note">None of these reveals the address. The stand hash is blinded with a secret only POTVMS holds: the same stand always gives the same hash, so the chain still refuses a stand registered twice, but nobody outside POTVMS can work back from it to the stand or test whether a stand is registered.</p>
                    <dl class="chain-pins">
                        <div class="is-lead"><dt>Content commitment (salted hash of the property record)</dt><dd class="chain-hash"><?= e($facts['commit']['content_hash'] ?? 'Nothing anchored yet') ?></dd></div>
                        <div class="is-lead"><dt>Stand hash</dt><dd class="chain-hash"><?= e($onChain['keys']['stand']) ?></dd></div>
                        <div><dt>Property key</dt><dd class="chain-hash" title="<?= e($onChain['keys']['property']) ?>"><?= e($short($onChain['keys']['property'], 12, 8)) ?></dd></div>
                        <div><dt>Anchored in</dt><dd><?= $facts['commit'] !== null ? e($block($facts['commit'])) : '—' ?><?php if (($facts['commit']['tx_hash'] ?? null) !== null): ?><span class="muted chain-hash"><?= e($short($facts['commit']['tx_hash'], 10, 6)) ?></span><?php endif; ?></dd></div>
                    </dl>
                </div>
                <div class="chain-att-side">
                    <?php if ($chainAction !== null): ?>
                        <?php require __DIR__ . '/../partials/chain-action.php'; ?>
                    <?php elseif ($endorsedHere): ?>
                        <p class="chain-message is-good"><?= icon('check-circle') ?><span>The council's endorsement is on chain<?= $status === 'endorsed' ? ' and recorded in POTVMS' : '; POTVMS is recording it' ?>.</span></p>
                    <?php elseif ($readiness === 'ready' && $status === 'pending'): ?>
                        <div class="chain-offer">
                            <?php if ($wallet['state'] !== 'ready'): ?>
                                <p class="chain-offer-title">Link the council wallet</p>
                                <p class="chain-message"><?= icon('info') ?><span><?= $wallet['state'] === 'unbound'
                                    ? 'The endorsement is signed with the council wallet linked to your account. Link it first.'
                                    : 'Your wallet does not hold the council role on chain yet.' ?></span></p>
                                <a class="btn" href="<?= e(url('/account/wallet')) ?>"><?= icon('link') ?>Wallet</a>
                            <?php else: ?>
                                <p class="chain-offer-title">Ready to endorse</p>
                                <p>Prepare the endorsement, then sign it in MetaMask with the council wallet ending <span class="chain-code"><?= e(substr((string) $wallet['address'], -4)) ?></span>.</p>
                                <form method="post" action="<?= e(url($onChain['post_url'])) ?>" class="chain-offer-form" data-confirm="Endorse <?= e($property['stand_number']) ?> on chain with the council's wallet?">
                                    <?= csrf_field() ?>
                                    <button type="submit" class="btn btn-primary"><?= icon('key') ?>Endorse on chain</button>
                                </form>
                                <p class="chain-fine">The property counts as endorsed once the chain has confirmed your transaction.</p>
                            <?php endif; ?>
                        </div>
                    <?php else: ?>
                        <p class="chain-message"><?= icon('clock') ?><span><?= e($lead) ?></span></p>
                    <?php endif; ?>
                </div>
            </div>
        </section>
    <?php endif; ?>

    <?php // The property's chain of custody (chain/provenance/_timeline.php). ?>
    <?php $provenanceOptions = ['class' => 'span-12']; require __DIR__ . '/../chain/provenance/_timeline.php'; ?>
</div>

<p class="muted small">Retrieved <?= e(format_date($retrieved_at, true)) ?> · this view was logged.</p>
