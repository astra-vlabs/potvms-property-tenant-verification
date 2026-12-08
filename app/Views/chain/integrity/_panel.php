<?php
/**
 * The live tamper-detection panel (stage 7; docs/CHAIN-INTEGRITY.md §7; TC30): one record against the chain, as a
 * verdict you can read from across the room. Rendered by the record's integrity page (mode 'full', live: the page's
 * script swaps this panel in place when the register changes), by the check endpoint (?panel=1) and embedded on a
 * record's own admin page (mode 'embed': the register against the anchored commitment, with a link to the full
 * comparison).
 *
 *   match     green shield: "Verified against block N", the three hashes equal (recomputed now, anchored, on chain)
 *   pending   gold shield: awaiting its anchor (a legitimate edit or a first commitment on its way)
 *   mismatch  red shield: the recomputed hash differs, the field-level diff (the value at anchor time against the
 *             register now; values for the platform administrator only, withheld for an investigative record) and
 *             when the anchor was made
 *   failed    neutral: never reached the chain
 *
 * Demo mode adds "Simulate tampering" / "Restore the anchored value" (plain forms; the page's script sends them
 * without a reload). Hashes, keys and codes only, except the diff's values. Styles: chain.css §5c (.iv-panel).
 *
 * The partial runs in its own scope (a closure), so it can be required in the middle of a host page without touching
 * the host's variables.
 *
 * @var array<string, mixed> $panel IntegrityPanelService::panel() / embed()
 */

(static function (array $panel): void {
$labels = require __DIR__ . '/_labels.php';
$r = $panel['record'];
$state = (string) $r['state'];
$type = (string) $panel['type'];
$full = $panel['mode'] === 'full';
$typeName = $labels['types'][$type] ?? $type;
$name = (string) ($r['label'] ?? '—');
[$stateText, $stateTone] = $labels['states'][$state] ?? [$state, 'muted'];
$block = $r['block_number'] !== null ? number_format((int) $r['block_number']) : null;
$onChain = $r['on_chain'];
$chain = $r['chain'] ?? null;
$codes = array_column($r['findings'], 'code');
$chainDiffers = in_array('chain_commitment_mismatch', $codes, true) || in_array('not_on_chain', $codes, true);
$recomputed = array_key_exists('recomputed', $r) ? $r['recomputed'] : false;
$uid = 'iv-' . substr(hash('sha256', $type . ':' . $panel['id']), 0, 10);
$recordUrl = url('/admin/chain/integrity/' . $type . '/' . $panel['id']);
$anchoredAt = $r['confirmed_at'] !== null ? format_date((string) $r['confirmed_at'], true) : null;
$diff = $r['diff'] ?? null;

/* A 32-byte hash in eight groups of eight (0x first): easier to compare by eye, copied without spaces. */
$groups = static function (?string $hash): string {
    if ($hash === null || $hash === '') {
        return '<span class="muted">None</span>';
    }
    $body = str_starts_with($hash, '0x') ? substr($hash, 2) : $hash;
    $parts = str_split($body, 8);
    $parts[0] = '0x' . $parts[0];

    return '<span class="iv-hash">' . implode('', array_map(static fn (string $p): string => '<span>' . e($p) . '</span>', $parts)) . '</span>';
};
$link = static function (bool $equal, string $text, bool $pending = false): string {
    return '<li class="iv-ladder-link ' . ($equal ? 'is-equal' : ($pending ? 'is-pending' : 'is-differ')) . '">'
        . '<svg class="iv-link-glyph" viewBox="0 0 24 24" aria-hidden="true" focusable="false">'
        . '<path d="M6 9.5 H18 M6 14.5 H18' . ($equal ? '' : ' M15 5 L9 19') . '"/></svg>'
        . '<span class="iv-link-text">' . e($text) . '</span></li>';
};
$show = static function (mixed $value): string {
    return match (true) {
        $value === null => '(empty)',
        is_bool($value) => $value ? 'yes' : 'no',
        is_array($value) => implode(', ', array_map(static fn (mixed $v): string => is_scalar($v) ? (string) $v : (string) json_encode($v), $value)),
        default => (string) $value,
    };
};

[$title, $lead] = match ($state) {
    'match' => [
        $block !== null ? 'Verified against block ' . $block : 'Matches its commitment',
        match (true) {
            ($onChain['checked'] ?? false) => 'The register still hashes to the commitment anchored in block ' . $block
                . ', and the chain still holds it' . (($chain['head_block'] ?? null) !== null ? ' (read just now, at block ' . number_format((int) $chain['head_block']) . ').' : '.'),
            $chain !== null => 'The register still hashes to the commitment anchored in block ' . $block . '. The chain itself could not be read just now.',
            default => 'The register, recomputed just now, still hashes to the commitment anchored in block ' . $block . '.',
        },
    ],
    'pending' => [
        'Awaiting anchor',
        'Nothing has been altered: the register matches a newer commitment, or a change, that is still on its way to the chain.',
    ],
    'mismatch' => [
        $block !== null ? 'Tampered: no longer matches block ' . $block : 'Tampered',
        'The register no longer says what was anchored. The chain cannot be edited, so the difference is proof that the record changed after it was anchored.',
    ],
    default => [
        'Not anchored',
        'This record never reached the chain, so there is no commitment to compare it with.',
    ],
};
$findings = array_values(array_filter($r['findings'], static fn (array $f): bool => $f['code'] !== 'commitment_mismatch' || $diff === null));
?>
<section class="iv-panel is-<?= e($state) ?> iv-panel-<?= $full ? 'full' : 'embed' ?>" aria-labelledby="<?= e($uid) ?>-title"
         data-iv-panel data-iv-state="<?= e($state) ?>" data-iv-fingerprint="<?= e((string) $panel['fingerprint']) ?>">
    <header class="iv-panel-head">
        <?php $seal = ['state' => $state, 'size' => $full ? 'xl' : 'md']; require __DIR__ . '/_seal.php'; ?>
        <div class="iv-panel-copy">
            <p class="iv-panel-kicker"><?= $full ? e($typeName) . ' commitment · recomputed ' . e(substr((string) $panel['checked_at'], 11, 8)) : e($typeName) . ' <span class="ref">' . e($name) . '</span> · on chain' ?></p>
            <h2 class="iv-panel-title" id="<?= e($uid) ?>-title"><?= e($title) ?></h2>
            <p class="iv-panel-lead"><?= e($lead) ?></p>
        </div>
        <span class="badge badge-<?= e($stateTone) ?> badge-lg iv-panel-badge"><?= e($stateText) ?></span>
    </header>

    <?php if ($r['content_hash'] !== null): ?>
        <ol class="iv-ladder" aria-label="The commitment, three ways">
            <?php if ($recomputed !== false): ?>
                <?php
                $same = $recomputed === $r['content_hash'];
                $waiting = !$same && $state === 'pending';
                ?>
                <li class="iv-ladder-row<?= $same ? '' : ($waiting ? ' is-pending' : ' is-bad') ?>">
                    <span class="iv-ladder-label">Recomputed from the register now</span>
                    <?= $recomputed === null ? '<span class="iv-hash-none">Cannot be recomputed</span>' : $groups((string) $recomputed) ?>
                </li>
                <?= $link($same, match (true) {
                    $same => 'identical',
                    $waiting => 'different: the register holds a newer version, still on its way to the chain',
                    default => 'different: the register was changed',
                }, $waiting) ?>
            <?php endif; ?>
            <li class="iv-ladder-row is-anchor">
                <span class="iv-ladder-label">
                    <?= $block !== null ? 'Anchored in block ' . e($block) : 'Commitment queued for the chain' ?>
                    <?php if ($anchoredAt !== null): ?><span class="iv-ladder-when"><?= e($anchoredAt) ?></span><?php endif; ?>
                </span>
                <?= $groups((string) $r['content_hash']) ?>
            </li>
            <?php if ($chain !== null): ?>
                <?php if ($onChain['checked']): ?>
                    <?= $link(!$chainDiffers, $chainDiffers ? 'different: the anchor table disagrees with the chain' : 'identical') ?>
                    <li class="iv-ladder-row is-chain<?= $chainDiffers ? ' is-bad' : '' ?>">
                        <span class="iv-ladder-label">Held on chain now<?php if (($chain['head_block'] ?? null) !== null): ?><span class="iv-ladder-when">read at block <?= e(number_format((int) $chain['head_block'])) ?></span><?php endif; ?></span>
                        <?= $onChain['content_hash'] !== null ? $groups((string) $onChain['content_hash']) : '<span class="iv-hash-none">Nothing under this key</span>' ?>
                    </li>
                <?php else: ?>
                    <li class="iv-ladder-row is-chain is-unread">
                        <span class="iv-ladder-label">Held on chain now</span>
                        <span class="iv-hash-none">Not read: <?= e(str_replace('_', ' ', (string) ($chain['problem'] ?? 'chain unavailable'))) ?>. The comparison above still stands.</span>
                    </li>
                <?php endif; ?>
            <?php endif; ?>
        </ol>
    <?php endif; ?>

    <?php if ($diff !== null && ($diff !== [] || $state === 'mismatch')): ?>
        <div class="iv-diff" aria-labelledby="<?= e($uid) ?>-diff">
            <h3 class="iv-diff-title" id="<?= e($uid) ?>-diff">What changed</h3>
            <?php if ($diff === []): ?>
                <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span>No field of the kept snapshot differs, yet the hashes do: the anchor's own record in POTVMS was altered too. The chain's commitment is the one to trust.</span></p>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table table-keep chain-diff iv-diff-table">
                        <thead>
                        <tr>
                            <th scope="col">Field</th>
                            <th scope="col">At anchor time<?= $anchoredAt !== null ? '<span class="iv-diff-when">' . e($anchoredAt) . '</span>' : '' ?></th>
                            <th scope="col">In the register now</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($diff as $change): ?>
                            <tr>
                                <th scope="row"><span class="chain-code"><?= e($change['field']) ?></span></th>
                                <?php if ($change['withheld'] ?? false): ?>
                                    <td class="chain-diff-was muted" colspan="2">Withheld: an investigative record, which the administrator does not see</td>
                                <?php else: ?>
                                    <td class="chain-diff-was"><?= e($show($change['committed'])) ?></td>
                                    <td class="chain-diff-now"><?= e($show($change['current'])) ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <p class="chain-integrity-note"><?= icon('eye-off') ?><span>The anchored values come from the encrypted snapshot kept when the anchor was made. They are advisory, and shown only here: the proof is the hash. Reports and the audit trail record the field names, never the values.</span></p>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($findings !== [] || ($chain !== null && !$onChain['checked'])): ?>
        <ul class="iv-findings">
            <?php foreach ($findings as $finding): ?>
                <?php $bad = !in_array($finding['code'], ['awaiting_anchor', 'not_anchored_yet', 'status_pending', 'older_schema', 'stand_hash_unblinded'], true); ?>
                <li class="<?= $bad ? 'is-bad' : '' ?>"><?= icon($bad ? 'alert-triangle' : 'clock') ?><span><?= e($labels['finding']($finding)) ?> <span class="chain-code"><?= e($finding['code']) ?></span></span></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <dl class="iv-panel-meta">
        <div><dt>Record key</dt><dd class="chain-hash" title="<?= e((string) $r['key']) ?>"><?= e(substr((string) $r['key'], 0, 8) . '…' . substr((string) $r['key'], -6)) ?></dd></div>
        <div><dt>Transaction</dt><dd class="chain-hash" title="<?= e((string) ($r['tx_hash'] ?? '')) ?>"><?= $r['tx_hash'] !== null ? e(substr((string) $r['tx_hash'], 0, 8) . '…' . substr((string) $r['tx_hash'], -6)) : '—' ?></dd></div>
        <div><dt>Anchored</dt><dd><?= $anchoredAt !== null ? e($anchoredAt) : 'Not yet' ?></dd></div>
        <?php if ($onChain['checked'] && $onChain['status'] !== null): ?>
            <div><dt>Status on chain</dt><dd><?= e(ucfirst(str_replace('_', ' ', (string) $onChain['status']))) ?></dd></div>
        <?php endif; ?>
    </dl>

    <?php if ($panel['demo']): ?>
        <div class="iv-demo<?= $panel['restorable'] ? ' is-restore' : '' ?>">
            <div class="iv-demo-copy">
                <p class="iv-demo-title"><span class="iv-demo-tag">Demo mode</span><?= $panel['restorable'] ? 'Restore the register' : 'Simulate tampering' ?></p>
                <?php if ($panel['restorable']): ?>
                    <p>This tenancy was edited behind POTVMS's back. Restoring puts its <?= e($labels['field']((string) $panel['demo_field'])) ?> back to the value the anchored snapshot holds, and the panel turns green again: the chain never changed.</p>
                <?php elseif ($state === 'mismatch'): ?>
                    <p>This record was changed in a field the demo does not edit, so there is nothing for the demo to restore: a person has to look at it.</p>
                <?php else: ?>
                    <p>Move this tenancy's <?= e($labels['field']((string) $panel['demo_field'])) ?> back <?= e((int) $panel['demo_days']) ?> days with a raw SQL UPDATE, the way someone with direct database access could, without going through POTVMS. Nothing is sent to the chain. Every use is recorded in the audit trail.</p>
                <?php endif; ?>
            </div>
            <?php if ($panel['restorable']): ?>
                <form method="post" action="<?= e(url('/admin/chain/integrity/tenancy/' . $panel['id'] . '/restore')) ?>" class="inline" data-iv-demo="restore">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-primary"><?= icon('refresh') ?>Restore the anchored value</button>
                </form>
            <?php elseif ($state !== 'mismatch'): ?>
                <form method="post" action="<?= e(url('/admin/chain/integrity/tenancy/' . $panel['id'] . '/tamper')) ?>" class="inline" data-iv-demo="tamper">
                    <?= csrf_field() ?>
                    <button type="submit" class="btn btn-danger"><?= icon('alert-triangle') ?>Simulate tampering</button>
                </form>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if (!$full): ?>
        <p class="iv-panel-more"><a class="section-link" href="<?= e($recordUrl) ?>">Open the live comparison with the chain <?= icon('arrow-right') ?></a></p>
    <?php endif; ?>
</section>
<?php
})($panel);
