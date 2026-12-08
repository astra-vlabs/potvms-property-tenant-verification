<?php
/**
 * One institution, its accounts and its status controls (§5.2).
 *
 * @var array<string, mixed> $institution
 * @var list<array<string, mixed>> $members
 * @var int $properties
 * @var array<string, string> $types
 * @var array<string, string> $levels
 * @var array{labels: list<string>, totals: list<int>, series: array<string, list<int>>, total: int, verified: int, from: string, to: string}|null $activity
 */

use App\Core\Chart;
use App\Services\Dashboards\AdminDashboardInstitutionChecks;

$active = $institution['status'] === 'active';
$isLandlordType = in_array($institution['type'], ['individual_landlord', 'managing_agency'], true);
?>
<div class="page-header">
    <div>
        <h1><?= e($institution['name']) ?></h1>
        <p class="muted mb-0"><?= status_badge('institution', (string) $institution['status']) ?> Code <span class="ref"><?= e($institution['code']) ?></span> · <?= e($levels[$institution['access_level']] ?? label((string) $institution['access_level'])) ?> · created <?= e(format_date((string) $institution['created_at'], true)) ?></p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/admin/institutions')) ?>">All institutions</a>
        <a class="btn" href="<?= e(url('/admin/institutions/' . $institution['id'] . '/edit')) ?>">Edit</a>
        <a class="btn btn-primary" href="<?= e(url('/admin/users/new')) ?>">New account</a>
    </div>
</div>

<div class="grid grid-2">
    <section class="card">
        <h2>Details</h2>
        <dl class="dl">
            <dt>Type</dt>
            <dd><?= e($types[$institution['type']] ?? label((string) $institution['type'])) ?></dd>
            <dt>Access level</dt>
            <dd><?= e($levels[$institution['access_level']] ?? label((string) $institution['access_level'])) ?></dd>
            <dt>Status</dt>
            <dd><?= status_badge('institution', (string) $institution['status']) ?></dd>
            <?php if ($institution['status_reason'] !== null): ?>
                <dt>Status reason</dt>
                <dd><?= e($institution['status_reason']) ?></dd>
            <?php endif; ?>
            <dt>Contact email</dt>
            <dd><?= e($institution['contact_email'] ?? '—') ?></dd>
            <dt>Contact phone</dt>
            <dd><?= e($institution['contact_phone'] ?? '—') ?></dd>
            <?php if ($institution['type'] === 'council'): ?>
                <dt>Jurisdiction city</dt>
                <dd><?= e($institution['jurisdiction_city'] ?? 'Not set: Population insights stay empty') ?></dd>
            <?php endif; ?>
            <?php if ($isLandlordType): ?>
                <dt>Managed properties</dt>
                <dd><?= e($properties) ?></dd>
            <?php endif; ?>
            <dt>Last updated</dt>
            <dd><?= e(format_date((string) $institution['updated_at'], true)) ?></dd>
        </dl>
    </section>

    <section class="card">
        <?php if ($active): ?>
            <h2>Suspend institution</h2>
            <p class="muted">Every account of this institution is signed out and blocked immediately, until it is reactivated.</p>
            <form method="post" action="<?= e(url('/admin/institutions/' . $institution['id'] . '/suspend')) ?>"
                  data-confirm="Suspend <?= e($institution['name']) ?>? All its users lose access immediately." novalidate>
                <?= csrf_field() ?>
                <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                    <label for="reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <input id="reason" name="reason" type="text" required maxlength="255" value="<?= e(old('reason')) ?>">
                    <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-danger">Suspend</button>
            </form>
        <?php else: ?>
            <h2>Reactivate institution</h2>
            <p class="muted">Its active accounts will be able to sign in again.</p>
            <form method="post" action="<?= e(url('/admin/institutions/' . $institution['id'] . '/reactivate')) ?>" novalidate>
                <?= csrf_field() ?>
                <div class="field<?= error('reason') !== null ? ' has-error' : '' ?>">
                    <label for="reason">Reason <span class="req" aria-hidden="true">*</span></label>
                    <input id="reason" name="reason" type="text" required maxlength="255" value="<?= e(old('reason')) ?>">
                    <?php if (error('reason') !== null): ?><span class="error-text"><?= e(error('reason')) ?></span><?php endif; ?>
                </div>
                <button type="submit" class="btn btn-primary">Reactivate</button>
            </form>
        <?php endif; ?>
    </section>
</div>

<?php if ($activity !== null): ?>
    <?php
    $shortDate = static fn (string $d): string => (new DateTimeImmutable($d))->format('j M');
    $notVerified = $activity['total'] - $activity['verified'];
    $activityTitle = match (true) {
        $activity['total'] === 0 => 'No checks in the last ' . AdminDashboardInstitutionChecks::WEEKS . ' weeks',
        $notVerified === 0 => 'Every check verified',
        default => Chart::number($activity['verified'] / $activity['total'] * 100) . '% of checks verified',
    };
    ?>
    <div class="dash ws-admin-activity">
        <section class="span-7" aria-label="Checks per week">
            <?= Chart::line('Checks per week', $activity['total'] > 0 ? $activity['labels'] : [], [['name' => 'Checks', 'values' => $activity['totals']]], [
                'subtitle' => AdminDashboardInstitutionChecks::WEEKS . ' weeks, ' . $shortDate($activity['from']) . ' to ' . $shortDate($activity['to']) . ' · checks by this institution',
                'summary' => ['value' => $activity['total'], 'label' => 'checks'],
                'xLabel' => 'Week starting',
                'height' => 256,
                'panel' => true,
                'heading' => 'h2',
                'id' => 'institution-checks-weekly',
                'empty' => 'This institution has made no checks in the last ' . AdminDashboardInstitutionChecks::WEEKS . ' weeks.',
            ]) ?>
        </section>
        <section class="span-5" aria-label="Checks that did not verify">
            <?= Chart::stacked($activityTitle, $activity['labels'], array_values(array_map(
                static fn (string $key, array $meta): array => ['name' => $meta[0], 'status' => $meta[1], 'values' => $activity['series'][$key]],
                array_keys(AdminDashboardInstitutionChecks::NOT_VERIFIED),
                AdminDashboardInstitutionChecks::NOT_VERIFIED,
            )), [
                'status' => true,
                'orientation' => 'vertical',
                'subtitle' => 'Checks that did not verify, by week',
                'summary' => ['value' => $notVerified, 'label' => 'did not verify'],
                'xLabel' => 'Week starting',
                'height' => 200,
                'panel' => true,
                'heading' => 'h2',
                'id' => 'institution-checks-outcomes',
                'empty' => $activity['total'] === 0 ? 'No checks to break down.' : 'Every check in these weeks verified.',
            ]) ?>
        </section>
    </div>
<?php endif; ?>

<section class="card">
    <div class="section-head">
        <div>
            <h2>Accounts</h2>
            <p class="muted"><?= count($members) === 1 ? '1 account' : e(count($members)) . ' accounts' ?> attached to this institution.</p>
        </div>
    </div>
    <?php if ($members === []): ?>
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No accounts are attached yet.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/admin/users/new')) ?>">New account</a></div>
        </div>
    <?php else: ?>
        <div class="table-wrap">
            <table class="table">
                <thead>
                <tr><th scope="col">Name</th><th scope="col">Sign-in</th><th scope="col">Role</th><th scope="col">Status</th><th scope="col">Last sign-in</th></tr>
                </thead>
                <tbody>
                <?php foreach ($members as $member): ?>
                    <tr>
                        <td><a href="<?= e(url('/admin/users/' . $member['id'])) ?>"><?= e($member['display_name']) ?></a></td>
                        <td><?= e($member['identifier']) ?><?= $member['registry_number'] !== null ? ' · ' . e($member['registry_number']) : '' ?></td>
                        <td><?= e(label((string) ($member['institution_role'] ?? $member['role']))) ?></td>
                        <td><?= status_badge('user', (string) $member['status']) ?></td>
                        <td class="nowrap"><?= e(format_date($member['last_login_at'] !== null ? (string) $member['last_login_at'] : null, true)) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</section>
