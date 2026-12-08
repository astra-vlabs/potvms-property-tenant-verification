<?php
/**
 * The embedded block explorer (/admin/chain/explorer; prompt "Embedded Block Explorer"): the latest blocks, newest
 * first, each opening to its transactions and decoded POTVMS events with every wallet resolved to its role and
 * account; a search by transaction, block, address, key or reference; the wallets on the chain. Server-rendered and
 * complete without JavaScript; public/assets/js/chain/explorer.js then asks for new blocks every few seconds and
 * puts them on top (pausable, announced politely, still under reduced motion).
 *
 * @var bool $enabled
 * @var string|null $guard_problem
 * @var bool $dev_chain
 * @var string $filter
 * @var string $query
 * @var int|null $before
 * @var int $poll_ms
 * @var string $generated_at
 * @var array<string, mixed> $feed     (no query)
 * @var array<string, mixed> $search   (a query)
 * @var list<array<string, mixed>> $wallets
 */

use App\Core\Chart;
use App\Services\Chain\ChainEventDescriber;

$filters = ['events' => 'Blocks with POTVMS events', 'all' => 'Every block'];
$kinds = ['block' => 'Block', 'transaction' => 'Transaction', 'address' => 'Wallet', 'record' => 'Record', 'prefix' => 'Hash prefix',
    'none' => 'Nothing found'];
// The default filter needs no parameter in a link.
$filterQuery = static fn (string $value): array => $value === App\Services\Chain\ChainExplorerService::DEFAULT_FILTER ? [] : ['filter' => $value];
?>
<div class="page-header">
    <div>
        <h1>Block explorer</h1>
        <p class="muted mb-0">The development chain's latest blocks, with every POTVMS event decoded and every wallet resolved to the account POTVMS linked it to.</p>
    </div>
    <?php if ($enabled): ?>
        <div class="actions">
            <a class="btn" href="<?= e(url('/admin/chain')) ?>"><?= icon('activity') ?>Chain health</a>
        </div>
    <?php endif; ?>
</div>

<!--flash-->
<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if (!$enabled): ?>
    <section class="focus-panel focus-panel-canvas" aria-labelledby="explorer-off">
        <div class="focus-copy">
            <p class="eyebrow eyebrow-plain">Blockchain layer</p>
            <h2 class="focus-title" id="explorer-off">The blockchain layer is switched off.</h2>
            <p class="focus-lead">There is no chain to explore: POTVMS reads no blocks and lists no transactions while the layer is off. When it is on, every block of the development chain appears here as it is mined.</p>
            <?php if ($guard_problem !== null): ?>
                <p class="chain-message is-bad mt-3"><?= icon('alert-triangle') ?><span><?= e($guard_problem) ?></span></p>
            <?php endif; ?>
        </div>
        <div class="focus-media"><?= illustration('ledger-audit') ?></div>
    </section>
    <?php return; ?>
<?php endif; ?>

<div class="toolbar chain-explorer-toolbar">
    <nav class="chip-group" aria-label="Which blocks">
        <?php foreach ($filters as $value => $text): ?>
            <a class="chip" href="<?= e(url('/admin/chain/explorer', $filterQuery($value))) ?>"<?= $query === '' && $filter === $value ? ' aria-current="true"' : '' ?>><?= e($text) ?></a>
        <?php endforeach; ?>
    </nav>
    <form class="toolbar-search" method="get" action="<?= e(url('/admin/chain/explorer')) ?>" role="search">
        <label class="sr-only" for="explorer-query">Search the chain</label>
        <input type="search" id="explorer-query" name="query" value="<?= e($query) ?>" maxlength="120" autocomplete="off" spellcheck="false"
               placeholder="Hash, block, address or reference">
        <button class="btn" type="submit"><?= icon('search') ?>Search</button>
    </form>
</div>

<div class="dash">
    <?php if ($query !== ''): ?>
        <?php $result = $search; ?>
        <section class="span-8 chain-explorer-results" aria-labelledby="explorer-result-title">
            <div class="chain-explorer-result is-<?= e($result['kind']) ?>">
                <p class="eyebrow eyebrow-plain"><?= e($kinds[$result['kind']] ?? 'Result') ?></p>
                <?php if ($result['kind'] === 'none'): ?>
                    <h2 id="explorer-result-title">Nothing on the chain matches “<?= e($query) ?>”.</h2>
                    <p class="muted">Search for a transaction hash or a block hash (0x and 64 hex digits, or the first 8 or more of them), a block number, a wallet address (0x and 40), a record key or commitment, or a POTVMS reference such as a tenancy or certificate reference.</p>
                <?php else: ?>
                    <h2 id="explorer-result-title"><?= e($result['title']) ?></h2>
                    <p class="muted"><?= e($result['lead']) ?></p>
                    <?php if ($result['actor'] !== null): ?>
                        <?php $actor = $result['actor']; ?>
                        <dl class="chain-explorer-result-facts">
                            <div><dt>Address</dt><dd class="chain-hash"><?= e($actor['address']) ?></dd></div>
                            <div><dt>Role on chain</dt><dd><?= e($actor['role'] ?? 'None') ?></dd></div>
                            <div><dt>Linked to</dt><dd><?= $actor['name'] !== null ? e($actor['name']) . ($actor['org'] !== null ? '<span>' . e($actor['org']) . '</span>' : '') : '<span class="muted">No POTVMS account</span>' ?></dd></div>
                            <div><dt>How</dt><dd><?= e(match ($actor['binding']) { 'signature' => 'Proved by signature', 'demo_seed' => 'Demo seed', default => 'Not linked' } . (($actor['demo_key'] ?? false) ? ' (a published development key)' : '')) ?></dd></div>
                        </dl>
                    <?php endif; ?>
                    <?php if (count($result['records']) === 1 && $result['records'][0]['href'] !== null): ?>
                        <p class="chain-explorer-compare"><a class="section-link" href="<?= e(url($result['records'][0]['href'])) ?>">Compare this record with the chain <?= icon('arrow-right') ?></a></p>
                    <?php elseif (count($result['records']) > 1): ?>
                        <ul class="chain-explorer-records">
                            <?php foreach ($result['records'] as $record): ?>
                                <li>
                                    <span><?= e($record['text']) ?></span>
                                    <?php if ($record['href'] !== null): ?><a class="section-link" href="<?= e(url($record['href'])) ?>">Compare with the chain <?= icon('arrow-right') ?></a><?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                <?php endif; ?>
                <p class="chain-explorer-back"><a href="<?= e(url('/admin/chain/explorer')) ?>"><?= icon('arrow-left') ?>Latest blocks</a></p>
            </div>
            <?php if ($result['block'] !== null): ?>
                <ol class="explorer-blocks">
                    <?php $block = $result['block']; $open = true; require __DIR__ . '/_block.php'; ?>
                </ol>
            <?php elseif ($result['txs'] !== []): ?>
                <p class="chain-explorer-count"><?= e(count($result['txs']) === 1 ? '1 transaction' : count($result['txs']) . ' transactions') ?><?= count($result['txs']) >= App\Services\Chain\ChainExplorerService::RESULTS ? ', the newest ' . App\Services\Chain\ChainExplorerService::RESULTS : '' ?></p>
                <ol class="explorer-txs explorer-txs-list">
                    <?php foreach ($result['txs'] as $tx): ?>
                        <?php require __DIR__ . '/_tx.php'; ?>
                    <?php endforeach; ?>
                </ol>
            <?php elseif ($result['kind'] !== 'none'): ?>
                <p class="chain-explorer-count">No transaction on the indexed chain.</p>
            <?php endif; ?>
        </section>
    <?php else: ?>
        <?php
        $blocks = $feed['blocks'];
        $latest = $blocks[0]['number'] ?? null;
        $live = $before === null;
        ?>
        <section class="span-8 chain-explorer-feed" aria-labelledby="explorer-feed-title">
            <?php $fallback = $feed['source'] === 'index' && ($filter !== 'events' || $feed['reachable'] === false); ?>
            <div class="chain-explorer-live<?= $fallback ? ' is-index' : '' ?>">
                <h2 class="sr-only" id="explorer-feed-title">Latest blocks</h2>
                <p class="chain-explorer-status" data-explorer-status>
                    <span class="chain-ops-pulse<?= !$fallback && $live ? ' is-live' : '' ?>" aria-hidden="true"></span>
                    <?php if ($feed['source'] === 'node'): ?>
                        <strong><?= $live ? 'Following the node' : 'Older blocks' ?></strong>
                        <span>head <span data-explorer-head><?= e(number_format((int) $feed['head'])) ?></span></span>
                    <?php else: ?>
                        <strong><?= $feed['reachable'] === false ? 'The node is unreachable' : 'POTVMS blocks' ?></strong>
                        <?php if ($feed['head'] !== null): ?><span>head <span data-explorer-head><?= e(number_format((int) $feed['head'])) ?></span></span><?php endif; ?>
                        <span><?= $filter === 'events' && $feed['reachable'] !== false ? 'from the index; empty blocks left out' : 'from the index; empty blocks are not listed' ?></span>
                    <?php endif; ?>
                    <span class="chain-explorer-updated" data-explorer-updated>as at <?= e((new DateTimeImmutable($generated_at))->format('H:i:s')) ?></span>
                </p>
                <div class="chain-explorer-controls">
                    <?php if ($live): ?>
                        <button type="button" class="btn btn-small" data-explorer-toggle aria-pressed="false" hidden><?= icon('clock') ?><span>Pause</span></button>
                    <?php endif; ?>
                    <a class="btn btn-small" href="<?= e(url('/admin/chain/explorer', $filterQuery($filter))) ?>"><?= icon('refresh') ?>Refresh</a>
                </div>
            </div>
            <p class="sr-only" aria-live="polite" data-explorer-announce></p>
            <?php if ($blocks === []): ?>
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-search') ?></div>
                    <p><?= $filter === 'events' ? 'No block holds a POTVMS event yet.' : 'No blocks to show.' ?></p>
                </div>
            <?php endif; ?>
            <ol class="explorer-blocks"<?php if ($live): ?> data-explorer
                data-explorer-url="<?= e(url('/admin/chain/explorer/blocks', $filterQuery($filter))) ?>"
                data-explorer-after="<?= e((string) ($latest ?? ($feed['head'] ?? 0))) ?>"
                data-explorer-poll="<?= e((string) $poll_ms) ?>"<?php endif; ?>>
                <?php foreach ($blocks as $block): ?>
                    <?php $open = false; require __DIR__ . '/_block.php'; ?>
                <?php endforeach; ?>
            </ol>
            <?php if ($feed['older'] !== null): ?>
                <p class="chain-explorer-older">
                    <a class="btn" href="<?= e(url('/admin/chain/explorer', $filterQuery($filter) + ['before' => (string) $feed['older']])) ?>">Older blocks <?= icon('arrow-right') ?></a>
                    <?php if (!$live): ?><a class="btn btn-ghost" href="<?= e(url('/admin/chain/explorer', $filterQuery($filter))) ?>">Back to the head</a><?php endif; ?>
                </p>
            <?php endif; ?>
        </section>
    <?php endif; ?>

    <aside class="card span-4 chain-explorer-wallets" aria-labelledby="explorer-wallets-title">
        <div class="section-head">
            <div>
                <h2 id="explorer-wallets-title">Wallets on this chain</h2>
                <p class="muted">The chain holds only addresses; who they are comes from POTVMS's own wallet map.</p>
            </div>
        </div>
        <?php if ($wallets === []): ?>
            <p class="muted mb-0">No wallet holds a role on the indexed chain yet.</p>
        <?php else: ?>
            <ul class="explorer-wallet">
                <?php foreach ($wallets as $wallet): ?>
                    <li class="<?= $wallet['binding'] === null && !$wallet['system'] ? 'is-unlinked' : '' ?>">
                        <a href="<?= e(url('/admin/chain/explorer', ['query' => $wallet['address']])) ?>">
                            <span class="explorer-wallet-role"><?= e($wallet['role'] ?? 'NONE') ?></span>
                            <span class="explorer-wallet-who"><strong><?= e($wallet['label']) ?></strong><?php if ($wallet['name'] !== null && !$wallet['system']): ?> <span><?= e($wallet['name']) ?></span><?php endif; ?></span>
                            <span class="explorer-wallet-meta"><span class="chain-hash"><?= e(ChainEventDescriber::short($wallet['address'])) ?></span> · <?= e($wallet['transactions'] === 1 ? '1 transaction' : Chart::number((int) $wallet['transactions']) . ' transactions') ?><?= ($wallet['demo_key'] ?? false) ? ' · demo key' : '' ?><?= $wallet['binding'] === null && !$wallet['system'] ? ' · not linked' : '' ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </aside>
</div>
<?php $explorerJs = dirname(__DIR__, 4) . '/public/assets/js/chain/explorer.js'; ?>
<script src="<?= e(asset('js/chain/explorer.js') . (is_file($explorerJs) ? '?v=' . filemtime($explorerJs) : '')) ?>" defer></script>
