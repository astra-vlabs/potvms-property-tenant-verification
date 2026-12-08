<?php
/**
 * The officer's active cases: one card per grant, soonest end first, with the time left.
 *
 * @var list<array<string, mixed>> $cases each with window (ZrpGrantWindow): value, max, unit, left_text, window_text, soon
 */

$count = count($cases);
?>
<div class="page-header">
    <div>
        <h1>Active cases</h1>
        <p class="muted">Approved access you can use now. Access ends automatically at the expiry shown.</p>
    </div>
    <div class="actions">
        <a class="btn" href="<?= e(url('/zrp/requests')) ?>">My requests</a>
    </div>
</div>

<?php if ($cases === []): ?>
    <section class="card">
        <div class="empty-state empty-state-compact">
            <div class="empty-art"><?= illustration('empty-inbox') ?></div>
            <p>No active cases. Access starts once a supervisor approves one of your requests.</p>
            <div class="actions"><a class="btn btn-small" href="<?= e(url('/zrp/requests')) ?>">My requests</a></div>
        </div>
    </section>
<?php else: ?>
    <div class="dash">
        <?php foreach ($cases as $case): ?>
            <?php $window = $case['window']; ?>
            <?php // Each case as a compact record (the request page's document, smaller): the green edge of an active grant. ?>
            <article class="record-hero record-hero-compact is-valid ws-zrp-grant <?= $count === 1 ? 'span-12' : 'span-6' ?>" aria-labelledby="case-<?= e($case['reference']) ?>">
                <div class="record-main">
                    <div class="record-head">
                        <h2 id="case-<?= e($case['reference']) ?>">
                            <a class="record-ref" href="<?= e(url('/zrp/cases/' . $case['id'])) ?>"><?= e($case['reference']) ?></a>
                        </h2>
                        <?= status_badge('zrp', 'approved', 'Active') ?>
                    </div>
                    <dl class="record-facts ws-zrp-facts">
                        <div><dt>Docket</dt><dd class="mono"><?= e($case['docket']) ?></dd></div>
                        <div><dt>Subjects</dt><dd><?= e($case['approved_subject_count']) ?> of <?= e($case['subject_count']) ?> approved</dd></div>
                        <div class="record-fact-wide"><dt>Approved scope</dt><dd>
                            <?php foreach ($case['approved_scope'] as $scope): ?><span class="badge badge-plain"><?= e(label($scope)) ?></span> <?php endforeach; ?>
                        </dd></div>
                    </dl>
                    <?php
                    $meterWindow = $window;
                    $meterLabel = 'Time left';
                    $meterHint = ucfirst($window['window_text']) . ' · access ends ' . format_date($case['expires_at'], true);
                    $meterClass = 'ws-zrp-grant-meter';
                    require __DIR__ . '/../partials/grant_meter.php';
                    ?>
                    <div class="actions">
                        <a class="btn btn-primary btn-small" href="<?= e(url('/zrp/cases/' . $case['id'])) ?>">Open case <?= icon('arrow-right') ?></a>
                        <a class="btn btn-small" href="<?= e(url('/zrp/requests/' . $case['id'])) ?>">Request details</a>
                    </div>
                </div>
            </article>
        <?php endforeach; ?>
    </div>
<?php endif; ?>
