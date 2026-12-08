<?php
/**
 * How the figures on an insights page protect people (plan §2): aggregates only, small-cell suppression, the
 * audit entry, and when the snapshot was computed. Included, not rendered alone.
 *
 * @var int $suppressed  figures hidden on this page
 * @var int $k
 * @var array{date: string, computed_at: string}|null $snapshot
 * @var string $privacyClass  the .dash span
 * @var string|null $privacyScope  who the figures are about (default: areas)
 */

$privacyScope ??= null;
?>
<section class="card <?= e($privacyClass) ?> ws-an-privacy" aria-labelledby="an-privacy">
    <div class="section-head">
        <div>
            <h2 id="an-privacy">How these figures protect people</h2>
            <p class="muted">Verification, not surveillance.</p>
        </div>
    </div>
    <ul class="ws-an-facts">
        <li>
            <span class="ws-an-fact-icon"><?= icon('users') ?></span>
            <span><strong>Counts, never people.</strong> <?= e($privacyScope ?? 'Areas and groups only: no name, identity number, address or reference appears here or in the export.') ?></span>
        </li>
        <li>
            <span class="ws-an-fact-icon"><?= icon('eye-off') ?></span>
            <span><strong>Small groups are hidden.</strong> A figure about fewer than <?= e($k) ?> people or households reads "Fewer than <?= e($k) ?>".
                <?= $suppressed === 0 ? 'Nothing is hidden on this page.' : e($suppressed) . ' ' . ($suppressed === 1 ? 'figure is' : 'figures are') . ' hidden on this page.' ?></span>
        </li>
        <li>
            <span class="ws-an-fact-icon"><?= icon('shield-check') ?></span>
            <span><strong>Every view is recorded.</strong> Opening this page and exporting it are written to the audit log, without the figures.</span>
        </li>
        <li>
            <span class="ws-an-fact-icon"><?= icon('clock') ?></span>
            <span><strong><?= $snapshot !== null ? 'Computed nightly.' : 'Not computed yet.' ?></strong>
                <?= $snapshot !== null
                    ? 'Area figures are from ' . e(format_date($snapshot['date'])) . '; they refresh every night.'
                    : 'Area figures appear after the nightly analytics snapshot has run.' ?></span>
        </li>
    </ul>
</section>
