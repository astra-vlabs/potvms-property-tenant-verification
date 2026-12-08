<?php
/**
 * Landlord reports hub (§5.12): the reports a landlord can open, one whole-row link each. No data
 * is read here (so nothing is audited); each report is audited when it is opened.
 */
?>
<div class="page-header">
    <div>
        <h1>Reports</h1>
        <p class="muted">Reports cover only the properties and tenancies of your own institution. Each report you open is recorded in the audit log.</p>
    </div>
</div>

<div class="section-head">
    <div>
        <h2 id="rpt-hub">Choose a report</h2>
        <p class="muted">Every report prints cleanly: menus are left out of the printout.</p>
    </div>
</div>

<div class="dash ws-rpt">
    <section class="span-8 ws-rpt-hub-cell" aria-labelledby="rpt-hub">
        <ul class="queue-list ws-rpt-hub">
            <li><a href="<?= e(url('/landlord/reports/occupancy')) ?>">
                <span class="queue-icon"><?= icon('chart-bar') ?></span>
                <span class="queue-text"><strong>Property occupancy</strong>
                    <span class="queue-hint">Every property and unit you manage: occupied or vacant, the current tenancy reference and since when.</span></span>
            </a></li>
            <li><a href="<?= e(url('/landlord/reports/tenancy-history')) ?>">
                <span class="queue-icon"><?= icon('layers') ?></span>
                <span class="queue-text"><strong>Tenancy history</strong>
                    <span class="queue-hint">The full history of one tenancy by its reference, or every tenancy on one of your properties.</span></span>
            </a></li>
            <li><a href="<?= e(url('/landlord/activity')) ?>">
                <span class="queue-icon"><?= icon('activity') ?></span>
                <span class="queue-text"><strong>Activity</strong>
                    <span class="queue-hint">Actions recorded for your institution's staff in the audit trail.</span></span>
            </a></li>
        </ul>
    </section>
    <aside class="card card-canvas span-4 ws-rpt-hub-note" aria-label="About reports">
        <div class="ws-rpt-hub-art"><?= illustration('feature-audit') ?></div>
        <h2>Counts you can stand behind</h2>
        <p class="muted mb-0">Each report carries a reference and the time it was generated, so a printed copy can be traced back to the audit entry that produced it.</p>
    </aside>
</div>
