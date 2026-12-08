<?php
/**
 * Status badge for an investigative access request, in the words the request lists use
 * (ZrpDashboardService::STATUS_LABELS, the one list of them).
 *
 * @var string $badgeStatus pending|approved|denied|revoked|expired|closed
 */

use App\Services\Dashboards\ZrpDashboardService;

?><?= status_badge('zrp', $badgeStatus, ZrpDashboardService::STATUS_LABELS[$badgeStatus] ?? null) ?>
