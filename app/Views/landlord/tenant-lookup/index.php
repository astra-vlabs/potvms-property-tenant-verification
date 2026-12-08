<?php
/**
 * Landlord tenant lookup before letting (§5.5, §5.10): minimum-disclosure result only.
 *
 * @var array{found: bool, reference: string, at: string, by: string, tenant: array<string, mixed>|null, ratings: array<string, mixed>|null}|null $result
 * @var string $by
 */

use App\Core\Chart;

$by = (string) old('by', $by);
$average = static fn (mixed $value): string => $value === null ? '—' : number_format((float) $value, 1) . ' / 5';
?>
<div class="page-header">
    <div>
        <h1>Tenant lookup</h1>
        <p class="muted mb-0">
            Check a prospective tenant before letting. You see only their name, POTVMS reference, trust tier,
            how many past tenancies they have, whether they are currently in a tenancy, a summary of their
            tenancy history and of landlord ratings — never addresses or other landlords' details.
        </p>
    </div>
</div>

<div class="dash">
    <section class="card span-7" aria-label="Look up a tenant">
        <?php require __DIR__ . '/../../partials/form_errors.php'; ?>
        <form method="post" action="<?= e(url('/landlord/tenant-lookup')) ?>" novalidate>
            <?= csrf_field() ?>
            <div class="field">
                <span class="label">Search by <span class="req" aria-hidden="true">*</span></span>
                <label class="checkbox"><input type="radio" name="by" value="reference"<?= $by === 'reference' ? ' checked' : '' ?>> POTVMS reference (e.g. TV-7K3Q-9XPA)</label>
                <label class="checkbox"><input type="radio" name="by" value="national_id"<?= $by === 'national_id' ? ' checked' : '' ?>> National ID (e.g. 63-123456 A 42)</label>
            </div>
            <div class="field<?= error('query') !== null ? ' has-error' : '' ?>">
                <label for="query">POTVMS reference or national ID <span class="req" aria-hidden="true">*</span></label>
                <input id="query" name="query" type="text" required maxlength="40" autocomplete="off">
                <span class="hint">Every lookup is recorded in the audit log with the purpose "tenant vetting" and counts towards an hourly limit.</span>
                <?php if (error('query') !== null): ?><span class="error-text"><?= e(error('query')) ?></span><?php endif; ?>
            </div>
            <button type="submit" class="btn btn-primary"><?= icon('search') ?>Look up tenant</button>
        </form>
    </section>

    <section class="card card-canvas span-5 ws-ll-lookup-aside" aria-labelledby="ll-lookup-what">
        <h2 id="ll-lookup-what">What a lookup shows</h2>
        <ul class="list-check">
            <li>Name and POTVMS reference</li>
            <li>Trust tier: how far the identity has been checked</li>
            <li>Number of past tenancies, and whether they live somewhere now</li>
            <li>Years of verified residence, disputes, and whether a proof of residence is current</li>
            <li>Who lives with them: household size, relationships and age bands (no names)</li>
            <li>A summary of landlord ratings, disputed ones set aside</li>
        </ul>
        <p class="ws-ll-lookup-never"><?= icon('shield') ?><span>Never an address, an identity number or another landlord's name.</span></p>
    </section>
</div>

<?php if ($result !== null): ?>
    <?php if (!$result['found']): ?>
        <section class="result result-warning" aria-live="polite">
            <p class="result-title">No matching tenant</p>
            <p>
                No registered tenant matches that <?= e($result['by'] === 'reference' ? 'POTVMS reference' : 'national ID') ?>.
                You can still create a tenancy and invite the person by national ID; it is linked when they register.
            </p>
            <p class="small mb-0">Lookup reference <span class="ref"><?= e($result['reference']) ?></span> · <?= e(format_date($result['at'], true)) ?></p>
        </section>
    <?php else: ?>
        <?php $tenant = $result['tenant']; $ratings = $result['ratings']; ?>
        <section class="result result-valid" aria-live="polite">
            <p class="result-title">Tenant found</p>
            <dl class="dl">
                <dt>Name</dt>
                <dd><?= e($tenant['name']) ?></dd>
                <dt>POTVMS reference</dt>
                <dd class="ref"><?= e($tenant['tvms_reference']) ?></dd>
                <dt>Trust tier</dt>
                <dd><?= e(label($tenant['trust_tier'])) ?></dd>
                <dt>Past tenancies</dt>
                <dd><?= e($tenant['past_tenancies']) ?></dd>
                <dt>Currently in a tenancy</dt>
                <dd><?= $tenant['currently_housed'] ? 'Yes' : 'No' ?><?php if (!$tenant['currently_housed'] && $tenant['upcoming_start'] !== null): ?>
                    — a confirmed tenancy has not begun yet <span class="badge badge-info">Starts <?= e(format_date($tenant['upcoming_start'])) ?></span><?php endif; ?></dd>
            </dl>
            <p class="small mb-0 mt-1">Lookup reference <span class="ref"><?= e($result['reference']) ?></span> · <?= e(format_date($result['at'], true)) ?></p>
        </section>

        <?php $history = $result['history']; ?>
        <section class="card" aria-labelledby="ll-lookup-history">
            <div class="section-head">
                <div>
                    <h2 id="ll-lookup-history">Tenancy history summary</h2>
                    <p class="muted">Confirmed tenancies only, counted across every landlord. No addresses and no other landlord's name.</p>
                </div>
            </div>
            <div class="kpi-row">
                <?= Chart::statTile('Past tenancies', (int) $history['past_tenancies'], ['hint' => 'ended or terminated']) ?>
                <?= Chart::statTile('Verified residence', $history['verified_words'], ['hint' => 'in total, under confirmed tenancies', 'zero' => false]) ?>
                <?= Chart::statTile('Disputed tenancies', (int) $history['disputes'], ['hint' => 'ever disputed by either party']) ?>
                <?= Chart::statTile('Proof of residence', $history['current_proof'] ? 'Current' : 'None', ['hint' => $history['current_proof'] ? 'a valid certificate now' : 'no valid certificate now', 'zero' => false]) ?>
            </div>
        </section>

        <?php
        $panel = $result['household'];
        $panelId = 'll-lookup-household';
        $panelClass = '';
        $panelEmbedded = false;
        $panelAction = null;
        require __DIR__ . '/../../partials/household-panel.php';
        ?>

        <section class="card">
            <h2>Landlord ratings summary</h2>
            <?php if ((int) $ratings['count'] === 0): ?>
                <p class="ws-tn-quiet">No ratings within the retention period.</p>
            <?php else: ?>
                <div class="kpi-row">
                    <?= Chart::statTile('Ratings', (int) $ratings['count'], ['hint' => 'within the retention period']) ?>
                    <?= Chart::statTile('Rent payment', $average($ratings['avg_rent_payment'])) ?>
                    <?= Chart::statTile('Property care', $average($ratings['avg_property_care'])) ?>
                    <?= Chart::statTile('Lease compliance', $average($ratings['avg_lease_compliance'])) ?>
                </div>
                <?php if ((int) $ratings['disputed'] > 0): ?>
                    <p class="mt-1 mb-0">
                        <span class="badge badge-warning"><?= e($ratings['disputed']) ?> disputed</span>
                        The tenant disputes <?= (int) $ratings['disputed'] === 1 ? 'one rating' : e($ratings['disputed']) . ' ratings' ?>;
                        disputed ratings are excluded from the averages until resolved.
                    </p>
                <?php endif; ?>
            <?php endif; ?>
        </section>
    <?php endif; ?>
<?php endif; ?>
