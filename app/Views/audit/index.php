<?php
/**
 * Audit log search (auditor / platform admin, FR10, §5.13): the auditor's home. Read-only: every
 * search is itself audited (audit.search) by AuditQueryService.
 *
 * The page leads with the trail at a glance (the last 30 days, today so far included, with the
 * refused and failed entries one link away), then the search. The filters sit in a disclosure that
 * is closed until a filter is applied or a filter needs correcting. Above the results, the matching
 * entries are counted by outcome with exactly the same criteria as the search; each count narrows
 * the search to that outcome (or widens it again).
 *
 * A page holds AuditQueryService::PER_PAGE entries grouped by the day they were recorded: one tbody per
 * day, led by a plain (never sticky) heading row with the day and how many matching entries it holds in
 * all ("· 25 on this page" when it runs on over the next page); the When column then shows the time.
 * Pages are plain ?page= links, so every page of a search keeps a shareable URL.
 *
 * Each entry shows its context as readable key/value chips (at most three, the rest with the digest
 * and IP address behind "more"). Below 760px of width the table becomes one card per entry: the
 * action and its time first, a refused outcome's pill under the time, then who, then the record and
 * "Show n details" (every detail, folded).
 *
 * @var list<array<string, mixed>> $entries
 * @var list<array{day: string, label: string, date: string, total: int, shown: int, entries: list<array<string, mixed>>}> $days
 * @var int $total
 * @var int $page
 * @var int $perPage
 * @var array<string, string|null> $filters
 * @var array<string, int> $outcomes outcome => matching entries
 * @var array<string, mixed> $overview the last 30 days (AuditQueryService::overview)
 * @var list<array{code: string, name: string}> $institutions
 * @var list<string> $subjectTypes
 * @var array{reference: string, generated_at: string} $meta
 */

use App\Core\Chart;
use App\Services\AuditQueryService;

$query = array_filter($filters, static fn ($v): bool => $v !== null && $v !== '');
$field = static fn (string $name): string => error($name) !== null ? 'field has-error' : 'field';
$active = count(array_diff_key($query, ['match' => true]));
$outcomeCodes = AuditQueryService::OUTCOMES;
$invalid = array_filter(['action', 'match', 'outcome', 'actor', 'institution', 'subject_type', 'subject_reference', 'from', 'to'], static fn (string $f): bool => error($f) !== null);
$filtersOpen = $active > 0 || $invalid !== [];
$plural = static fn (int $n, string $one, string $many): string => Chart::number($n) . ' ' . ($n === 1 ? $one : $many);
$window = ['from' => $overview['from'], 'to' => $overview['to']];
$firstProblem = $overview['outcomes']['denied'] > 0 ? 'denied' : ($overview['outcomes']['failed'] > 0 ? 'failed' : null);
$visiblePairs = 3;
// A trail that began inside the 30 days is counted, and drawn, since it began (AuditQueryService::overview).
$began = $overview['began'];
$trend = $overview['chart'];
$period = $began === null ? 'in the last ' . AuditQueryService::OVERVIEW_DAYS . ' days' : 'since the audit trail began ' . $began['words'];
?>
<div class="page-header">
    <div>
        <h1>Audit log</h1>
        <p class="muted">Append-only record of every significant action. This view is read-only, and every search and export is itself audited.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/audit/reports')) ?>">Activity reports</a>
        <a class="btn btn-primary" href="<?= e(url('/audit/export', $query)) ?>"><?= icon('download') ?>Export CSV</a>
    </div>
</div>

<?php require __DIR__ . '/../partials/form_errors.php'; ?>

<section class="focus-panel ws-rpt-focus-chart ws-audit-focus" aria-labelledby="audit-focus-title">
    <div class="focus-copy">
        <p class="eyebrow">Audit trail · <?= e($began === null ? 'last ' . AuditQueryService::OVERVIEW_DAYS . ' days' : 'since ' . $began['since']) ?></p>
        <h2 class="focus-title" id="audit-focus-title">
            <?= e($plural($overview['total'], 'event', 'events') . ' ' . $period) ?><?= $overview['problems'] > 0
                ? ', ' . e($plural($overview['problems'], 'denied or failed', 'denied or failed')) . '.'
                : ', none denied or failed.' ?>
        </h2>
        <p class="focus-lead">
            <?php if ($began !== null && $began['words'] === 'today'): ?>
                The first entry was recorded at <?= e(substr($began['at'], 11, 5)) ?>. Searching and exporting this log is recorded too.
            <?php else: ?>
                <?= e($plural($overview['today'], 'entry was', 'entries were')) ?> recorded today so far. Searching and exporting this log is recorded too.
            <?php endif; ?>
        </p>
        <ul class="ws-audit-outcomes ws-audit-outcomes-focus" aria-label="Last <?= e(AuditQueryService::OVERVIEW_DAYS) ?> days by outcome">
            <?php foreach ($outcomeCodes as $outcome): ?>
                <?php $count = (int) ($overview['outcomes'][$outcome] ?? 0); ?>
                <li class="<?= $count === 0 ? 'is-zero' : '' ?>">
                    <a href="<?= e(url('/audit', $window + ['outcome' => $outcome])) ?>"
                       title="<?= e('Show the ' . strtolower(label($outcome)) . ' entries of the last ' . AuditQueryService::OVERVIEW_DAYS . ' days') ?>">
                        <?= status_badge('audit', $outcome) ?>
                        <span class="ws-audit-outcome-count"><?= e(Chart::number($count)) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($firstProblem !== null): ?>
            <div class="actions">
                <a class="btn btn-primary" href="<?= e(url('/audit', $window + ['outcome' => $firstProblem])) ?>">
                    Review the <?= e(strtolower(label($firstProblem))) ?> entries <?= icon('arrow-right') ?>
                </a>
            </div>
        <?php endif; ?>
    </div>
    <div class="focus-media">
        <?= Chart::line(
            $trend['title'],
            $trend['labels'],
            array_sum($trend['values']) === 0 ? [] : [['name' => 'Audit events', 'values' => $trend['values']]],
            [
                'subtitle' => $trend['subtitle'],
                'xLabel' => $trend['xLabel'],
                'tipLabels' => $trend['tips'],
                'partial' => true,
                'heading' => 'h3',
                'height' => 160,
                'id' => 'audit-trend',
                'empty' => $trend['empty'],
            ],
        ) ?>
    </div>
</section>

<details class="ws-audit-filters"<?= $filtersOpen ? ' open' : '' ?>>
    <summary>
        <span class="ws-audit-filters-title"><?= icon('filter') ?>Search and filter</span>
        <span class="ws-audit-filters-count"><?= $active === 0 ? 'None applied' : e($active . ' applied') ?></span>
    </summary>
    <form class="filters-grid" method="get" action="<?= e(url('/audit')) ?>" role="search" aria-label="Filter the audit log" novalidate>
        <div class="<?= e($field('action')) ?> span-2">
            <label for="action">Action code</label>
            <input id="action" name="action" type="text" maxlength="64" placeholder="e.g. tenancy.create or zrp."
                   value="<?= e($filters['action'] ?? '') ?>">
            <?php if (error('action') !== null): ?><span class="error-text"><?= e(error('action')) ?></span><?php endif; ?>
        </div>
        <div class="field">
            <label for="match">Match</label>
            <select id="match" name="match">
                <option value="exact"<?= ($filters['match'] ?? 'exact') === 'exact' ? ' selected' : '' ?>>Exact action</option>
                <option value="prefix"<?= ($filters['match'] ?? '') === 'prefix' ? ' selected' : '' ?>>Starts with</option>
            </select>
        </div>
        <div class="field">
            <label for="outcome">Outcome</label>
            <select id="outcome" name="outcome">
                <option value="">Any outcome</option>
                <?php foreach ($outcomeCodes as $outcome): ?>
                    <option value="<?= e($outcome) ?>"<?= ($filters['outcome'] ?? '') === $outcome ? ' selected' : '' ?>><?= e(label($outcome)) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="<?= e($field('actor')) ?> span-2">
            <label for="actor">Actor (email, username or registry number)</label>
            <input id="actor" name="actor" type="text" maxlength="190" value="<?= e($filters['actor'] ?? '') ?>">
        </div>
        <div class="<?= e($field('institution')) ?> span-2">
            <label for="institution">Actor's institution</label>
            <select id="institution" name="institution">
                <option value="">Any institution</option>
                <?php foreach ($institutions as $institution): ?>
                    <option value="<?= e($institution['code']) ?>"<?= ($filters['institution'] ?? '') === $institution['code'] ? ' selected' : '' ?>>
                        <?= e($institution['name']) ?> (<?= e($institution['code']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="<?= e($field('subject_type')) ?>">
            <label for="subject_type">Record type</label>
            <select id="subject_type" name="subject_type">
                <option value="">Any record</option>
                <?php foreach ($subjectTypes as $type): ?>
                    <option value="<?= e($type) ?>"<?= ($filters['subject_type'] ?? '') === $type ? ' selected' : '' ?>><?= e(label($type)) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (error('subject_type') !== null): ?><span class="error-text"><?= e(error('subject_type')) ?></span><?php endif; ?>
        </div>
        <div class="<?= e($field('subject_reference')) ?>">
            <label for="subject_reference">Record reference</label>
            <input id="subject_reference" name="subject_reference" type="text" maxlength="190"
                   placeholder="e.g. TN-7K3Q-9XPA or a login"
                   value="<?= e($filters['subject_reference'] ?? '') ?>">
            <span class="hint">Needs a record type.</span>
        </div>
        <div class="<?= e($field('from')) ?>">
            <label for="from">From</label>
            <input id="from" name="from" type="date" value="<?= e($filters['from'] ?? '') ?>">
        </div>
        <div class="<?= e($field('to')) ?>">
            <label for="to">To</label>
            <input id="to" name="to" type="date" value="<?= e($filters['to'] ?? '') ?>">
            <?php if (error('to') !== null): ?><span class="error-text"><?= e(error('to')) ?></span><?php endif; ?>
        </div>
        <div class="filters-actions">
            <button type="submit" class="btn btn-primary"><?= icon('search') ?>Search</button>
            <?php if ($active > 0): ?><a class="btn btn-link" href="<?= e(url('/audit')) ?>">Clear filters</a><?php endif; ?>
        </div>
    </form>
</details>

<section class="card ws-audit-results" aria-labelledby="audit-results">
    <div class="ws-audit-head">
        <div>
            <h2 id="audit-results"><?= e(number_format($total)) ?> matching <?= $total === 1 ? 'entry' : 'entries' ?></h2>
            <p class="muted small mb-0">
                Search reference <span class="ref"><?= e($meta['reference']) ?></span> · <?= e(format_date($meta['generated_at'], true)) ?>
            </p>
        </div>
        <?php if ($total > 0): ?>
            <ul class="ws-audit-outcomes" aria-label="Matching entries by outcome">
                <?php foreach ($outcomeCodes as $outcome): ?>
                    <?php
                    $count = (int) ($outcomes[$outcome] ?? 0);
                    $current = ($filters['outcome'] ?? null) === $outcome;
                    $link = array_diff_key($query, ['outcome' => true, 'page' => true]) + ($current ? [] : ['outcome' => $outcome]);
                    ?>
                    <li class="<?= $count === 0 ? 'is-zero' : '' ?><?= $current ? ' is-active' : '' ?>">
                        <a href="<?= e(url('/audit', $link)) ?>"<?= $current ? ' aria-current="true"' : '' ?>
                           title="<?= e($current ? 'Show every outcome again' : 'Show only ' . strtolower(label($outcome)) . ' entries') ?>">
                            <?= status_badge('audit', $outcome) ?>
                            <span class="ws-audit-outcome-count"><?= e(Chart::number($count)) ?></span>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </div>

    <?php if ($entries === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-search') ?></div>
            <p>No audit entries match these filters.</p>
            <?php if ($active > 0): ?>
                <div class="actions"><a class="btn btn-small" href="<?= e(url('/audit')) ?>">Clear filters</a></div>
            <?php endif; ?>
        </div>
    <?php else: ?>
        <div class="table-wrap ws-audit-wrap">
            <table class="table table-keep ws-audit-table">
                <thead>
                <tr>
                    <th scope="col">When</th>
                    <th scope="col">Action</th>
                    <th scope="col">Actor</th>
                    <th scope="col">Record</th>
                    <th scope="col">Outcome</th>
                    <th scope="col">Details</th>
                </tr>
                </thead>
                <?php foreach ($days as $day): ?>
                    <tbody class="ws-audit-day">
                    <tr class="ws-audit-day-head">
                        <th scope="rowgroup" colspan="6">
                            <div class="ws-audit-day-bar">
                                <span class="ws-audit-day-name">
                                    <?php if ($day['label'] !== ''): ?><strong><?= e($day['label']) ?></strong><?php endif; ?>
                                    <span><?= e($day['date']) ?></span>
                                </span>
                                <span class="ws-audit-day-count"><?= e($plural($day['total'], 'entry', 'entries')) ?><?= $day['shown'] < $day['total'] ? e(' · ' . Chart::number($day['shown']) . ' on this page') : '' ?></span>
                            </div>
                        </th>
                    </tr>
                    <?php foreach ($day['entries'] as $entry): ?>
                        <?php
                        $pairs = $entry['context_pairs'];
                        if ($entry['purpose'] !== null) {
                            array_unshift($pairs, ['key' => 'Purpose', 'value' => (string) $entry['purpose_text']]);
                        }
                        $shown = array_slice($pairs, 0, $visiblePairs);
                        $more = array_slice($pairs, $visiblePairs);
                        if ($entry['digest'] !== null) {
                            $more[] = ['key' => 'Query digest', 'value' => substr((string) $entry['digest'], 0, 16) . '…', 'code' => true];
                        }
                        $more[] = ['key' => 'IP address', 'value' => (string) $entry['ip']];
                        ?>
                        <tr>
                            <td class="ws-audit-when">
                                <time class="ws-audit-time" datetime="<?= e(str_replace(' ', 'T', substr((string) $entry['when'], 0, 19))) ?>"><?= e(substr((string) $entry['when'], 11, 8)) ?></time>
                                <?php /* integrity-viz: with the chain layer on, the entry's Merkle proof (chain.css §5c). */ ?>
                                <?php if (($entry['proof'] ?? null) !== null): ?>
                                    <?php [$proofText, $proofIcon] = match ($entry['proof']['state']) {
                                        'anchored' => ['Proof', 'shield-check'],
                                        'batched' => ['Proof · anchoring', 'clock'],
                                        default => ['Awaiting batch', 'clock'],
                                    }; ?>
                                    <a class="iv-audit-proof is-<?= e($entry['proof']['state']) ?>" href="<?= e(url('/audit/proofs/' . $entry['id'])) ?>"
                                       title="<?= e($entry['proof']['state'] === 'anchored' ? 'Its Merkle proof against the root anchored in block ' . number_format((int) $entry['proof']['block_number']) : 'Its proof, once its batch is anchored') ?>"><?= icon($proofIcon) ?><?= e($proofText) ?></a>
                                <?php endif; ?>
                            </td>
                            <td class="ws-audit-what">
                                <span class="ws-audit-action"><?= e($entry['action_label']) ?></span>
                                <code class="ws-audit-code"><?= e($entry['action']) ?></code>
                            </td>
                            <td class="ws-audit-who">
                                <strong class="ws-audit-actor"><?= e($entry['actor']) ?></strong>
                                <?php if ($entry['actor_identifier'] !== null): ?><span class="ws-audit-login"><?= e($entry['actor_identifier']) ?></span><?php endif; ?>
                                <span class="ws-audit-role"><?= e(label(str_replace('.', ' ', (string) ($entry['actor_role'] ?? 'anonymous')))) ?><?= $entry['institution'] !== null ? ' · ' . e($entry['institution']) : '' ?></span>
                            </td>
                            <td class="ws-audit-record">
                                <?php if ($entry['subject_type'] !== null): ?>
                                    <span class="ws-audit-record-type"><?= e(label($entry['subject_type'])) ?></span>
                                    <?= $entry['subject'] !== null ? '<span class="ref">' . e($entry['subject']) . '</span>' : '<span class="muted">—</span>' ?>
                                <?php else: ?>
                                    <span class="muted ws-audit-none">No record</span>
                                <?php endif; ?>
                            </td>
                            <?php // Success is the norm: quiet text, so the denied, failed and no-match pills stand out. ?>
                            <td class="ws-audit-outcome"><?= $entry['outcome'] === 'success' ? '<span class="muted">' . e(label('success')) . '</span>' : status_badge('audit', (string) $entry['outcome']) ?></td>
                            <td class="ws-audit-details">
                                <?php /* Wide: the first three details as chips, the rest behind "n more". A phone card
                                    folds them all behind one "Show n details" (the chips are repeated inside it and
                                    only one copy is ever displayed). */ ?>
                                <?php if ($shown !== []): ?>
                                    <dl class="ws-audit-kv ws-audit-kv-shown">
                                        <?php foreach ($shown as $pair): ?>
                                            <div><dt><?= e($pair['key']) ?></dt><dd><?= e($pair['value']) ?></dd></div>
                                        <?php endforeach; ?>
                                    </dl>
                                <?php endif; ?>
                                <details class="ws-audit-more">
                                    <summary><span class="ws-audit-more-wide"><?= e(count($more) . ' more') ?></span><span class="ws-audit-more-narrow"><?= e('Show ' . (count($shown) + count($more)) . ' details') ?></span></summary>
                                    <?php if ($shown !== []): ?>
                                        <dl class="ws-audit-kv ws-audit-kv-lead">
                                            <?php foreach ($shown as $pair): ?>
                                                <div><dt><?= e($pair['key']) ?></dt><dd><?= e($pair['value']) ?></dd></div>
                                            <?php endforeach; ?>
                                        </dl>
                                    <?php endif; ?>
                                    <dl class="ws-audit-kv">
                                        <?php foreach ($more as $pair): ?>
                                            <div><dt><?= e($pair['key']) ?></dt><dd><?= !empty($pair['code']) ? '<code>' . e($pair['value']) . '</code>' : e($pair['value']) ?></dd></div>
                                        <?php endforeach; ?>
                                    </dl>
                                </details>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                <?php endforeach; ?>
            </table>
        </div>
        <?php $path = '/audit'; require __DIR__ . '/../partials/pagination.php'; ?>
    <?php endif; ?>
</section>
