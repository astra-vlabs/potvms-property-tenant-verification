<?php
/**
 * One transaction in the block explorer (chain/explorer/_block.php and the search results): who sent it, what it
 * did in words, its hash, target contract, gas and anchor, and each decoded POTVMS event with its arguments.
 * Honest labels: an imported record (pre-chain, §2 C10), a demo re-enactment (a published development key, §15
 * F1), a transaction POTVMS never prepared (an anomaly).
 *
 * @var array<string, mixed> $tx ChainExplorerService::transaction() (+ block, time from a search)
 */

use App\Core\Chart;
use App\Services\Chain\ChainEventDescriber;

$shortHash = static fn (?string $h, int $a = 10, int $b = 8): string => $h === null ? '—' : ChainEventDescriber::short($h, $a, $b);
$statusTone = ['success' => 'success', 'reverted' => 'danger', 'failed' => 'danger', 'unknown' => 'muted'][$tx['status']] ?? 'muted';
$from = $tx['from'];
?>
<li class="explorer-tx is-<?= e($tx['status']) ?>">
    <div class="explorer-tx-head">
        <span class="explorer-tx-icon" aria-hidden="true"><?= icon($tx['status'] === 'success' ? 'arrow-up-right' : ($tx['status'] === 'unknown' ? 'minus' : 'x')) ?></span>
        <p class="explorer-tx-sentence">
            <?php if ($tx['events'] !== []): ?>
                <?php $sentenceEvent = $tx['events'][0]; require __DIR__ . '/_sentence.php'; ?>
                <?php if (count($tx['events']) > 1): ?><span class="explorer-tx-more">and <?= e(count($tx['events']) - 1) ?> more <?= count($tx['events']) === 2 ? 'event' : 'events' ?></span><?php endif; ?>
            <?php else: ?>
                <?= e($tx['summary']) ?>
            <?php endif; ?>
        </p>
        <span class="explorer-tx-badges">
            <span class="badge badge-<?= e($statusTone) ?>"><?= e($tx['status_text']) ?></span>
            <?php if ($tx['flags']['imported']): ?><span class="badge badge-muted">Imported record (pre-chain)</span><?php endif; ?>
            <?php if ($tx['flags']['demo']): ?><span class="badge badge-info">Demo re-enactment</span><?php endif; ?>
            <?php if ($tx['flags']['unprepared']): ?><span class="badge badge-danger">Not prepared by POTVMS</span><?php endif; ?>
        </span>
    </div>
    <dl class="explorer-tx-facts">
        <div class="explorer-tx-fact-wide"><dt>Transaction</dt><dd class="chain-hash"><?= e($tx['hash']) ?></dd></div>
        <?php if (isset($tx['block'])): ?>
            <div><dt>Block</dt><dd><a href="<?= e(url('/admin/chain/explorer', ['query' => (string) $tx['block']])) ?>"><?= e(number_format((int) $tx['block'])) ?></a><?php if (($tx['time'] ?? null) !== null): ?><span><?= e($tx['time']) ?></span><?php endif; ?></dd></div>
        <?php endif; ?>
        <div>
            <dt>From</dt>
            <dd>
                <?php if ($from === null): ?>
                    <span class="muted">Unknown</span>
                <?php else: ?>
                    <a href="<?= e(url('/admin/chain/explorer', ['query' => $from['address']])) ?>"><?= e($from['text']) ?></a>
                    <span><span class="chain-hash"><?= e($shortHash($from['address'], 6, 4)) ?></span><?= $from['role'] !== null ? ' · ' . e($from['role']) : '' ?></span>
                <?php endif; ?>
            </dd>
        </div>
        <div><dt>To</dt><dd><?= $tx['contract'] !== null ? e($tx['contract']) : ($tx['to'] !== null ? '<span class="chain-hash">' . e($shortHash($tx['to'], 6, 4)) . '</span>' : '<span class="muted">Contract creation</span>') ?></dd></div>
        <div><dt>Gas used</dt><dd><?= $tx['gas_used'] !== null ? e(Chart::number((int) $tx['gas_used'])) : '<span class="muted">Not in the index</span>' ?></dd></div>
        <div>
            <dt>Anchor</dt>
            <dd>
                <?php if ($tx['anchor'] === null): ?>
                    <span class="muted">None: POTVMS did not prepare it</span>
                <?php else: ?>
                    <?= e($tx['anchor']['action']) ?><span><?= $tx['anchor']['path'] === 'A' ? 'signed in a person\'s wallet' : 'signed by the system' ?> · <?= e($tx['anchor']['status']) ?></span>
                <?php endif; ?>
            </dd>
        </div>
        <?php if (($tx['error'] ?? null) !== null): ?>
            <div class="explorer-tx-fact-wide"><dt>Reason</dt><dd><span class="chain-code"><?= e((string) $tx['error']) ?></span></dd></div>
        <?php endif; ?>
    </dl>
    <?php if ($tx['events'] !== []): ?>
        <ol class="explorer-events" aria-label="Decoded events">
            <?php foreach ($tx['events'] as $event): ?>
                <li class="explorer-event<?= $event['tone'] !== '' ? ' is-' . e($event['tone']) : '' ?>">
                    <p class="explorer-event-head"><span class="explorer-event-name"><?= e($event['contract']) ?>.<strong><?= e($event['event']) ?></strong></span><span class="explorer-event-text"><?= e($event['text']) ?></span></p>
                    <?php if ($event['facts'] !== []): ?>
                        <dl class="explorer-event-args">
                            <?php foreach ($event['facts'] as $fact): ?>
                                <div>
                                    <dt><?= e($fact['name']) ?></dt>
                                    <?php if ($fact['kind'] === 'address'): ?>
                                        <dd><span class="chain-hash"><?= e($fact['value']) ?></span><?php if (($fact['who'] ?? null) !== null): ?><span class="explorer-event-who"><?= e((string) $fact['who']) ?></span><?php endif; ?></dd>
                                    <?php else: ?>
                                        <dd<?= $fact['kind'] === 'hash' ? ' class="chain-hash"' : '' ?>><?= e($fact['value']) ?></dd>
                                    <?php endif; ?>
                                </div>
                            <?php endforeach; ?>
                        </dl>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>
    <?php endif; ?>
</li>
