<?php
/**
 * The live part of the provenance timeline (chain.css §5a): the summary, the steps and the key. Rendered inside
 * chain/provenance/_timeline.php and, on its own, by GET /chain/provenance/{type}/{id} so provenance.js can swap it
 * in place when a step settles. It reads nothing but $provenance.
 *
 * Each step is one <li>: the step and its record (left, or on top in a narrow block), the rail (an SVG node and the
 * SVG segment to the next step), and what the chain recorded: who signed it by role, the block, the short
 * transaction hash, the time, a note, and an expandable <details> with the full transaction hash, the block, the
 * gas used, the contract, the event, the exact committed hash and the record key. No JavaScript is needed to read
 * any of it. Colour always comes with a word: a pill for every state that is not "signed on chain".
 *
 * @var array<string, mixed> $provenance ProvenanceService::certificate() / tenancy() / property()
 */

$pvNodes = $provenance['nodes'];
$pvSummary = $provenance['summary'];
$pvRecords = $provenance['records'];
$pvShort = static fn (?string $hex): string => $hex === null ? '—' : substr($hex, 0, 6) . '…' . substr($hex, -4);
$pvWord = ['property' => 'Property', 'tenancy' => 'Tenancy', 'certificate' => 'Certificate'];
$pvRecordLine = static function (string $record) use ($pvRecords, $pvWord): string {
    if ($record === 'integrity') {
        return 'Every record above';
    }
    $label = $pvRecords[$record]['label'] ?? null;

    return ($pvWord[$record] ?? ucfirst($record)) . ($label !== null && $label !== '' ? ' · ' . $label : '');
};
$pvGlyphs = [
    'check' => '<path class="pv-glyph" d="M11.4 16.3l3.1 3.1 6.1-6.6"/>',
    'both' => '<circle class="pv-glyph" cx="13.4" cy="16" r="3.4"/><circle class="pv-glyph" cx="18.6" cy="16" r="3.4"/>',
    'import' => '<path class="pv-glyph" d="M16 10.6v6.8M13 14.4l3 3 3-3M11.2 21.2h9.6"/>',
    'clock' => '<circle class="pv-glyph" cx="16" cy="16" r="5.4"/><path class="pv-glyph" d="M16 13.1v3.1l2.1 1.4"/>',
    'cross' => '<path class="pv-glyph" d="M12.6 12.6l6.8 6.8M19.4 12.6l-6.8 6.8"/>',
    'shield' => '<path class="pv-glyph" d="M16 10.1l5 1.9v3.7c0 3-2 5.2-5 6.2-3-1-5-3.2-5-6.2V12z"/><path class="pv-glyph" d="M13.8 16.2l1.6 1.6 2.9-3.1"/>',
    'alert' => '<path class="pv-glyph" d="M16 11.4v5.6M16 20.4v.2"/>',
    'dash' => '<path class="pv-glyph" d="M12.4 16h7.2"/>',
];
$pvDot = static function (string $glyph, string $class = 'pv-dot') use ($pvGlyphs): string {
    return '<svg class="' . e($class) . '" viewBox="0 0 32 32" width="32" height="32" aria-hidden="true" focusable="false">'
        . '<circle class="pv-halo" cx="16" cy="16" r="14.5"/><circle class="pv-disc" cx="16" cy="16" r="11"/>'
        . ($pvGlyphs[$glyph] ?? $pvGlyphs['check']) . '</svg>';
};
$pvGlyphOf = static fn (array $node): string => match ($node['state']) {
    'confirmed' => $node['both_parties'] ? 'both' : 'check',
    'imported' => 'import',
    'pending', 'derived' => 'clock',
    'failed' => 'cross',
    'verified' => 'shield',
    'mismatch' => 'alert',
    default => 'dash',
};
// A pill for every state that is not "signed on chain", so colour never carries the meaning alone.
$pvPill = static fn (array $node): ?array => match ($node['state']) {
    'imported' => ['badge-muted', 'Pre-chain history'],
    'pending' => ['badge-warning', ['signing' => 'Awaiting a signature', 'pending' => 'Sent, not mined yet', 'awaiting' => 'Waiting'][$node['stage'] ?? ''] ?? 'Queued'],
    'failed' => ['badge-danger', 'Not anchored'],
    'derived' => ['badge-muted', 'No transaction'],
    'verified' => ['badge-success', 'Hashes match'],
    'mismatch' => ['badge-danger', 'Mismatch'],
    'unchecked' => ['badge-muted', 'Not checked'],
    default => null,
};
$pvStateWord = [
    'confirmed' => 'Signed on chain',
    'imported' => 'Imported on chain',
    'pending' => 'On its way',
    'failed' => 'Not anchored',
    'derived' => 'Computed by the contract',
    'verified' => 'Verified',
    'mismatch' => 'Mismatch',
    'unchecked' => 'Not checked',
];
$pvStates = array_values(array_unique(array_column($pvNodes, 'state')));
$pvAttestation = [
    'two_party' => 'Two-party',
    'imported' => 'Imported (pre-chain)',
    'proposed' => 'Awaiting the tenant',
    'none' => 'Not on chain',
][$pvSummary['attestation']] ?? '—';
$pvIntegrity = [
    'verified' => 'Hashes match',
    'mismatch' => 'Mismatch',
    'pending' => 'Waiting for an anchor',
    'unchecked' => 'Not checked yet',
][$pvSummary['integrity'] ?? ''] ?? 'Nothing on chain yet';
?>
<div class="pv-live" data-pv-live data-pv-signature="<?= e($provenance['signature']) ?>" data-pv-pending="<?= $provenance['pending'] ? '1' : '0' ?>">
    <dl class="pv-sum">
        <div>
            <dt>Steps on chain</dt>
            <dd><?= e((string) $pvSummary['steps']) ?><?php if ($pvSummary['pending'] > 0): ?><span class="pv-sum-sub"> · <?= e((string) $pvSummary['pending']) ?> on the way</span><?php endif; ?></dd>
        </div>
        <div>
            <dt>Blocks</dt>
            <dd><?php if ($pvSummary['first_block'] === null): ?>—<?php elseif ($pvSummary['first_block'] === $pvSummary['latest_block']): ?><?= e(number_format((int) $pvSummary['first_block'])) ?><?php else: ?><?= e(number_format((int) $pvSummary['first_block'])) ?> <span class="pv-sum-arrow" aria-label="to">→</span> <?= e(number_format((int) $pvSummary['latest_block'])) ?><?php endif; ?></dd>
        </div>
        <div>
            <?php if ($provenance['type'] === 'property'): ?>
                <dt>Council endorsement</dt>
                <dd><?= $pvSummary['endorsed'] ? 'Endorsed on chain' : 'Not endorsed yet' ?></dd>
            <?php else: ?>
                <dt>Tenancy attestation</dt>
                <dd><?= e($pvAttestation) ?></dd>
            <?php endif; ?>
        </div>
        <div>
            <dt>Integrity</dt>
            <dd><?= e($pvIntegrity) ?></dd>
        </div>
    </dl>

    <?php if (!$provenance['available']): ?>
        <p class="chain-message pv-notice" role="status"><?= icon('info') ?><span>The contracts are not deployed on the configured chain, so nothing can be confirmed yet. POTVMS keeps every step queued meanwhile.</span></p>
    <?php elseif ($provenance['chain_reachable'] === false): ?>
        <p class="chain-message pv-notice" role="status"><?= icon('info') ?><span>The chain node is not answering right now. This is what the indexer last confirmed; steps on their way wait and are sent when it is back.</span></p>
    <?php endif; ?>

    <?php if ($pvNodes === []): ?>
        <div class="pv-empty">
            <?= $pvDot('dash', 'pv-dot pv-empty-dot') ?>
            <p><strong>Nothing about this record is on the chain yet.</strong> It was recorded before the blockchain layer, or its first step has not been prepared. POTVMS keeps it, and its lifecycle, as before.</p>
        </div>
    <?php else: ?>
        <ol class="pv-list" aria-label="Chain of custody, oldest first">
            <?php foreach ($pvNodes as $pvI => $pvNode): ?>
                <?php
                $pvClasses = ['pv-node', 'is-' . $pvNode['state'], 'pv-rec-' . $pvNode['record'], 'pv-d' . min($pvI + 1, 12)];
                if ($pvNode['both_parties']) {
                    $pvClasses[] = 'is-both';
                }
                if ($pvNode['line'] === 'faint') {
                    $pvClasses[] = 'pv-line-faint';
                }
                if ($pvNode['last']) {
                    $pvClasses[] = 'is-last';
                }
                $pvBadge = $pvPill($pvNode);
                $pvHeadId = 'pv-step-' . substr(sha1($provenance['type'] . $provenance['id'] . $pvNode['id']), 0, 10);
                ?>
                <li class="<?= e(implode(' ', $pvClasses)) ?>" data-pv-node="<?= e($pvNode['id']) ?>" data-pv-state="<?= e($pvNode['state']) ?>">
                    <div class="pv-when">
                        <h3 class="pv-step" id="<?= e($pvHeadId) ?>"><span class="sr-only"><?= e($pvStateWord[$pvNode['state']] ?? '') ?>: </span><?= e($pvNode['title']) ?></h3>
                        <p class="pv-rec"><?= e($pvNode['subject'] ?? $pvRecordLine((string) $pvNode['record'])) ?></p>
                    </div>
                    <div class="pv-rail" aria-hidden="true">
                        <?= $pvDot($pvGlyphOf($pvNode)) ?>
                        <?php if (!$pvNode['last']): ?>
                            <svg class="pv-line" viewBox="0 0 2 100" preserveAspectRatio="none" aria-hidden="true" focusable="false"><line x1="1" y1="0" x2="1" y2="100" pathLength="1" vector-effect="non-scaling-stroke"/></svg>
                        <?php endif; ?>
                    </div>
                    <div class="pv-body">
                        <p class="pv-actor">
                            <span><?= e($pvNode['actor']['label']) ?></span>
                            <?php if ($pvBadge !== null): ?><span class="badge <?= e($pvBadge[0]) ?>"><?= e($pvBadge[1]) ?></span><?php endif; ?>
                            <?php if ($pvNode['both_parties']): ?><span class="pv-both"><?= icon('users', 'icon-sm') ?>Both parties signed</span><?php endif; ?>
                            <?php if ($pvNode['reenactment']): ?><span class="badge badge-plain pv-demo">Demo re-enactment</span><?php endif; ?>
                        </p>
                        <p class="pv-meta">
                            <?php if ($pvNode['block_number'] !== null): ?>
                                <span>Block <?= e(number_format((int) $pvNode['block_number'])) ?></span>
                            <?php endif; ?>
                            <?php if ($pvNode['tx_hash'] !== null): ?>
                                <span class="pv-tx" title="<?= e($pvNode['tx_hash']) ?>"><?= e($pvShort($pvNode['tx_hash'])) ?></span>
                            <?php endif; ?>
                            <?php if ($pvNode['time'] !== null): ?>
                                <span class="pv-at"><?= $pvNode['kind'] === 'anchor' && $pvNode['state'] === 'pending' ? 'Prepared ' : ($pvNode['kind'] === 'integrity' ? 'Checked ' : '') ?><time datetime="<?= e(str_replace(' ', 'T', (string) $pvNode['time'])) ?>"><?= e(format_date($pvNode['time'], true)) ?></time></span>
                            <?php endif; ?>
                        </p>
                        <?php if ($pvNode['note'] !== null): ?>
                            <p class="pv-note"><?= e($pvNode['note']) ?></p>
                        <?php endif; ?>
                        <?php if ($pvNode['details'] !== []): ?>
                            <details class="details-flush pv-details">
                                <summary><?= $pvNode['kind'] === 'integrity' ? 'What was checked' : ($pvNode['kind'] === 'derived' ? 'How the contract knows' : 'Transaction details') ?></summary>
                                <dl class="pv-dl">
                                    <?php foreach ($pvNode['details'] as $pvFact): ?>
                                        <?php $pvFactClass = trim(($pvFact['hash'] ? 'is-hash' : '') . (($pvFact['lead'] ?? false) ? ' is-lead' : '')); ?>
                                        <div<?= $pvFactClass !== '' ? ' class="' . e($pvFactClass) . '"' : '' ?>><dt><?= e($pvFact['label']) ?></dt><dd><?= e($pvFact['value']) ?></dd></div>
                                    <?php endforeach; ?>
                                    <?php if ($pvNode['kind'] === 'integrity' && ($pvNode['viewer_admin'] ?? false)): ?>
                                        <div class="pv-dl-links">
                                            <dt>Against the chain</dt>
                                            <dd>
                                                <?php foreach (array_keys($pvNode['records'] ?? []) as $pvType): ?>
                                                    <a href="<?= e(url('/admin/chain/integrity/' . $pvType . '/' . $pvRecords[$pvType]['id'])) ?>"><?= e($pvWord[$pvType] ?? $pvType) ?></a>
                                                <?php endforeach; ?>
                                            </dd>
                                        </div>
                                    <?php endif; ?>
                                </dl>
                            </details>
                        <?php endif; ?>
                    </div>
                </li>
            <?php endforeach; ?>
        </ol>

        <ul class="pv-key" aria-label="Key">
            <?php foreach (['confirmed' => ['check', 'Signed on chain'], 'both' => ['both', 'Both parties signed'], 'imported' => ['import', 'Imported (pre-chain)'], 'pending' => ['clock', 'On its way'], 'derived' => ['clock', 'Computed by the contract, no transaction'], 'failed' => ['cross', 'Not anchored'], 'verified' => ['shield', 'Integrity verified'], 'mismatch' => ['alert', 'Integrity mismatch']] as $pvKey => [$pvKeyGlyph, $pvKeyText]): ?>
                <?php
                $pvShown = $pvKey === 'both'
                    ? in_array(true, array_column($pvNodes, 'both_parties'), true)
                    : in_array($pvKey, $pvStates, true);
                ?>
                <?php if ($pvShown): ?>
                    <li class="is-<?= e($pvKey === 'both' ? 'confirmed is-both' : $pvKey) ?>"><?= $pvDot($pvKeyGlyph, 'pv-dot pv-key-dot') ?><span><?= e($pvKeyText) ?></span></li>
                <?php endif; ?>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>
</div>
