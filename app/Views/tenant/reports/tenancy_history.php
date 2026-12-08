<?php
/**
 * Printable tenancy history of the signed-in tenant (§5.12). Menus are hidden when printed.
 *
 * A milestone rail of the tenant's own confirmed residences (oldest first, the latest six) sits
 * above the table, which stays the record. A confirmed tenancy that has not started is shown as
 * upcoming, never as the present residence.
 *
 * @var array{name: string, tvms_reference: string}|null $profile
 * @var list<array<string, mixed>> $tenancies
 * @var list<array{label: string, from: string, to: string|null, state: string, status: string}> $rail
 * @var array{reference: string, generated_at: string} $meta
 */
$first = $tenancies === [] ? null : $tenancies[count($tenancies) - 1];
?>
<div class="page-header">
    <div>
        <h1>Tenancy history report</h1>
        <?php if ($profile !== null): ?>
            <p class="mb-0"><strong><?= e($profile['name']) ?></strong> · POTVMS reference <span class="ref"><?= e($profile['tvms_reference']) ?></span></p>
        <?php endif; ?>
    </div>
    <div class="actions">
        <button type="button" class="btn" data-print>Print</button>
        <a class="btn" href="<?= e(url('/tenant/tenancies')) ?>">My tenancies</a>
    </div>
</div>

<p class="ws-rpt-meta">
    Report reference <span class="ref"><?= e($meta['reference']) ?></span> · generated <?= e(format_date($meta['generated_at'], true)) ?>.
    Lists tenancies you have confirmed. To print or save as PDF, use your browser's print command; menus are left out of the printout.
    This report is a summary for your records, not a proof of residence certificate.
</p>

<?php if ($profile === null): ?>
    <section class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('identity-check') ?></div>
            <p>Your identity profile has not been set up yet, so there is no tenancy history to show.</p>
        </div>
    </section>
<?php elseif ($tenancies === []): ?>
    <section class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-documents') ?></div>
            <p>You have no confirmed tenancies yet.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/tenant/tenancies')) ?>">See your invitations</a></div>
        </div>
    </section>
<?php else: ?>
    <div class="ws-rpt">
        <section class="card" aria-labelledby="rpt-rail">
            <div class="section-head">
                <div>
                    <h2 id="rpt-rail">Where you have lived</h2>
                    <p class="muted"><?= e(count($tenancies) . ' confirmed ' . (count($tenancies) === 1 ? 'tenancy' : 'tenancies')
                        . ' since ' . format_date((string) $first['start_date'])
                        . (count($tenancies) > count($rail) ? ' (the latest ' . count($rail) . ' shown here)' : '') . '.') ?></p>
                </div>
            </div>
            <ol class="timeline-rail ws-rpt-rail" aria-label="Residences, oldest first">
                <?php foreach ($rail as $item): ?>
                    <?php
                    $class = match ($item['state']) {
                        'done' => ' class="is-done"',
                        'current' => ' class="is-current" aria-current="step"',
                        default => '',
                    };
                    $when = match ($item['state']) {
                        'done' => format_date($item['from']) . ' – ' . ($item['to'] !== null ? format_date($item['to']) : 'ended'),
                        'current' => 'Since ' . format_date($item['from']) . ($item['status'] === 'disputed' ? ' · disputed' : ''),
                        default => 'Moves in ' . format_date($item['from']),
                    };
                    ?>
                    <li<?= $class ?>><span class="rail-label"><?= e($item['label']) ?></span><span class="rail-date"><?= e($when) ?></span></li>
                <?php endforeach; ?>
            </ol>
        </section>

        <div class="section-head section-head-lg ws-rpt-tables-head">
            <div>
                <h2 id="rpt-tables">Every confirmed tenancy</h2>
                <p class="muted">Newest first, with the landlord and the dates on record.</p>
            </div>
        </div>
        <section class="card ws-rpt-record" aria-labelledby="rpt-tables">
            <div class="table-wrap">
                <table class="table">
                    <thead>
                    <tr>
                        <th scope="col">Tenancy</th>
                        <th scope="col">Property address</th>
                        <th scope="col">Landlord</th>
                        <th scope="col">From</th>
                        <th scope="col">To</th>
                        <th scope="col">Status</th>
                    </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($tenancies as $t): ?>
                        <tr>
                            <td class="ref"><?= e($t['reference']) ?></td>
                            <td>
                                <?= e($t['address']) ?><?= $t['unit'] !== null ? ' (' . e($t['unit']) . ')' : '' ?>, <?= e($t['city']) ?>
                                <br><span class="muted small"><?= str_starts_with(strtoupper((string) $t['stand_number']), 'STAND') ? '' : 'Stand ' ?><?= e($t['stand_number']) ?></span>
                            </td>
                            <td><?= e($t['landlord']) ?></td>
                            <td class="nowrap"><?= e(format_date($t['start_date'])) ?></td>
                            <td class="nowrap">
                                <?php if ($t['moved_out_on'] !== null): ?>
                                    <?= e(format_date($t['moved_out_on'])) ?>
                                <?php elseif ($t['end_date'] !== null): ?>
                                    <?= e(format_date($t['end_date'])) ?>
                                <?php else: ?>
                                    <?= $t['status'] === 'active' && $t['start_date'] <= date('Y-m-d') ? 'Present' : '—' ?>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (in_array($t['status'], ['active', 'disputed'], true) && $t['start_date'] > date('Y-m-d')): ?>
                                    <span class="badge badge-info">Upcoming</span>
                                <?php else: ?>
                                    <?= status_badge('tenancy', (string) $t['status']) ?>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </section>
    </div>
<?php endif; ?>
