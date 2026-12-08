<?php
/**
 * Landing band 04 "The result": the product moment, a full-bleed ink stage. The shared certificate
 * stage (partials/certificate-stage.php, redacted): an oversized sample certificate drawn like the
 * real PDF, the holder's name and address shown only as blank bars, and a phone that has just
 * scanned the QR code and answers "Valid" at display size. Below it: what a check can show, and
 * the inline check form.
 *
 * The scene is one role="img" with a full description, so assistive technology hears it once
 * instead of reading a sample document line by line. The reference is an obvious sample and the
 * dates are live: issued today, valid for the platform's certificate_validity_days. The 'landing'
 * layout keeps the band's own viewport breakpoints (public.css §6 and §9).
 *
 * @var string $sampleIssued   Y-m-d, today
 * @var string $sampleExpires  Y-m-d, today + certificate_validity_days
 * @var list<array{0: string, 1: string, 2: string}> $outcomes  [badge class, status, meaning]
 */
?>
<section class="section section-ink home-stage" aria-labelledby="home-result">
    <div class="container">
        <div class="home-stage-head">
            <p class="home-kicker"><span class="home-kicker-num">04</span>The result</p>
            <h2 class="home-h2" id="home-result">Checked in seconds. Nothing personal revealed.</h2>
            <p class="home-lead">The QR code opens the public check page. It answers one question, whether the certificate is genuine and in force, and shows nothing about the holder.</p>
        </div>

        <?php
        $stage = [
            'reference' => 'POR-2026-SAMPLE',
            'issued' => $sampleIssued,
            'validUntil' => $sampleExpires,
            'status' => 'valid',
            'redacted' => true,
            'layout' => 'landing',
        ];
        require __DIR__ . '/../partials/certificate-stage.php';
        ?>

        <div class="home-stage-foot">
            <dl class="home-outcomes" aria-label="What a check can show">
                <?php foreach ($outcomes as [$badge, $outcomeTitle, $outcomeText]): ?>
                    <div><dt><span class="badge <?= e($badge) ?>"><?= e($outcomeTitle) ?></span></dt><dd><?= e($outcomeText) ?></dd></div>
                <?php endforeach; ?>
            </dl>
            <form class="home-check" method="get" action="<?= e(url('/verify')) ?>" novalidate>
                <label for="home-code">Have a certificate in front of you?</label>
                <div class="home-check-row">
                    <input id="home-code" name="code" type="text" required maxlength="300" autocomplete="off" spellcheck="false"
                           placeholder="Verification link or code" aria-describedby="home-code-hint">
                    <button type="submit" class="btn btn-white">Check <?= icon('arrow-right') ?></button>
                </div>
                <p class="home-check-hint" id="home-code-hint"><?= icon('info', 'icon-sm') ?>Paste the link or code printed under the QR code. No account needed.</p>
            </form>
        </div>
    </div>
</section>
