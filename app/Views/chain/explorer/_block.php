<?php
/**
 * One block in the block explorer: a row that opens to its facts and transactions (chain/explorer/_tx.php). The same
 * partial renders the page and each new block the page's poll brings (ChainExplorerController::blocks), so both
 * paths are one markup. Without JavaScript it is a plain <details>.
 *
 * @var array<string, mixed> $block ChainExplorerService::block()
 * @var bool $open whether it starts open (a block a search named)
 */

use App\Core\Chart;

$open ??= false;
$flags = ['imported' => false, 'demo' => false, 'unprepared' => false, 'failed' => false];
foreach ($block['txs'] as $blockTx) {
    foreach ($blockTx['flags'] as $flag => $on) {
        $flags[$flag] = $flags[$flag] || $on;
    }
    $flags['failed'] = $flags['failed'] || in_array($blockTx['status'], ['reverted', 'failed'], true);
}
?>
<li class="explorer-block<?= $block['tx_count'] === 0 ? ' is-empty' : '' ?>" data-block="<?= e((int) $block['number']) ?>">
    <details class="explorer-block-details"<?= $open ? ' open' : '' ?>>
        <summary class="explorer-block-summary">
            <span class="explorer-block-cube" aria-hidden="true"><?= icon('cube') ?></span>
            <span class="explorer-block-number"><span class="sr-only">Block </span><?= e(number_format((int) $block['number'])) ?></span>
            <span class="explorer-block-main">
                <span class="explorer-block-line">
                    <?php if ($block['lead'] !== null): ?><?php $sentenceEvent = $block['lead']; require __DIR__ . '/_sentence.php'; ?><?php else: ?><?= e((string) $block['summary']) ?><?php endif; ?>
                    <?php if ((int) $block['more'] > 0): ?><span class="explorer-block-more">+<?= e((int) $block['more']) ?> more</span><?php endif; ?>
                </span>
                <span class="explorer-block-meta">
                    <?php if ($block['time'] !== null): ?><time datetime="<?= e((string) $block['iso']) ?>" data-explorer-time="<?= e((int) $block['timestamp']) ?>"><?= e($block['day'] . ', ' . $block['time']) ?></time><?php endif; ?>
                    <span><?= e($block['tx_count'] === 1 ? '1 transaction' : Chart::number((int) $block['tx_count']) . ' transactions') ?></span>
                    <?php if ($block['gas_used'] !== null && (int) $block['gas_used'] > 0): ?><span><?= e(Chart::number((int) $block['gas_used'])) ?> gas</span><?php endif; ?>
                </span>
            </span>
            <span class="explorer-block-flags">
                <?php if ($flags['failed']): ?><span class="badge badge-danger">Reverted</span><?php endif; ?>
                <?php if ($flags['unprepared']): ?><span class="badge badge-danger">Not prepared by POTVMS</span><?php endif; ?>
                <?php if ($flags['imported']): ?><span class="badge badge-muted">Imported</span><?php endif; ?>
                <?php if ($flags['demo']): ?><span class="badge badge-info">Demo re-enactment</span><?php endif; ?>
            </span>
            <span class="explorer-block-chevron" aria-hidden="true"><?= icon('chevron-down') ?></span>
        </summary>
        <div class="explorer-block-body">
            <dl class="explorer-block-facts">
                <div class="explorer-block-fact-wide"><dt>Block hash</dt><dd class="chain-hash"><?= e((string) ($block['hash'] ?? '—')) ?></dd></div>
                <div><dt>Mined</dt><dd><?= $block['time'] !== null ? e($block['day'] . ', ' . $block['time']) : '—' ?></dd></div>
                <div><dt>Gas used</dt><dd><?= $block['gas_used'] !== null ? e(Chart::number((int) $block['gas_used'])) : '—' ?></dd></div>
            </dl>
            <?php if ($block['txs'] === []): ?>
                <p class="explorer-block-empty">No transactions.<?php if (!empty($block['dev_chain'])): ?> The development chain's guard mines an empty block before it runs a simulation, so the chain's clock stays current (docs/CHAIN-ARCHITECTURE.md §17.3).<?php endif; ?></p>
            <?php else: ?>
                <ol class="explorer-txs">
                    <?php foreach ($block['txs'] as $tx): ?>
                        <?php require __DIR__ . '/_tx.php'; ?>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </div>
    </details>
</li>
