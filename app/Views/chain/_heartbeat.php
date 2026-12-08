<?php
/**
 * The integrity heartbeat (prompt "Integrity Heartbeat"; IntegrityHeartbeat::build()): a status calendar of the
 * daily integrity runs over the whole register, on /admin/chain and the admin dashboard. Colour is the run's STATE,
 * never a count (Chart::calendar status mode): clean green with a check, anchors pending gold with a dot, a mismatch
 * red with a cross, a run that could not read the chain grey with a dash; a day without a run is the grid tone.
 * The legend counts the days per state, the takeaway beside the grid names the last run, and the table lists every
 * week. Dates, statuses and counts only.
 *
 * @var array<string, mixed> $heartbeat IntegrityHeartbeat::build()
 * @var string $heartbeatId   the figure's id
 * @var string $heartbeatHeading   h2 or h3
 */

use App\Core\Chart;

$hb = $heartbeat;
$heartbeatHeading ??= 'h2';
$states = $hb['states'];
$latest = $hb['latest'];
$checked = (int) $hb['days_checked'];
$bad = (int) $hb['days_mismatch'];
$hbFrom = new DateTimeImmutable($hb['from']);
$hbTo = new DateTimeImmutable($hb['today']);
$hbTitle = match (true) {
    $checked === 0 => 'Integrity heartbeat',
    $bad === $checked => $checked === 1 ? 'The one day checked found a mismatch' : 'Every one of the ' . $checked . ' days checked found a mismatch',
    $bad > 0 => 'A mismatch was found on ' . $bad . ' of ' . $checked . ' days checked',
    (int) $hb['days_clean'] === $checked => $checked === 1 ? 'The register matched the chain on the one day checked'
        : 'The register matched the chain on all ' . $checked . ' days checked',
    default => 'Nothing was altered on any of the ' . $checked . ' days checked',
};
$lastText = $latest === null ? 'None yet' : (new DateTimeImmutable((string) $latest['run_at']))->format('D j M, H:i');
$leftOut = $hb['left_out'] ?? ['earlier_instance' => 0, 'rehearsal' => 0];
$leftOutParts = [];
if ((int) $leftOut['earlier_instance'] > 0) {
    $n = (int) $leftOut['earlier_instance'];
    $leftOutParts[] = $n . ($n === 1 ? ' run on an earlier chain instance' : ' runs on earlier chain instances');
}
if ((int) $leftOut['rehearsal'] > 0) {
    $n = (int) $leftOut['rehearsal'];
    $leftOutParts[] = $n . ($n === 1 ? ' run during a tamper rehearsal' : ' runs during tamper rehearsals');
}
$leftOutText = $leftOutParts === [] ? '' : ' Left out: ' . implode(' and ', $leftOutParts) . '; they say nothing about the register as it stands.';
$daysSub = 'of ' . Chart::number((int) $hb['days']) . (($hb['since'] ?? null) !== null
    ? ' since ' . (new DateTimeImmutable((string) $hb['since']))->format('j M') : '');
$lastSub = $latest === null ? 'the nightly job runs one' : ($states[$latest['status']]['label'] ?? ucfirst((string) $latest['status'])) . ', ' . $latest['trigger'];
?>
<?= Chart::calendar($hbTitle, $hb['daily'], [
    'states' => $states,
    'none' => 'No check',
    'weeks' => (int) $hb['weeks'],
    'today' => $hb['today'],
    'includeToday' => true,
    'subtitle' => 'Daily integrity runs over the whole register, nightly and manual, ' . $hbFrom->format('j M') . ' to '
        . $hbTo->format('j M Y') . '. A day shows the most serious thing a run found.' . $leftOutText,
    'summary' => ['value' => $checked, 'label' => $checked === 1 ? 'day checked' : 'days checked'],
    'facts' => [
        ['label' => 'Last run', 'value' => $lastText, 'sub' => $lastSub],
        ['label' => 'Days checked', 'value' => Chart::number($checked), 'sub' => $daysSub],
        ['label' => 'Days with a mismatch', 'value' => Chart::number($bad), 'sub' => Chart::number((int) $hb['days_clean']) . ' clean'],
    ],
    'xLabel' => 'Week',
    'panel' => true,
    'heading' => $heartbeatHeading,
    'id' => $heartbeatId ?? 'integrity-heartbeat',
    'class' => 'chain-heartbeat',
    'empty' => 'No integrity run has checked the whole register of this chain instance in the last ' . (int) $hb['weeks'] . ' weeks.'
        . $leftOutText . ' The nightly '
        . 'integrity-check job runs one a day while the chain layer is on; a manual run from the integrity page counts too. '
        . 'Days are never filled in after the fact.',
]) ?>
