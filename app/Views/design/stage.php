<?php
/**
 * Design gallery — the certificate stage (partials/certificate-stage.php; docs/design-system.md §8), rendered
 * inside /_design (?only=stage). The landing shows it redacted on its ink band; a workspace shows the tenant's
 * own certificate, real mode, on an ink panel, with the phone answering for its status. Sample data only;
 * the QR geometry of a made-up link comes from DesignController.
 *
 * @var array{size: int, path: string}|null $stageQr
 */
$stageToday = new DateTimeImmutable('today');
$stageSamples = [
    'valid' => [
        'reference' => 'POR-2026-DEMO01',
        'holder' => 'Tendai Moyo',
        'address' => 'Flat 4, Stand 204 Hillside Road, Hillside',
        'city' => 'Harare',
        'issued' => $stageToday->modify('-5 days')->format('Y-m-d'),
        'validUntil' => $stageToday->modify('+85 days')->format('Y-m-d'),
        'status' => 'valid',
        'qr' => $stageQr ?? null,
    ],
    'expired' => [
        'reference' => 'POR-2025-8QHM2A',
        'holder' => 'Tendai Moyo',
        'address' => null,
        'city' => 'Harare',
        'issued' => $stageToday->modify('-150 days')->format('Y-m-d'),
        'validUntil' => $stageToday->modify('-60 days')->format('Y-m-d'),
        'status' => 'expired',
        'qr' => null,
    ],
    'revoked' => [
        'reference' => 'POR-2026-K7TR4C',
        'holder' => 'Rudo Chikore',
        'address' => '12 Fife Avenue, Avenues, Harare',
        'issued' => $stageToday->modify('-40 days')->format('Y-m-d'),
        'validUntil' => $stageToday->modify('+50 days')->format('Y-m-d'),
        'status' => 'revoked',
        'statusDate' => $stageToday->modify('-3 days')->format('Y-m-d'),
        'qr' => null,
    ],
];
?>
<section class="ds-section" id="stage" aria-labelledby="ds-stage">
<h2 id="ds-stage">Certificate stage</h2>
<p class="ds-intro">One composition for the landing's product moment and a tenant's own certificate: the certificate drawn
    like the PDF and a phone that has just checked it. Redacted on the landing (bars for the holder), real on the
    tenant's certificate page, where the phone answers Valid, Expired or Revoked the way the public check page does.
    The paper never changes: a printed copy looks intact whatever its status.</p>

<div class="stack-lg">
    <?php
    $stage = $stageSamples['valid'] + ['panel' => true];
    require dirname(__DIR__) . '/partials/certificate-stage.php';
    ?>

    <div class="ds-stage-pair">
        <?php
        $stage = $stageSamples['expired'] + ['panel' => true];
        require dirname(__DIR__) . '/partials/certificate-stage.php';
        $stage = $stageSamples['revoked'] + ['panel' => true];
        require dirname(__DIR__) . '/partials/certificate-stage.php';
        ?>
    </div>

    <?php
    $stage = [
        'reference' => 'POR-2026-SAMPLE',
        'issued' => $stageToday->format('Y-m-d'),
        'validUntil' => $stageToday->modify('+90 days')->format('Y-m-d'),
        'redacted' => true,
        'panel' => true,
    ];
    require dirname(__DIR__) . '/partials/certificate-stage.php';
    ?>
</div>
</section>
