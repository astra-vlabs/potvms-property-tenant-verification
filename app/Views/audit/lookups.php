<?php
/**
 * "Lookup activity" (new-upgrade/LOOKUPS-PLAN.md): every stakeholder lookup — who, role, institution, gate, purpose
 * and outcome — never the query, the result or the free-text purpose (only whether one was given). Read-only.
 *
 * @var list<array<string, mixed>> $rows
 * @var int $total
 * @var int $page
 * @var int $per_page
 * @var array{kind: string|null, outcome: string|null} $filters
 * @var array<string, int> $by_kind
 * @var array<string, int> $by_outcome
 * @var int $summary_days
 * @var array<string, string> $kind_labels
 * @var array<string, string> $gate_labels
 * @var array<string, array<string, string>> $purpose_labels
 */

use App\Core\Chart;

$outcomeText = ['success' => 'Shown', 'submitted' => 'Request started', 'no_match' => 'No match', 'denied' => 'Gate refused'];
$outcomeTone = ['success' => 'success', 'submitted' => 'success', 'no_match' => 'no_match', 'denied' => 'denied'];
$chip = static fn (array $q): string => url('/audit/lookups', array_filter($q, static fn ($v): bool => $v !== null));
$purposeLabel = static fn (string $kind, string $code): string => $purpose_labels[$kind][$code] ?? label($code);
$byLabels = [
    'national_id' => 'National ID', 'passport' => 'Passport', 'reference' => 'POTVMS reference', 'certificate' => 'Certificate reference',
    'birth_certificate' => 'Birth certificate', 'stand_number' => 'Stand number', 'landlord_entity' => 'Landlord code',
];
$allRecent = array_sum($by_kind);
?>
<div class="page-header">
    <div>
        <h1>Lookup activity</h1>
        <p class="muted mb-0">Every lookup made in POTVMS, matched or not: who looked, through which gate and why. What was searched for and what was shown are never recorded.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/audit', ['action' => 'lookup.', 'match' => 'prefix'])) ?>">Lookup entries in the audit log</a>
    </div>
</div>

<div class="dash">
    <div class="kpi-row span-12">
        <?= Chart::statTile('Lookups', $allRecent, ['hint' => 'last ' . $summary_days . ' days']) ?>
        <?= Chart::statTile('No match', (int) $by_outcome['no_match'], ['hint' => 'searched, nothing found']) ?>
        <?= Chart::statTile('Gate refused', (int) $by_outcome['denied'], ['hint' => 'no consent, outside jurisdiction']) ?>
        <?= Chart::statTile('ZRP requests started', (int) $by_kind['zrp'], ['hint' => 'awaiting or past supervision']) ?>
    </div>

    <section class="span-12 ws-lk-activity" aria-labelledby="lk-activity-title">
        <div class="section-head"><div><h2 id="lk-activity-title">Lookups</h2><p class="muted"><?= e($total) ?> <?= $total === 1 ? 'lookup' : 'lookups' ?> match, newest first.</p></div></div>
        <div class="toolbar">
            <nav class="chip-group" aria-label="Filter by lookup">
                <a class="chip" href="<?= e($chip(['outcome' => $filters['outcome']])) ?>"<?= $filters['kind'] === null ? ' aria-current="true"' : '' ?>>All</a>
                <?php foreach ($kind_labels as $kind => $text): ?>
                    <a class="chip" href="<?= e($chip(['kind' => $kind, 'outcome' => $filters['outcome']])) ?>"<?= $filters['kind'] === $kind ? ' aria-current="true"' : '' ?>><?= e($text) ?> <span class="count"><?= e($by_kind[$kind] ?? 0) ?></span></a>
                <?php endforeach; ?>
            </nav>
            <nav class="chip-group" aria-label="Filter by outcome">
                <?php foreach ($outcomeText as $outcome => $text): ?>
                    <a class="chip" href="<?= e($chip(['kind' => $filters['kind'], 'outcome' => $filters['outcome'] === $outcome ? null : $outcome])) ?>"<?= $filters['outcome'] === $outcome ? ' aria-current="true"' : '' ?>><?= e($text) ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
        <div class="card">
            <?php if ($rows === []): ?>
                <div class="empty-state empty-state-compact">
                    <div class="empty-art"><?= illustration('empty-search') ?></div>
                    <p>No lookups match this filter.</p>
                </div>
            <?php else: ?>
                <div class="table-wrap">
                    <table class="table">
                        <thead>
                        <tr>
                            <th scope="col">Lookup</th>
                            <th scope="col">When</th>
                            <th scope="col">Who</th>
                            <th scope="col">Gate</th>
                            <th scope="col">Searched by</th>
                            <th scope="col">Purpose</th>
                            <th scope="col">Outcome</th>
                        </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($rows as $row): ?>
                            <tr>
                                <td><span class="ref"><?= e($row['reference']) ?></span><span class="ws-lk-purpose-note"><?= e($kind_labels[$row['lookup_kind']] ?? label($row['lookup_kind'])) ?></span></td>
                                <td class="nowrap"><?= e(format_date((string) $row['created_at'], true)) ?></td>
                                <td><?= e($row['actor_name']) ?><span class="ws-lk-purpose-note"><?= e(label(str_replace('institution.', '', (string) $row['actor_role']))) ?><?= $row['institution_name'] !== null ? ' · ' . e($row['institution_name']) : '' ?></span></td>
                                <td><?= e($gate_labels[$row['gate']] ?? label($row['gate'])) ?><?php if ($row['request_reference'] !== null): ?><span class="ws-lk-purpose-note">Request <?= e($row['request_reference']) ?></span><?php endif; ?></td>
                                <td><?= e($byLabels[$row['search_by']] ?? label($row['search_by'])) ?></td>
                                <td><?= e($purposeLabel((string) $row['lookup_kind'], (string) $row['purpose_code'])) ?><?php if ((int) $row['has_purpose_text'] === 1): ?><span class="ws-lk-purpose-note">Free text given (stored encrypted)</span><?php endif; ?></td>
                                <td><?= status_badge('audit', $outcomeTone[$row['outcome']] ?? null, $outcomeText[$row['outcome']] ?? null) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
            <?php
            $perPage = $per_page;
            $path = '/audit/lookups';
            $query = array_filter($filters, static fn ($v): bool => $v !== null);
            require __DIR__ . '/../partials/pagination.php';
            ?>
        </div>
    </section>
</div>
