<?php
/**
 * The Merkle visualiser (docs/CHAIN-ARCHITECTURE.md §8; docs/CHAIN-INTEGRITY.md §7; TC33): one audit entry's proof, for
 * the platform admin and oversight auditors. The verdict first (proven against the root anchored in block N, awaiting
 * its anchor, not batched yet, or failing), then the path as an SVG tree beside the recomputation in words, the entry
 * itself as it is hashed, and where it sits in its batch.
 *
 * public/assets/js/chain/merkle-viz.js recomputes the whole path in the browser from the entry shown here (the vendored
 * keccak, canonical.js and merkle.js), step by step: leaf, hash with its sibling, … root, with a tick when the root
 * equals the anchored one. "Tamper with this entry" flips one character of the entry, in the browser only, and the
 * same recomputation fails. Without JavaScript the page shows the server's recomputation, which is the same.
 *
 * Internal identifiers are masked on screen (never shown, as on the audit log); the record the script hashes keeps
 * them, because they are part of what was hashed.
 *
 * @var bool $enabled
 * @var string $state MerkleVisualiserService::PROVEN|AWAITING_ANCHOR|NOT_BATCHED|ALTERED|INVALID|CHAIN_REJECTS
 * @var array<string, mixed> $proof ProofService::prove() + on_chain
 * @var array<string, mixed> $entry
 * @var array<string, mixed>|null $tree MerklePathLayout::build()
 * @var list<array{kind: string, text: string, hash: string|null, level: int}> $steps
 */

$batch = $proof['batch'];
$anchor = $proof['anchor'];
$block = $anchor['block_number'] ?? null;
$blockText = $block !== null ? number_format((int) $block) : null;
$onChain = $proof['on_chain'];
$levels = $tree['levels'] ?? 0;
$siblings = count($proof['proof']);
$short = static fn (?string $hash, int $head = 10, int $tail = 8): string => $hash === null ? '—' : substr($hash, 0, $head) . '…' . substr($hash, -$tail);
$script = static function (string $path): string {
    $file = dirname(__DIR__, 4) . '/public/assets/' . $path;

    return asset($path) . (is_file($file) ? '?v=' . filemtime($file) : '');
};
$chainWords = match (true) {
    $onChain['checked'] && $onChain['verified'] === true => 'The chain agrees: AuditAnchor.verifyEntry(leaf, proof, root) answered true.',
    $onChain['checked'] => 'The chain disagrees: AuditAnchor.verifyEntry(leaf, proof, root) answered false.',
    $onChain['reason'] === 'chain_disabled' => 'The chain was not asked: the blockchain layer is switched off.',
    $onChain['reason'] === 'not_batched' => 'The chain has nothing to answer yet.',
    default => 'The chain could not be asked just now (' . str_replace('_', ' ', (string) $onChain['reason']) . '); the recomputation above still stands.',
};
[$sealState, $badgeText, $badgeTone, $title, $lead] = match ($state) {
    'proven' => ['match', 'Proven', 'success',
        'This entry is in the audit trail anchored in block ' . $blockText . '.',
        'Its leaf, recomputed from the entry as stored now, and the ' . $siblings . ' sibling ' . ($siblings === 1 ? 'hash' : 'hashes')
            . ' of its path lead to ' . ($onChain['checked'] ? 'the root the chain holds.' : 'the batch root anchored in block ' . $blockText . '.')],
    'awaiting_anchor' => ['pending', 'Awaiting anchor', 'warning',
        'Batched, awaiting its anchor.',
        'The entry is in batch ' . number_format((int) $batch['from_seq']) . '–' . number_format((int) $batch['to_seq'])
            . ' and its path leads to the batch root, but that root is not confirmed on chain yet. It is sent by the anchor-chain job.'],
    'not_batched' => ['pending', 'Not batched yet', 'warning',
        'Not yet in an anchored batch.',
        $enabled
            ? 'Entries are collected into a Merkle batch every few minutes while the blockchain layer is on. This entry’s proof appears here once its batch is built and anchored.'
            : 'The blockchain layer is switched off, so audit entries are not being collected into anchored batches.'],
    'altered' => ['mismatch', 'Altered', 'danger',
        'This entry was altered after it was batched.',
        'Recomputed from the row as stored now, its leaf is ' . $short($proof['leaf']) . ', not the leaf ' . $short($proof['stored_leaf'])
            . ' batched at the time, so its path no longer leads to the anchored root. The append-only trail was edited behind its triggers.'],
    'invalid' => ['mismatch', 'Does not verify', 'danger',
        'The stored proof does not lead to the root.',
        'The entry hashes to its batched leaf, but the stored path of sibling hashes does not reach the batch root: the proof itself was changed.'],
    default => ['mismatch', 'Chain disagrees', 'danger',
        'The chain does not accept this root.',
        'The path leads to the batch root here, but AuditAnchor.verifyEntry answered false: the root was voided on chain, or it belongs to another chain instance.'],
};
if ($state === 'proven' && !$onChain['checked']) {
    // The chain was not asked (switched off, or not reachable just now): the path leads to the root POTVMS stored,
    // which is not the same claim as "proven on chain" (review P1-6), so the verdict stays neutral.
    [$sealState, $badgeText, $badgeTone, $title, $lead] = ['empty', 'Matches the stored root', 'muted',
        'This entry matches the batch root stored in POTVMS.',
        'Its leaf, recomputed from the entry as stored now, and the ' . $siblings . ' sibling ' . ($siblings === 1 ? 'hash' : 'hashes')
            . ' of its path lead to the batch root POTVMS recorded' . ($blockText !== null ? ' for block ' . $blockText : '')
            . '. The chain was not asked, so this does not by itself show that the root is on chain.'];
}
// Where the anchored root the recomputation ends at comes from (review P3-21).
$rootSource = match (true) {
    $block === null => null,
    $onChain['checked'] && $onChain['verified'] === true => 'The anchored root was read from AuditAnchor at block ' . $blockText
        . ': the contract confirmed it holds this root when the page was built (AuditAnchor.verifyEntry, an eth_call).',
    $onChain['checked'] => 'The root POTVMS recorded for block ' . $blockText . ' was put to AuditAnchor, which did not accept it.',
    default => 'The root shown is the one POTVMS recorded for the anchor in block ' . $blockText
        . '; the chain was not read for this page, so AuditAnchor did not confirm it.',
};
?>
<div class="page-header">
    <div>
        <h1>Audit entry proof</h1>
        <p class="muted mb-0"><?= e($entry['action_label']) ?> · <code class="ws-audit-code"><?= e($entry['action']) ?></code> · <?= e(format_date($entry['created_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/audit')) ?>"><?= icon('arrow-left') ?>Audit log</a>
    </div>
</div>

<section class="iv-panel is-<?= e($sealState) ?> mv-hero" aria-labelledby="mv-title">
    <header class="iv-panel-head">
        <?php $seal = ['state' => $sealState, 'size' => 'xl']; require __DIR__ . '/../integrity/_seal.php'; ?>
        <div class="iv-panel-copy">
            <p class="iv-panel-kicker">Merkle proof · audit entry</p>
            <h2 class="iv-panel-title" id="mv-title"><?= e($title) ?></h2>
            <p class="iv-panel-lead"><?= e($lead) ?></p>
        </div>
        <span class="badge badge-<?= e($badgeTone) ?> badge-lg iv-panel-badge"><?= e($badgeText) ?></span>
    </header>
    <?php if (!$enabled): ?>
        <p class="chain-message mt-3"><?= icon('info') ?><span>The blockchain layer is switched off. What is shown is checked against the batch root stored in POTVMS only; nothing was read from a chain.</span></p>
    <?php endif; ?>
    <?php if ($batch !== null): ?>
        <dl class="iv-panel-meta mv-facts">
            <div><dt>Batch</dt><dd>Entries <?= e(number_format((int) $batch['from_seq'])) ?>–<?= e(number_format((int) $batch['to_seq'])) ?></dd></div>
            <div><dt>Position</dt><dd><?= e(number_format((int) $proof['leaf_index'] + 1)) ?> of <?= e(number_format((int) $batch['leaf_count'])) ?></dd></div>
            <div><dt>Anchored</dt><dd><?= $blockText !== null ? 'Block ' . e($blockText) : 'Not yet' ?></dd></div>
            <div><dt>Transaction</dt><dd class="chain-hash" title="<?= e((string) ($anchor['tx_hash'] ?? '')) ?>"><?= e($short($anchor['tx_hash'] ?? null, 10, 6)) ?></dd></div>
        </dl>
        <p class="mv-chain-answer<?= $onChain['checked'] && $onChain['verified'] === false ? ' is-bad' : ($onChain['checked'] ? ' is-good' : '') ?>">
            <?= icon($onChain['checked'] ? ($onChain['verified'] ? 'check-circle' : 'x-circle') : 'info') ?>
            <span><?= e($chainWords) ?><?php if ($onChain['contract'] !== null): ?> <span class="mv-contract">AuditAnchor <span class="chain-hash"><?= e($short($onChain['contract'], 8, 6)) ?></span></span><?php endif; ?></span>
        </p>
    <?php endif; ?>
</section>

<?php if ($tree !== null): ?>
    <div class="dash mv-dash">
        <section class="card span-8 mv-proof" aria-labelledby="mv-proof-title"
                 data-mv
                 data-mv-entry="<?= e((string) json_encode($entry['record'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) ?>"
                 data-mv-proof="<?= e((string) json_encode($proof['proof'])) ?>"
                 data-mv-index="<?= e((string) $proof['leaf_index']) ?>"
                 data-mv-count="<?= e((string) $batch['leaf_count']) ?>"
                 data-mv-root="<?= e((string) $proof['root']) ?>"
                 data-mv-block="<?= e((string) ($block ?? '')) ?>">
            <div class="section-head">
                <div>
                    <h2 id="mv-proof-title">The path to the root</h2>
                    <p class="muted"><?= e($levels) ?> <?= $levels === 1 ? 'level' : 'levels' ?> from the entry to the root. Pairs are sorted before hashing, as OpenZeppelin MerkleProof and the chain do.</p>
                </div>
            </div>
            <div class="mv-controls" data-mv-controls hidden>
                <button type="button" class="btn btn-primary btn-small" data-mv-replay><?= icon('refresh') ?>Recompute step by step</button>
                <button type="button" class="btn btn-small mv-tamper" data-mv-tamper aria-pressed="false"><?= icon('alert-triangle') ?>Tamper with this entry</button>
                <span class="mv-controls-note">In your browser only: nothing is sent or saved.</span>
            </div>
            <p class="mv-result" data-mv-result aria-live="polite" hidden></p>
            <div class="mv-figure">
                <?php $mvState = $state; require __DIR__ . '/_tree.php'; ?>
            </div>
            <ul class="mv-legend" aria-label="Legend">
                <li><span class="mv-key is-leaf" aria-hidden="true"></span>The entry's leaf</li>
                <li><span class="mv-key is-path" aria-hidden="true"></span>Recomputed</li>
                <li><span class="mv-key is-sibling" aria-hidden="true"></span>Sibling from the stored proof</li>
                <li><span class="mv-key is-root" aria-hidden="true"></span>Root</li>
            </ul>
        </section>

        <section class="card span-4 mv-steps-card" aria-labelledby="mv-steps-title">
            <div class="section-head">
                <div>
                    <h2 id="mv-steps-title">The recomputation</h2>
                    <p class="muted" data-mv-where>By the server, from the entry as stored now.</p>
                </div>
            </div>
            <ol class="mv-steps">
                <?php foreach ($steps as $i => $step): ?>
                    <li class="mv-step is-<?= e($step['kind']) ?> is-done" data-mv-steprow="<?= e((string) $i) ?>">
                        <span class="mv-step-text"><?= e($step['text']) ?></span>
                        <span class="mv-step-hash chain-hash" data-mv-stephash><?= e($step['hash'] ?? '') ?></span>
                    </li>
                <?php endforeach; ?>
            </ol>
        </section>
    </div>
<?php endif; ?>

<div class="dash">
    <section class="card <?= $batch !== null ? 'span-8' : 'span-12' ?> mv-entry" aria-labelledby="mv-entry-title">
        <div class="section-head">
            <div>
                <h2 id="mv-entry-title">The entry, as it is hashed</h2>
                <p class="muted">Every column of the audit row, in canonical order (RCS-1)<?= $entry['bytes'] !== null ? ': ' . e(number_format((int) $entry['bytes'])) . ' bytes' : '' ?>. Internal identifiers are part of the hash but never shown.</p>
            </div>
        </div>
        <?php if ($entry['fields'] === []): ?>
            <p class="chain-message is-bad"><?= icon('alert-triangle') ?><span>The stored row can no longer be encoded as a canonical record, so it has no leaf.</span></p>
        <?php else: ?>
            <div class="table-wrap">
                <table class="table table-keep mv-fields">
                    <thead><tr><th scope="col">Field</th><th scope="col">Value</th></tr></thead>
                    <tbody>
                    <?php foreach ($entry['fields'] as $field): ?>
                        <tr data-mv-field="<?= e($field['field']) ?>">
                            <th scope="row"><span class="chain-code"><?= e($field['field']) ?></span></th>
                            <td class="mv-value is-<?= e($field['kind']) ?>" data-mv-value><?= e($field['value']) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if ($entry['canonical_masked'] !== null): ?>
                <details class="details-flush mv-bytes">
                    <summary>Show the canonical bytes</summary>
                    <pre class="chain-message-box" data-mv-bytes><?= e($entry['canonical_masked']) ?></pre>
                    <p class="muted small mb-0">Internal identifiers are shown here as [id]. keccak256 of these bytes, with the identifiers in place, is the leaf.</p>
                </details>
            <?php endif; ?>
        <?php endif; ?>
    </section>

    <?php if ($batch !== null): ?>
        <?php $pct = $batch['leaf_count'] > 0 ? round(((int) $proof['leaf_index'] + 0.5) / (int) $batch['leaf_count'] * 100, 2) : 0; ?>
        <section class="card span-4 mv-batch" aria-labelledby="mv-batch-title">
            <div class="section-head"><div><h2 id="mv-batch-title">Its place in the batch</h2></div></div>
            <figure class="mv-position">
                <svg class="mv-position-svg" width="100%" height="36" role="img" aria-label="<?= e('Entry ' . number_format((int) $proof['leaf_index'] + 1) . ' of ' . number_format((int) $batch['leaf_count']) . ' in the batch') ?>" focusable="false">
                    <rect class="mv-position-track" x="0" y="14" width="100%" height="8" rx="4"/>
                    <line class="mv-position-mark" x1="<?= e((string) $pct) ?>%" y1="6" x2="<?= e((string) $pct) ?>%" y2="30"/>
                    <circle class="mv-position-dot" cx="<?= e((string) $pct) ?>%" cy="18" r="6"/>
                </svg>
                <figcaption class="mv-position-scale"><span>1</span><span><?= e(number_format((int) $batch['leaf_count'])) ?></span></figcaption>
            </figure>
            <dl class="dl mv-batch-facts">
                <div><dt>Position</dt><dd><?= e(number_format((int) $proof['leaf_index'] + 1)) ?> of <?= e(number_format((int) $batch['leaf_count'])) ?></dd></div>
                <div><dt>Sequence</dt><dd><?= e(number_format((int) $proof['seq'])) ?> (batch <?= e(number_format((int) $batch['from_seq'])) ?>–<?= e(number_format((int) $batch['to_seq'])) ?>)</dd></div>
                <div><dt>Batch</dt><dd><?= e(ucfirst((string) $batch['status'])) ?><?= $batch['anchored_at'] !== null ? ', ' . e(format_date((string) $batch['anchored_at'], true)) : '' ?></dd></div>
                <div><dt>Root</dt><dd class="chain-hash" title="<?= e((string) $proof['root']) ?>"><?= e($short($proof['root'])) ?></dd></div>
                <div><dt>Leaf</dt><dd class="chain-hash" title="<?= e((string) $proof['leaf']) ?>"><?= e($short($proof['leaf'])) ?></dd></div>
            </dl>
            <?php if ($rootSource !== null): ?>
                <p class="muted small" data-mv-root-source><?= e($rootSource) ?></p>
            <?php endif; ?>
            <p class="muted small mb-0">A proof shows that the entry belongs to the batch, not where: the integrity check recomputes the whole batch, all <?= e(number_format((int) $batch['leaf_count'])) ?> entries in order, against the root and count on chain.</p>
        </section>
    <?php endif; ?>
</div>

<?php if ($tree !== null): ?>
    <?php foreach (['js/vendor/sha3.min.js', 'js/chain/canonical.js', 'js/chain/merkle.js', 'js/chain/merkle-viz.js'] as $asset): ?>
        <script src="<?= e($script($asset)) ?>" defer></script>
    <?php endforeach; ?>
<?php endif; ?>
