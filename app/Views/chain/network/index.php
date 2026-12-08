<?php
/**
 * The attestation network (prompt feature 6): who attested what about whom on chain, as one force-directed graph.
 *
 * Drawn entirely on the server: positions come from ForceLayout (a fixed seed) and every piece of geometry is an SVG
 * attribute, so the page is complete without JavaScript and CSP-clean. public/assets/js/chain/network.js adds the
 * neighbour highlighting and the growth replay; charts.js gives each node its readout and the arrow-key roving.
 *
 * Colour is the record type an edge commits (slots 4, 2 and 3: red, blue and gold). The graph is an all-pairs form
 * (any two edge types can cross or touch), so the palette was validated with --pairs all: validate_palette.js
 * "#2f5fd0,#b07f00,#c8102e" --mode light --surface "#ffffff" --pairs all → band PASS, chroma PASS, worst CVD ΔE 9.7
 * (red↔gold, deutan), normal-vision ΔE 20.4, all ≥ 3:1. Green (slot 1) is left out on purpose: next to gold or red it
 * collapses under CVD (ΔE 3.0 and 2.5). The endpoints repeat the type too (a tenancy always runs property → tenant),
 * and the legend, the readouts and the tables name it, so colour never works alone. Nodes stay ink and paper.
 *
 * @var string $state ready | empty | off | no_deployment
 * @var string $mode names | roles
 * @var bool $enabled
 * @var string|null $guard_problem
 * @var array{from: string|null, to: string|null, types: list<string>, active: bool} $filter
 * @var int $width
 * @var int $height
 * @var list<array<string, mixed>> $nodes placed nodes (x, y, shown_radius, shown_degree, …)
 * @var list<array<string, mixed>> $edges placed edges (x1…y2, width, shown, shown_dates, …)
 * @var array{from: string, to: string}|null $bounds
 * @var array<string, int> $months
 * @var array<string, int> $stats what is shown
 * @var array<string, int> $totals the whole network
 * @var string $path this page's path (/admin/chain/network or /audit/network)
 */

use App\Core\Chart;
use App\Services\Chain\Network\AttestationGraphBuilder;

$types = AttestationGraphBuilder::TYPES;
$names = $mode === AttestationGraphBuilder::MODE_NAMES;
$plural = static fn (int $n, string $one, string $many): string => number_format($n) . ' ' . ($n === 1 ? $one : $many);
$kindWords = [
    'platform' => 'POTVMS platform',
    'council' => 'Council',
    'landlord' => 'Landlord',
    'property' => 'Property',
    'tenant' => 'Tenant',
];
$originWords = [
    'attested' => 'signed by the holder\'s own wallet',
    'reenacted' => 'demo re-enactment',
    'system' => 'issued by POTVMS',
    'imported' => 'imported (pre-chain)',
    'unattributed' => 'unattributed wallet',
];
?>
<div class="page-header">
    <div>
        <h1>Attestation network</h1>
        <p class="muted mb-0">Every relationship the chain vouches for: who anchored, endorsed, attested or certified what, drawn from the confirmed anchors<?= $names ? '' : '. Role labels only: no one is named' ?>.</p>
    </div>
    <?php if ($names): ?>
        <div class="actions">
            <a class="btn" href="<?= e(url('/admin/chain/integrity')) ?>"><?= icon('shield') ?>Chain integrity</a>
        </div>
    <?php endif; ?>
</div>

<!--flash-->
<?php require __DIR__ . '/../../partials/form_errors.php'; ?>

<?php if ($state === 'off' || $state === 'no_deployment'): ?>
    <section class="focus-panel focus-panel-canvas" aria-labelledby="net-off-title">
        <div class="focus-copy">
            <p class="eyebrow eyebrow-plain">Blockchain layer</p>
            <?php if ($state === 'off'): ?>
                <h2 class="focus-title" id="net-off-title">The blockchain layer is switched off, so there is no network to draw.</h2>
                <p class="focus-lead">POTVMS keeps working on its own register. When the layer is on, every property anchored, endorsement signed, tenancy both parties confirmed and certificate issued on chain appears here as one web of attestations.</p>
            <?php else: ?>
                <h2 class="focus-title" id="net-off-title">No contracts are deployed on the configured chain yet.</h2>
                <p class="focus-lead">The network is drawn from confirmed anchors of the running chain. Deploy the contracts and let the indexer follow the chain, and it fills in.</p>
            <?php endif; ?>
            <?php if ($guard_problem !== null && $names): ?>
                <p class="chain-message is-bad mt-3"><?= icon('alert-triangle') ?><span><?= e($guard_problem) ?></span></p>
            <?php endif; ?>
        </div>
        <div class="focus-media"><?= illustration('ledger-audit') ?></div>
    </section>
    <?php return; ?>
<?php endif; ?>

<?php if ($state === 'empty'): ?>
    <section class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-chart') ?></div>
            <p>Nothing is confirmed on this chain yet. As properties are anchored, tenancies attested and certificates issued, their relationships appear here.</p>
        </div>
    </section>
    <?php return; ?>
<?php endif; ?>

<?php
// ---- presentation: indexes, readouts, the headline --------------------------------------------------------------
$byId = [];
foreach ($nodes as $node) {
    $byId[$node['id']] = $node;
}
$incident = [];
foreach ($edges as $edge) {
    foreach ([$edge['source'], $edge['target']] as $end) {
        foreach ($edge['origins'] as $origin => $count) {
            $incident[$end][$origin] = ($incident[$end][$origin] ?? 0) + $count;
        }
    }
}
$hubs = array_values(array_filter($nodes, static fn (array $n): bool => $n['major']));
usort($hubs, static fn (array $a, array $b): int => [$b['shown_degree'], $a['label']] <=> [$a['shown_degree'], $b['label']]);
$landlords = $stats['kind_landlord'];
$headline = sprintf(
    '%s%s and POTVMS vouch for %s and %s',
    $plural($landlords, 'landlord', 'landlords'),
    $stats['kind_council'] > 0 ? ', ' . ($stats['kind_council'] === 1 ? 'the council' : $plural($stats['kind_council'], 'council', 'councils')) : '',
    $plural($stats['kind_property'], 'property', 'properties'),
    $plural($stats['kind_tenant'], 'tenant', 'tenants'),
);
$readout = static function (array $node) use ($types, $kindWords, $incident, $originWords): array {
    $rows = [];
    foreach ($types as $type => [$typeOne, $typeMany, $slot]) {
        $n = (int) $node['counts'][$type];
        if ($n > 0) {
            $rows[] = ['n' => strtolower($n === 1 ? $typeOne : $typeMany), 'v' => number_format($n), 'c' => $slot];
        }
    }
    $rows[] = ['n' => 'linked to', 'v' => $node['shown_degree'] . ($node['shown_degree'] === 1 ? ' node' : ' nodes'), 'c' => '', 'p' => 1];
    $made = [];
    foreach ($incident[$node['id']] ?? [] as $origin => $count) {
        $made[] = $count . ' ' . $originWords[$origin];
    }
    if ($made !== []) {
        $rows[] = ['n' => implode(' · ', $made), 'v' => '', 'c' => '', 'p' => 1];
    }
    if ($node['first'] !== null) {
        $rows[] = ['n' => 'first attested', 'v' => format_date($node['first']), 'c' => '', 'p' => 1];
    }
    if (($node['context'] ?? null) !== null && $node['context'] !== '' && $node['kind'] === 'property') {
        $rows[] = ['n' => $node['context'], 'v' => '', 'c' => '', 'p' => 1];
    }

    return $rows;
};
$glyph = static function (string $kind, float $r): string {
    $f = static fn (float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
    return match ($kind) {
        'platform' => '<rect class="net-shape is-ink" x="' . $f(-$r) . '" y="' . $f(-$r) . '" width="' . $f(2 * $r) . '" height="' . $f(2 * $r) . '" rx="4"/>'
            . '<rect class="net-shape-inset" x="' . $f(-$r * 0.45) . '" y="' . $f(-$r * 0.45) . '" width="' . $f($r * 0.9) . '" height="' . $f($r * 0.9) . '" rx="1.5"/>',
        'council' => '<rect class="net-shape is-ink" x="' . $f(-$r * 0.92) . '" y="' . $f(-$r * 0.92) . '" width="' . $f(1.84 * $r) . '" height="' . $f(1.84 * $r) . '" rx="3"/>',
        'landlord' => '<path class="net-shape is-ink" d="M0 ' . $f(-$r * 1.18) . 'L' . $f($r * 1.18) . ' 0L0 ' . $f($r * 1.18) . 'L' . $f(-$r * 1.18) . ' 0Z"/>',
        'property' => '<path class="net-shape is-paper" d="M0 ' . $f(-$r) . 'L' . $f($r) . ' ' . $f(-$r * 0.1) . 'V' . $f($r * 0.9) . 'H' . $f(-$r) . 'V' . $f(-$r * 0.1) . 'Z"/>',
        default => '<circle class="net-shape is-paper" r="' . $f($r * 0.9) . '"/>',
    };
};
$title = 'Who vouches for whom on chain';
$desc = sprintf(
    '%s. %s on %s: %s, %s and %s. %s drawn dashed. %s',
    $headline,
    $plural($stats['attestations'], 'attestation', 'attestations'),
    $plural($stats['edges'], 'relationship', 'relationships'),
    $plural($stats['type_property'], 'property record', 'property records'),
    $plural($stats['type_tenancy'], 'tenancy attestation', 'tenancy attestations'),
    $plural($stats['type_certificate'], 'certificate attestation', 'certificate attestations'),
    $plural($stats['origin_imported'], 'imported attestation is', 'imported attestations are'),
    $hubs === [] ? '' : 'The largest hub is ' . $hubs[0]['label'] . ', linked to ' . $plural($hubs[0]['shown_degree'], 'node', 'nodes') . '.',
);
$importedShare = $stats['attestations'] > 0 ? (int) round(100 * $stats['origin_imported'] / $stats['attestations']) : 0;
$f1 = static fn (float $v): string => rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.');
?>

<div class="dash net-dash">
    <div class="kpi-row span-12">
        <?= Chart::statTile('Attestations drawn', $stats['attestations'], ['hint' => 'on ' . $plural($stats['edges'], 'relationship', 'relationships')]) ?>
        <?= Chart::statTile('Two-party tenancies', $stats['two_party'], ['hint' => 'landlord proposed, tenant confirmed']) ?>
        <?= Chart::statTile('Demo re-enactments', $stats['origin_reenacted'], ['hint' => 'signed with published demo keys']) ?>
        <?= Chart::statTile('Imported pre-chain', $stats['origin_imported'], ['hint' => $importedShare . '% of what is shown, drawn dashed']) ?>
    </div>

    <form class="filters net-filters span-12" method="get" action="<?= e(url($path)) ?>" aria-label="Filter the network" data-net-filters>
        <div class="filters-grid">
            <div class="field">
                <label for="net-from">Attested from</label>
                <input type="date" id="net-from" name="from" value="<?= e($filter['from'] ?? '') ?>" min="<?= e($bounds['from'] ?? '') ?>" max="<?= e($bounds['to'] ?? '') ?>">
            </div>
            <div class="field">
                <label for="net-to">Attested until</label>
                <input type="date" id="net-to" name="to" value="<?= e($filter['to'] ?? '') ?>" min="<?= e($bounds['from'] ?? '') ?>" max="<?= e($bounds['to'] ?? '') ?>">
            </div>
            <fieldset class="field span-2 net-types">
                <legend>Record types</legend>
                <div class="net-type-options">
                    <?php foreach ($types as $type => [, $typeMany, $slot]): ?>
                        <label class="net-type-option">
                            <input type="checkbox" name="types[]" value="<?= e($type) ?>"<?= in_array($type, $filter['types'], true) ? ' checked' : '' ?>>
                            <span class="net-key-line <?= e($slot) ?>" aria-hidden="true"></span>
                            <span><?= e($typeMany) ?></span>
                        </label>
                    <?php endforeach; ?>
                </div>
            </fieldset>
            <div class="filters-actions">
                <button type="submit" class="btn btn-primary"><?= icon('filter') ?>Apply</button>
                <?php if ($filter['active']): ?>
                    <a class="btn" href="<?= e(url($path)) ?>">Show everything</a>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <figure class="chart chart--panel net span-12" id="network" aria-labelledby="net-caption-title" data-net
            data-net-from="<?= e($bounds['from'] ?? '') ?>" data-net-to="<?= e($bounds['to'] ?? '') ?>">
        <figcaption class="chart-head">
            <div class="chart-heading">
                <h2 class="chart-title" id="net-caption-title"><?= e($headline) ?></h2>
                <span class="chart-sub">
                    <?= e($plural($stats['nodes'], 'node', 'nodes')) ?> · edge width is the number of attestations · as the indexer last read the running chain<?php if ($filter['active']): ?> · filtered<?php endif; ?>
                </span>
            </div>
            <div class="chart-summary">
                <span class="chart-summary-value"><?= e(number_format($stats['attestations'])) ?></span>
                <span class="chart-summary-label">attestations</span>
            </div>
        </figcaption>

        <?php if ($edges === []): ?>
            <div class="empty-state empty-state-compact">
                <div class="empty-art"><?= illustration('empty-search') ?></div>
                <p>No attestations match this filter. Widen the dates or pick more record types.</p>
                <div class="actions"><a class="btn btn-small" href="<?= e(url($path)) ?>">Show everything</a></div>
            </div>
        <?php else: ?>
            <div class="net-legends">
                <ul class="chart-legend net-legend" aria-label="Edges">
                    <?php foreach ($types as $type => [, , $slot]): ?>
                        <?php if (in_array($type, $filter['types'], true)): ?>
                            <li><span class="net-key-line <?= e($slot) ?>" aria-hidden="true"></span><?= e(match ($type) {
                                'property' => 'Property anchored or endorsed',
                                'tenancy' => 'Tenancy, both parties',
                                default => 'Certificate issued',
                            }) ?></li>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <li><span class="net-key-line is-dashed" aria-hidden="true"></span>Imported, pre-chain</li>
                </ul>
                <ul class="chart-legend net-legend net-legend-nodes" aria-label="Nodes">
                    <?php foreach (['platform' => 'POTVMS', 'council' => 'Council', 'landlord' => 'Landlord', 'property' => 'Property', 'tenant' => 'Tenant'] as $kind => $kindLabel): ?>
                        <li><svg class="net-key-glyph k-<?= e($kind) ?>" viewBox="-9 -9 18 18" aria-hidden="true" focusable="false"><?= $glyph($kind, 6.5) ?></svg><?= e($kindLabel) ?></li>
                    <?php endforeach; ?>
                </ul>
            </div>

            <div class="net-stage" data-net-stage>
                <?php
                // The same layout twice: wide, and transposed (x and y swapped) for a tall phone frame. The stylesheet
                // shows one by the stage's own width; hidden, the other is out of the accessibility tree and the tab order.
                foreach (['wide', 'tall'] as $frame) {
                    require __DIR__ . '/_stage.php';
                }
                ?>
            </div>

            <?php if ($months !== [] && ($bounds['from'] ?? '') !== ($bounds['to'] ?? '')): ?>
                <?php
                $maxMonth = max($months);
                $monthCount = count($months);
                $barW = 100 / $monthCount;
                ?>
                <div class="net-replay" data-net-replay hidden>
                    <div class="net-replay-controls">
                        <button type="button" class="btn btn-small" data-net-play aria-pressed="false">
                            <?= icon('refresh') ?><span data-net-play-label>Replay the growth</span>
                        </button>
                        <p class="net-replay-readout" data-net-asof aria-live="polite">All <?= e(number_format($stats['attestations'])) ?> attestations, to <?= e(format_date($bounds['to'] ?? null)) ?></p>
                    </div>
                    <div class="net-scrub">
                        <svg class="net-scrub-bars" viewBox="0 0 100 32" preserveAspectRatio="none" aria-hidden="true" focusable="false">
                            <?php $i = 0; ?>
                            <?php foreach ($months as $month => $count): ?>
                                <?php $h = $count === 0 ? 0 : max(2.0, 30 * $count / max(1, $maxMonth)); ?>
                                <rect class="net-scrub-bar" data-day="<?= e($month) ?>" x="<?= e(round($i * $barW + $barW * 0.12, 3)) ?>" y="<?= e(round(32 - $h, 2)) ?>"
                                      width="<?= e(round($barW * 0.76, 3)) ?>" height="<?= e(round($h, 2)) ?>"/>
                                <?php $i++; ?>
                            <?php endforeach; ?>
                        </svg>
                        <label class="sr-only" for="net-asof">Show the network as it stood on a day</label>
                        <input type="range" id="net-asof" class="net-scrub-range" min="0" max="1000" step="1" value="1000" data-net-scrub>
                        <div class="net-scrub-axis" aria-hidden="true">
                            <span><?= e(format_date($bounds['from'] ?? array_key_first($months))) ?></span>
                            <span><?= e(format_date($bounds['to'] ?? null)) ?></span>
                        </div>
                    </div>
                </div>
            <?php endif; ?>

            <details class="chart-table net-table">
                <summary>View the nodes as a table</summary>
                <div class="table-wrap">
                    <table class="table">
                        <caption class="sr-only">Nodes of the attestation network</caption>
                        <thead>
                            <tr>
                                <th scope="col">Node</th>
                                <th scope="col">Kind</th>
                                <th scope="col" class="text-right">Linked to</th>
                                <?php foreach ($types as [, $typeMany]): ?>
                                    <th scope="col" class="text-right"><?= e($typeMany) ?></th>
                                <?php endforeach; ?>
                                <th scope="col">First attested</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($nodes as $node): ?>
                                <tr>
                                    <th scope="row"><?php if ($node['href'] !== null): ?><a href="<?= e($node['href']) ?>"><?= e($node['label']) ?></a><?php else: ?><?= e($node['label']) ?><?php endif; ?></th>
                                    <td><?= e($kindWords[$node['kind']]) ?></td>
                                    <td class="text-right"><?= e(number_format($node['shown_degree'])) ?></td>
                                    <?php foreach (array_keys($types) as $type): ?>
                                        <td class="text-right"><?= $node['counts'][$type] > 0 ? e(number_format($node['counts'][$type])) : '—' ?></td>
                                    <?php endforeach; ?>
                                    <td><?= e(format_date($node['first'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
            <details class="chart-table net-table">
                <summary>View the relationships as a table</summary>
                <div class="table-wrap">
                    <table class="table">
                        <caption class="sr-only">Relationships of the attestation network, with how each was attested</caption>
                        <thead>
                            <tr>
                                <th scope="col">From</th>
                                <th scope="col">To</th>
                                <th scope="col">Record type</th>
                                <th scope="col" class="text-right">Attestations</th>
                                <th scope="col">How they were made</th>
                                <th scope="col">First</th>
                                <th scope="col">Blocks</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($edges as $edge): ?>
                                <?php
                                $made = [];
                                foreach ($edge['origins'] as $origin => $count) {
                                    $made[] = ($edge['count'] > 1 ? $count . ' ' : '') . $originWords[$origin];
                                }
                                if ($edge['two_party'] > 0) {
                                    $made[] = $plural((int) $edge['two_party'], 'two-party tenancy', 'two-party tenancies');
                                }
                                $records = $edge['records'];
                                ?>
                                <tr>
                                    <th scope="row"><?= e($byId[$edge['source']]['label']) ?></th>
                                    <td><?= e($byId[$edge['target']]['label']) ?></td>
                                    <td>
                                        <span class="net-type-cell"><span class="net-key-line <?= e($types[$edge['type']][2]) ?><?= $edge['imported'] ? ' is-dashed' : '' ?>" aria-hidden="true"></span><?= e(match ($edge['kind']) {
                                            'managed' => 'Property: managed',
                                            'endorsed' => 'Property: endorsed',
                                            'tenancy' => 'Tenancy',
                                            default => 'Certificate',
                                        }) ?></span>
                                        <?php if ($records !== []): ?><span class="net-refs"><?= e(implode(', ', array_slice($records, 0, 3)) . (count($records) > 3 ? ' +' . (count($records) - 3) : '')) ?></span><?php endif; ?>
                                    </td>
                                    <td class="text-right"><?= e(number_format($edge['shown'])) ?></td>
                                    <td><?= e(ucfirst(implode(', ', $made))) ?></td>
                                    <td><?= e(format_date($edge['shown_dates'][0] ?? null)) ?></td>
                                    <td class="mono"><?= $edge['blocks'] === null ? '—' : e($edge['blocks'][0] === $edge['blocks'][1] ? number_format($edge['blocks'][0]) : number_format($edge['blocks'][0]) . '–' . number_format($edge['blocks'][1])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </details>
        <?php endif; ?>
    </figure>

    <?php if ($edges !== []): ?>
        <section class="card span-6 net-read" aria-labelledby="net-read-title">
            <div class="section-head"><div><h2 id="net-read-title">Reading the network</h2></div></div>
            <dl class="net-read-list">
                <div><dt>Colour</dt><dd>The record an attestation commits: a property (anchored by its landlord, endorsed by the council), a tenancy both parties signed, or a certificate POTVMS issued.</dd></div>
                <div><dt>Width</dt><dd>How many attestations join the two nodes: a tenancy proposed and confirmed is two, a renewal or an ending adds one.</dd></div>
                <div><dt>Dashed</dt><dd>History imported before the chain layer. The chain holds its commitment, but no party signed it.</dd></div>
                <div><dt>Demo re-enactment</dt><dd>Signed with one of the published development keys the demo seed linked: it shows the mechanism, not a person's own act. A holder who proves their key by signature makes an attestation of their own.</dd></div>
            </dl>
        </section>
        <section class="card span-6 net-hubs" aria-labelledby="net-hubs-title">
            <div class="section-head"><div><h2 id="net-hubs-title">The hubs</h2><p class="muted">The parties every relationship runs through, largest first.</p></div></div>
            <?php $maxHub = max(1, ...array_map(static fn (array $h): int => $h['shown_degree'], $hubs ?: [['shown_degree' => 1]])); ?>
            <div class="meter-list">
                <?php foreach (array_slice($hubs, 0, 6) as $hub): ?>
                    <?php
                    $parts = [];
                    foreach ($types as $type => [$typeOne, $typeMany]) {
                        if ($hub['counts'][$type] > 0) {
                            $parts[] = $plural((int) $hub['counts'][$type], strtolower($typeOne), strtolower($typeMany));
                        }
                    }
                    ?>
                    <?= Chart::meter($hub['label'], $hub['shown_degree'], $maxHub, [
                        'unit' => 'nodes',
                        'valueText' => $plural((int) $hub['shown_degree'], 'node', 'nodes'),
                        'hint' => $kindWords[$hub['kind']] . ' · ' . implode(', ', $parts),
                    ]) ?>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<script src="<?= e(asset('js/chain/network.js')) ?>?v=<?= e((string) @filemtime(dirname(__DIR__, 4) . '/public/assets/js/chain/network.js')) ?>" defer></script>
