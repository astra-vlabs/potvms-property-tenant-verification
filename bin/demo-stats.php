<?php

declare(strict_types=1);

/*
 * Development aid: print the aggregates the role dashboards chart, from whatever is in the
 * database (the demo history of database/seeds/80_history.php, plus anything done since), so
 * dashboard work can see what shape the data has. Read-only; refused in production.
 *
 *   php bin/demo-stats.php                     every section
 *   php bin/demo-stats.php --section=landlord  platform | landlord | institution | zrp | tenant | queues
 *
 * SQL lives here (a dev script, not application code) so the numbers can be checked against
 * the screens; the application reads the same data through its repositories.
 */

use App\Core\ArraySessionStore;
use App\Core\Bootstrap;
use App\Core\Config;
use App\Core\Database;

$basePath = dirname(__DIR__);
require $basePath . '/vendor/autoload.php';

$container = Bootstrap::createContainer($basePath, new ArraySessionStore());
if ($container->get(Config::class)->get('app.env') === 'production') {
    fwrite(STDERR, "Refusing to run demo statistics in production.\n");
    exit(1);
}
$db = $container->get(Database::class);
$options = getopt('', ['section:']);
$only = isset($options['section']) ? (string) $options['section'] : null;

$live = "CASE WHEN c.status = 'valid' AND c.expires_at <= NOW() THEN 'expired' ELSE c.status END";
$current = "t.status IN ('active', 'disputed') AND t.start_date <= CURDATE()";
$outcomes = ['verified_current', 'verified_historical', 'not_verified', 'no_match', 'certificate_expired', 'certificate_revoked'];

/**
 * @param list<string> $headers
 * @param list<list<scalar|null>> $rows
 */
$table = static function (string $title, array $headers, array $rows): void {
    echo "\n  " . $title . "\n";
    $widths = array_map('strlen', $headers);
    foreach ($rows as $row) {
        foreach (array_values($row) as $i => $cell) {
            $widths[$i] = max($widths[$i] ?? 0, strlen((string) $cell));
        }
    }
    $line = static function (array $cells) use ($widths): string {
        $out = [];
        foreach (array_values($cells) as $i => $cell) {
            $numeric = is_int($cell) || is_float($cell);
            $out[] = str_pad((string) $cell, $widths[$i], ' ', $numeric ? STR_PAD_LEFT : STR_PAD_RIGHT);
        }

        return '    ' . rtrim(implode('  ', $out)) . "\n";
    };
    echo $line($headers);
    echo '    ' . implode('  ', array_map(static fn (int $w): string => str_repeat('-', $w), $widths)) . "\n";
    foreach ($rows as $row) {
        echo $line($row);
    }
};
$bar = static fn (int $n, int $max, int $width = 40): string => $max <= 0 ? '' : str_repeat('#', (int) round($n / $max * $width));
/** "key n, key n" from a key => count map. */
$kv = static fn (array $counts): string => implode(', ', array_map(
    static fn (string $k, int $n): string => "{$k} {$n}",
    array_keys($counts),
    array_values($counts),
));
$pairs = static function (Database $db, string $sql, array $params = []): array {
    $out = [];
    foreach ($db->fetchAll($sql, $params) as $row) {
        $out[(string) $row['k']] = (int) $row['n'];
    }

    return $out;
};
/** @return list<string> the last $count days as Y-m-d, oldest first */
$lastDays = static function (int $count): array {
    $days = [];
    for ($i = $count - 1; $i >= 0; $i--) {
        $days[] = date('Y-m-d', (int) strtotime("-{$i} days"));
    }

    return $days;
};
/** @return list<string> Mondays of the last $count weeks, oldest first */
$lastWeeks = static function (int $count): array {
    $monday = (int) strtotime('monday this week');
    $weeks = [];
    for ($i = $count - 1; $i >= 0; $i--) {
        $weeks[] = date('Y-m-d', $monday - $i * 7 * 86400);
    }

    return $weeks;
};
/** @return list<string> the last $count months as Y-m, oldest first */
$lastMonths = static function (int $count): array {
    $months = [];
    for ($i = $count - 1; $i >= 0; $i--) {
        $months[] = date('Y-m', (int) strtotime(date('Y-m-01') . " -{$i} months"));
    }

    return $months;
};
$section = static fn (string $name): bool => $only === null || $only === $name;

echo 'POTVMS demo statistics — database ' . $db->fetchValue('SELECT DATABASE()') . ', ' . $db->now() . "\n";

// ------------------------------------------------------------------ platform (admin, auditor)
if ($section('platform')) {
    echo "\n== PLATFORM (platform admin dashboard, auditor aggregate reports) ==\n";
    $table('Accounts by role', ['role', 'active', 'other'], array_map(
        static fn (array $r): array => [(string) $r['k'], (int) $r['active'], (int) $r['other']],
        $db->fetchAll(
            "SELECT CONCAT(role, IF(institution_role IS NULL, '', CONCAT('.', institution_role))) AS k,
                    SUM(status = 'active') AS active, SUM(status <> 'active') AS other
               FROM users GROUP BY k ORDER BY k"
        ),
    ));
    $table('Institutions by type (access level, status)', ['type', 'level', 'active', 'suspended'], array_map(
        static fn (array $r): array => [(string) $r['type'], (string) $r['access_level'], (int) $r['active'], (int) $r['suspended']],
        $db->fetchAll(
            "SELECT type, access_level, SUM(status = 'active') AS active, SUM(status = 'suspended') AS suspended
               FROM institutions GROUP BY type, access_level ORDER BY type"
        ),
    ));
    $tenancies = $pairs($db, 'SELECT status AS k, COUNT(*) AS n FROM tenancies GROUP BY status ORDER BY n DESC');
    $table('Tenancies by status', ['status', 'count'], array_map(null, array_keys($tenancies), array_values($tenancies)));
    $certificates = $pairs($db, "SELECT {$live} AS k, COUNT(*) AS n FROM certificates c GROUP BY k");
    $table('Certificates by live status', ['status', 'count'], array_map(null, array_keys($certificates), array_values($certificates)));
    $endorsement = $pairs($db, 'SELECT endorsement_status AS k, COUNT(*) AS n FROM properties GROUP BY endorsement_status');
    $table('Properties by endorsement', ['status', 'count'], array_map(null, array_keys($endorsement), array_values($endorsement)));

    $daily = $pairs($db, 'SELECT DATE(created_at) AS k, COUNT(*) AS n FROM verification_records
        WHERE created_at >= CURDATE() - INTERVAL 29 DAY GROUP BY k');
    $max = max([1, ...array_values($daily)]);
    $table('Verifications per day, last 30 days (all institutions)', ['day', 'dow', 'count', ''], array_map(
        static fn (string $d): array => [$d, date('D', (int) strtotime($d)), $daily[$d] ?? 0, $bar($daily[$d] ?? 0, $max)],
        $lastDays(30),
    ));
    $windows = $db->fetchOne(
        'SELECT SUM(created_at >= CURDATE() - INTERVAL 29 DAY) AS last30,
                SUM(created_at >= CURDATE() - INTERVAL 59 DAY AND created_at < CURDATE() - INTERVAL 29 DAY) AS prev30,
                SUM(created_at >= CURDATE() - INTERVAL 179 DAY AND created_at < CURDATE() - INTERVAL 149 DAY) AS first30,
                SUM(created_at >= CURDATE() - INTERVAL 179 DAY) AS last180, COUNT(*) AS total,
                MIN(created_at) AS oldest, MAX(created_at) AS newest
           FROM verification_records',
    ) ?? [];
    printf(
        "\n  Verification volume: %d total (%s .. %s); last 180 days %d; last 30 days %d vs previous 30 days %d (%+.1f%%);"
        . " first 30 of the 180-day window %d (growth to last 30: %+.1f%%)\n",
        (int) $windows['total'],
        (string) $windows['oldest'],
        (string) $windows['newest'],
        (int) $windows['last180'],
        (int) $windows['last30'],
        (int) $windows['prev30'],
        (int) $windows['prev30'] > 0 ? ((int) $windows['last30'] / (int) $windows['prev30'] - 1) * 100 : 0,
        (int) $windows['first30'],
        (int) $windows['first30'] > 0 ? ((int) $windows['last30'] / (int) $windows['first30'] - 1) * 100 : 0,
    );
    $weekday = $pairs($db, 'SELECT DAYOFWEEK(created_at) AS k, COUNT(*) AS n FROM verification_records
        WHERE created_at >= CURDATE() - INTERVAL 179 DAY GROUP BY k');
    $names = [2 => 'Mon', 3 => 'Tue', 4 => 'Wed', 5 => 'Thu', 6 => 'Fri', 7 => 'Sat', 1 => 'Sun'];
    $max = max([1, ...array_values($weekday)]);
    $table('Verifications by weekday, last 180 days', ['day', 'count', ''], array_map(
        static fn (int $k): array => [$names[$k], $weekday[$k] ?? 0, $bar($weekday[$k] ?? 0, $max)],
        array_keys($names),
    ));

    $weekly = [];
    foreach (
        $db->fetchAll(
            'SELECT DATE(created_at - INTERVAL WEEKDAY(created_at) DAY) AS wk, outcome, COUNT(*) AS n FROM verification_records
              WHERE created_at >= CURDATE() - INTERVAL WEEKDAY(CURDATE()) DAY - INTERVAL 11 WEEK GROUP BY wk, outcome'
        ) as $r
    ) {
        $weekly[(string) $r['wk']][(string) $r['outcome']] = (int) $r['n'];
    }
    $table('Verification outcomes per week, last 12 weeks (week starting Monday)', ['week', 'total', ...$outcomes], array_map(
        static function (string $w) use ($weekly, $outcomes): array {
            $row = [$w, array_sum($weekly[$w] ?? [])];
            foreach ($outcomes as $o) {
                $row[] = $weekly[$w][$o] ?? 0;
            }

            return $row;
        },
        $lastWeeks(12),
    ));
    $shares = $pairs($db, 'SELECT outcome AS k, COUNT(*) AS n FROM verification_records GROUP BY outcome');
    $all = max(1, array_sum($shares));
    $table('Outcome share, all records', ['outcome', 'count', 'share'], array_map(
        static fn (string $o): array => [$o, $shares[$o] ?? 0, sprintf('%.1f%%', ($shares[$o] ?? 0) / $all * 100)],
        $outcomes,
    ));
    $lookups = $pairs($db, 'SELECT lookup_type AS k, COUNT(*) AS n FROM verification_records GROUP BY lookup_type');
    $table('Lookup types, all records', ['lookup', 'count'], array_map(null, array_keys($lookups), array_values($lookups)));
    $purposes = $pairs($db, 'SELECT purpose_code AS k, COUNT(*) AS n FROM verification_records GROUP BY purpose_code ORDER BY n DESC');
    $table('Purposes, all records', ['purpose', 'count'], array_map(null, array_keys($purposes), array_values($purposes)));

    $issued = $pairs($db, "SELECT DATE_FORMAT(issued_at, '%Y-%m') AS k, COUNT(*) AS n FROM certificates GROUP BY k");
    $expired = $pairs($db, "SELECT DATE_FORMAT(expires_at, '%Y-%m') AS k, COUNT(*) AS n FROM certificates c WHERE {$live} = 'expired' GROUP BY k");
    $revoked = $pairs($db, "SELECT DATE_FORMAT(revoked_at, '%Y-%m') AS k, COUNT(*) AS n FROM certificates WHERE status = 'revoked' GROUP BY k");
    $requested = $pairs($db, "SELECT DATE_FORMAT(created_at, '%Y-%m') AS k, COUNT(*) AS n FROM verification_requests GROUP BY k");
    $rejected = $pairs($db, "SELECT DATE_FORMAT(decided_at, '%Y-%m') AS k, COUNT(*) AS n FROM verification_requests
        WHERE status = 'rejected' GROUP BY k");
    $table('Certificates per month, last 12 months', ['month', 'requests', 'issued', 'rejected', 'expired', 'revoked'], array_map(
        static fn (string $m): array => [$m, $requested[$m] ?? 0, $issued[$m] ?? 0, $rejected[$m] ?? 0, $expired[$m] ?? 0, $revoked[$m] ?? 0],
        $lastMonths(12),
    ));
    $turnaround = array_map(
        static fn (array $r): int => (int) $r['s'],
        $db->fetchAll("SELECT TIMESTAMPDIFF(SECOND, created_at, decided_at) AS s FROM verification_requests
            WHERE status IN ('approved', 'rejected') AND decided_at >= NOW() - INTERVAL 12 MONTH ORDER BY s"),
    );
    if ($turnaround !== []) {
        printf(
            "\n  Certificate request turnaround (decided, 12 months): median %.1f h, 90th percentile %.1f h, n=%d\n",
            $turnaround[intdiv(count($turnaround), 2)] / 3600,
            $turnaround[(int) floor(count($turnaround) * 0.9)] / 3600,
            count($turnaround),
        );
    }
    $started = $pairs($db, "SELECT DATE_FORMAT(start_date, '%Y-%m') AS k, COUNT(*) AS n FROM tenancies WHERE confirmed_at IS NOT NULL GROUP BY k");
    $ended = $pairs($db, "SELECT DATE_FORMAT(ended_at, '%Y-%m') AS k, COUNT(*) AS n FROM tenancies
        WHERE status IN ('ended', 'terminated') GROUP BY k");
    $registered = $pairs($db, "SELECT DATE_FORMAT(created_at, '%Y-%m') AS k, COUNT(*) AS n FROM tenant_profiles GROUP BY k");
    $checked = $pairs($db, "SELECT DATE_FORMAT(identity_checked_at, '%Y-%m') AS k, COUNT(*) AS n FROM tenant_profiles
        WHERE identity_checked_at IS NOT NULL GROUP BY k");
    $headers = ['month', 'moved in', 'moved out', 'tenant registrations', 'identity checks'];
    $table('Tenancies and tenants per month, last 18 months', $headers, array_map(
        static fn (string $m): array => [$m, $started[$m] ?? 0, $ended[$m] ?? 0, $registered[$m] ?? 0, $checked[$m] ?? 0],
        $lastMonths(18),
    ));
}

// ------------------------------------------------------------------ queues (admin work lists)
if ($section('queues')) {
    echo "\n== QUEUES NOW (platform admin; what needs someone) ==\n";
    $queues = [
        ['Identity checks waiting (/admin/identity)', "SELECT COUNT(*) FROM tenant_profiles p JOIN users u ON u.id = p.user_id
            WHERE p.trust_tier = 'pending' AND NOT (u.status = 'pending' AND u.email_verified_at IS NULL)"],
        ['  of which reviewed once and sent back (note)', "SELECT COUNT(*) FROM tenant_profiles
            WHERE trust_tier = 'pending' AND identity_review_note IS NOT NULL"],
        ['Identity change requests waiting', "SELECT COUNT(*) FROM identity_change_requests WHERE status = 'pending'"],
        ['Certificate requests to decide (requested + under review)', "SELECT COUNT(*) FROM verification_requests
            WHERE status IN ('requested', 'under_review')"],
        ['Certificate requests waiting for the tenant (more info)', "SELECT COUNT(*) FROM verification_requests
            WHERE status = 'more_info_requested'"],
        ['Properties waiting for endorsement', "SELECT COUNT(*) FROM properties WHERE endorsement_status = 'pending'"],
        ['Rating comments waiting for moderation', "SELECT COUNT(*) FROM ratings WHERE comment_status = 'pending'"],
        ['Rating disputes open', "SELECT COUNT(*) FROM ratings WHERE dispute_status = 'disputed'"],
        ['Tenancies in dispute', "SELECT COUNT(*) FROM tenancies WHERE status = 'disputed'"],
        ['Accounts flagged for access review', "SELECT COUNT(*) FROM users WHERE status = 'active' AND review_flagged_at IS NOT NULL"],
        ['Certificates expiring within 14 days', "SELECT COUNT(*) FROM certificates
            WHERE status = 'valid' AND expires_at > NOW() AND expires_at <= NOW() + INTERVAL 14 DAY"],
    ];
    $table('Queue counts', ['queue', 'count'], array_map(static fn (array $q): array => [$q[0], (int) $db->fetchValue($q[1])], $queues));
}

// ------------------------------------------------------------------ landlords
if ($section('landlord')) {
    echo "\n== LANDLORDS (landlord dashboard, per managing institution) ==\n";
    $landlords = $db->fetchAll("SELECT id, code, name FROM institutions WHERE type IN ('managing_agency', 'individual_landlord') ORDER BY code");
    foreach ($landlords as $inst) {
        $id = (string) $inst['id'];
        $accounts = implode(', ', array_column($db->fetchAll(
            "SELECT identifier FROM users WHERE institution_id = ? AND role = 'landlord' AND status = 'active'",
            [$id],
        ), 'identifier'));
        echo "\n  " . $inst['name'] . ' (' . $inst['code'] . ') — ' . ($accounts === '' ? 'no active landlord account' : $accounts) . "\n";
        $spaces = (int) $db->fetchValue(
            "SELECT (SELECT COUNT(*) FROM units u JOIN properties p ON p.id = u.property_id
                      WHERE p.managed_by_institution_id = ? AND u.status = 'active')
                  + (SELECT COUNT(*) FROM properties WHERE managed_by_institution_id = ? AND occupancy_type = 'single')",
            [$id, $id],
        );
        $occupied = (int) $db->fetchValue(
            "SELECT COUNT(DISTINCT t.property_id, COALESCE(t.unit_id, '')) FROM tenancies t JOIN properties p ON p.id = t.property_id
              WHERE p.managed_by_institution_id = ? AND {$current}",
            [$id],
        );
        $endorsement = $pairs($db, 'SELECT endorsement_status AS k, COUNT(*) AS n FROM properties
            WHERE managed_by_institution_id = ? GROUP BY k', [$id]);
        $units = (int) $db->fetchValue('SELECT COUNT(*) FROM units u JOIN properties p ON p.id = u.property_id
            WHERE p.managed_by_institution_id = ?', [$id]);
        printf(
            "    properties %d (endorsed %d, pending %d, rejected %d); units %d; lettable spaces %d; occupied now %d; occupancy %.0f%%\n",
            array_sum($endorsement),
            $endorsement['endorsed'] ?? 0,
            $endorsement['pending'] ?? 0,
            $endorsement['rejected'] ?? 0,
            $units,
            $spaces,
            $occupied,
            $spaces > 0 ? $occupied / $spaces * 100 : 0,
        );
        $statuses = $pairs($db, 'SELECT status AS k, COUNT(*) AS n FROM tenancies
            WHERE landlord_institution_id = ? GROUP BY status ORDER BY n DESC', [$id]);
        $upcoming = (int) $db->fetchValue("SELECT COUNT(*) FROM tenancies
            WHERE landlord_institution_id = ? AND status = 'active' AND start_date > CURDATE()", [$id]);
        echo '    tenancies by status: ' . $kv($statuses) . "; confirmed but upcoming {$upcoming}\n";
        $perProperty = $db->fetchAll(
            "SELECT p.stand_number, p.city, p.endorsement_status, p.occupancy_type,
                    GREATEST(1, (SELECT COUNT(*) FROM units u WHERE u.property_id = p.id)) AS spaces,
                    (SELECT COUNT(DISTINCT COALESCE(t.unit_id, '')) FROM tenancies t WHERE t.property_id = p.id AND {$current}) AS occupied
               FROM properties p WHERE p.managed_by_institution_id = ? ORDER BY p.stand_number",
            [$id],
        );
        $table('Occupancy per property', ['stand', 'city', 'endorsement', 'spaces', 'occupied'], array_map(
            static fn (array $r): array => [
                (string) $r['stand_number'], (string) $r['city'], (string) $r['endorsement_status'], (int) $r['spaces'], (int) $r['occupied'],
            ],
            $perProperty,
        ));
        $in = $pairs($db, "SELECT DATE_FORMAT(start_date, '%Y-%m') AS k, COUNT(*) AS n FROM tenancies
            WHERE landlord_institution_id = ? AND confirmed_at IS NOT NULL GROUP BY k", [$id]);
        $out = $pairs($db, "SELECT DATE_FORMAT(ended_at, '%Y-%m') AS k, COUNT(*) AS n FROM tenancies
            WHERE landlord_institution_id = ? AND status IN ('ended', 'terminated') GROUP BY k", [$id]);
        $table('Move-ins and move-outs per month, last 12 months', ['month', 'moved in', 'moved out'], array_map(
            static fn (string $m): array => [$m, $in[$m] ?? 0, $out[$m] ?? 0],
            $lastMonths(12),
        ));
        $rating = $db->fetchOne(
            "SELECT COUNT(*) AS n, ROUND(AVG((rent_payment + property_care + lease_compliance) / 3), 2) AS avg_score
               FROM ratings WHERE landlord_institution_id = ? AND dispute_status <> 'removed'",
            [$id],
        ) ?? [];
        $certs = $pairs($db, "SELECT {$live} AS k, COUNT(*) AS n FROM certificates c JOIN tenancies t ON t.id = c.tenancy_id
            WHERE t.landlord_institution_id = ? GROUP BY k", [$id]);
        printf(
            "\n    ratings given %d (average score %s); certificates on its tenancies: valid %d, expired %d, revoked %d\n",
            (int) $rating['n'],
            (string) ($rating['avg_score'] ?? '-'),
            $certs['valid'] ?? 0,
            $certs['expired'] ?? 0,
            $certs['revoked'] ?? 0,
        );
    }
}

// ------------------------------------------------------------------ institutions (verifiers)
if ($section('institution')) {
    echo "\n== INSTITUTIONS (verifier dashboard, per institution; auditor per-institution report) ==\n";
    $institutions = $db->fetchAll(
        "SELECT i.id, i.code, i.name, i.access_level, i.status, COUNT(v.id) AS total,
                SUM(v.created_at >= CURDATE() - INTERVAL 29 DAY) AS last30, MIN(v.created_at) AS first_check,
                (SELECT GROUP_CONCAT(u.identifier) FROM users u
                  WHERE u.institution_id = i.id AND u.institution_role = 'verifier' AND u.status = 'active') AS verifiers
           FROM institutions i LEFT JOIN verification_records v ON v.institution_id = i.id
          WHERE i.access_level IN ('validity', 'confirmation') GROUP BY i.id ORDER BY total DESC, i.code"
    );
    $table('Checks per institution', ['code', 'level', 'status', 'total', 'last 30d', 'first check', 'verifier accounts'], array_map(
        static fn (array $r): array => [(string) $r['code'], (string) $r['access_level'], (string) $r['status'], (int) $r['total'],
            (int) $r['last30'], (string) ($r['first_check'] ?? '-'), (string) ($r['verifiers'] ?? '-')],
        $institutions,
    ));
    $days = $lastDays(30);
    $daily = [];
    foreach (
        $db->fetchAll('SELECT i.code, DATE(v.created_at) AS d, COUNT(*) AS n
            FROM verification_records v JOIN institutions i ON i.id = v.institution_id
            WHERE v.created_at >= CURDATE() - INTERVAL 29 DAY GROUP BY i.code, d') as $r
    ) {
        $daily[(string) $r['code']][(string) $r['d']] = (int) $r['n'];
    }
    $codes = array_keys($daily);
    sort($codes);
    $table('Checks per institution per day, last 30 days', ['day', ...$codes, 'all'], array_map(
        static function (string $d) use ($daily, $codes): array {
            $row = [substr($d, 5)];
            $sum = 0;
            foreach ($codes as $code) {
                $row[] = $daily[$code][$d] ?? 0;
                $sum += $daily[$code][$d] ?? 0;
            }
            $row[] = $sum;

            return $row;
        },
        $days,
    ));
    foreach ($institutions as $inst) {
        if ((int) $inst['total'] === 0) {
            continue;
        }
        $id = (string) $inst['id'];
        $byOutcome = $pairs($db, 'SELECT outcome AS k, COUNT(*) AS n FROM verification_records WHERE institution_id = ? GROUP BY outcome', [$id]);
        $byOutcome30 = $pairs($db, 'SELECT outcome AS k, COUNT(*) AS n FROM verification_records
            WHERE institution_id = ? AND created_at >= CURDATE() - INTERVAL 29 DAY GROUP BY outcome', [$id]);
        $byPurpose = $pairs($db, 'SELECT purpose_code AS k, COUNT(*) AS n FROM verification_records
            WHERE institution_id = ? GROUP BY purpose_code ORDER BY n DESC', [$id]);
        $byLookup = $pairs($db, 'SELECT lookup_type AS k, COUNT(*) AS n FROM verification_records
            WHERE institution_id = ? GROUP BY lookup_type ORDER BY n DESC', [$id]);
        echo "\n  " . $inst['name'] . ' (' . $inst['code'] . ', ' . $inst['access_level'] . ")\n";
        echo '    outcomes (all / last 30 days): ' . implode(', ', array_map(
            static fn (string $o): string => $o . ' ' . ($byOutcome[$o] ?? 0) . '/' . ($byOutcome30[$o] ?? 0),
            array_values(array_filter($outcomes, static fn (string $o): bool => isset($byOutcome[$o]))),
        )) . "\n";
        echo '    purposes: ' . $kv($byPurpose) . "\n";
        echo '    lookup types: ' . $kv($byLookup) . "\n";
    }
}

// ------------------------------------------------------------------ ZRP
if ($section('zrp')) {
    echo "\n== ZRP (officer and supervisor dashboards) ==\n";
    $display = "CASE WHEN r.status IN ('approved', 'expired') AND r.closed_at IS NOT NULL THEN 'closed'
        WHEN r.status = 'approved' AND r.expires_at <= NOW() THEN 'expired' ELSE r.status END";
    $byStatus = $pairs($db, "SELECT {$display} AS k, COUNT(*) AS n FROM investigative_access_requests r GROUP BY k ORDER BY n DESC");
    $table('Requests by status (as displayed)', ['status', 'count'], array_map(null, array_keys($byStatus), array_values($byStatus)));
    $table('Requests per officer', ['officer', 'total', 'pending', 'active', 'ended/closed', 'denied'], array_map(
        static fn (array $r): array => [
            (string) $r['identifier'], (int) $r['total'], (int) $r['pending'], (int) $r['active'], (int) $r['ended'], (int) $r['denied'],
        ],
        $db->fetchAll(
            "SELECT u.identifier, COUNT(*) AS total, SUM(r.status = 'pending') AS pending,
                    SUM(r.status = 'approved' AND r.closed_at IS NULL AND r.expires_at > NOW()) AS active,
                    SUM(r.status IN ('expired', 'revoked') OR r.closed_at IS NOT NULL) AS ended, SUM(r.status = 'denied') AS denied
               FROM investigative_access_requests r JOIN users u ON u.id = r.officer_user_id GROUP BY u.identifier ORDER BY u.identifier"
        ),
    ));
    $perMonth = $pairs($db, "SELECT DATE_FORMAT(created_at, '%Y-%m') AS k, COUNT(*) AS n FROM investigative_access_requests GROUP BY k");
    $table('Requests submitted per month, last 6 months', ['month', 'count'], array_map(
        static fn (string $m): array => [$m, $perMonth[$m] ?? 0],
        $lastMonths(6),
    ));
    $zrpQueues = [
        ['Awaiting supervisor decision', "SELECT COUNT(*) FROM investigative_access_requests WHERE status = 'pending'"],
        ['Active grants', "SELECT COUNT(*) FROM investigative_access_requests
            WHERE status = 'approved' AND closed_at IS NULL AND expires_at > NOW()"],
        ['  expiring within 72 hours', "SELECT COUNT(*) FROM investigative_access_requests WHERE status = 'approved' AND closed_at IS NULL
            AND expires_at > NOW() AND expires_at <= NOW() + INTERVAL 72 HOUR"],
        ['Subject additions awaiting supervisor', "SELECT COUNT(*) FROM investigative_access_subjects s
            JOIN investigative_access_requests r ON r.id = s.request_id
            WHERE s.status = 'pending' AND r.status = 'approved' AND r.closed_at IS NULL AND r.expires_at > NOW()"],
        ['Extension requests awaiting supervisor', "SELECT COUNT(*) FROM investigative_extensions e
            JOIN investigative_access_requests r ON r.id = e.request_id
            WHERE e.status = 'pending' AND r.status = 'approved' AND r.closed_at IS NULL AND r.expires_at > NOW()"],
        ['Open flags (urgent)', "SELECT COUNT(*) FROM investigative_flags WHERE status = 'open' AND flag_type = 'urgent'"],
        ['Tenant notices scheduled', "SELECT COUNT(*) FROM investigative_access_notices WHERE status = 'scheduled'"],
        ['Tenant notices deferred', "SELECT COUNT(*) FROM investigative_access_notices WHERE status = 'deferred'"],
        ['Tenant notices sent', "SELECT COUNT(*) FROM investigative_access_notices WHERE status = 'sent'"],
        ['Case notes', 'SELECT COUNT(*) FROM investigative_case_notes'],
    ];
    $table('ZRP work lists', ['list', 'count'], array_map(static fn (array $q): array => [$q[0], (int) $db->fetchValue($q[1])], $zrpQueues));
}

// ------------------------------------------------------------------ tenant (Tendai, the demo tenant)
if ($section('tenant')) {
    echo "\n== TENANT (tenant dashboard; tendai@potvms.test) ==\n";
    $profile = $db->fetchOne(
        "SELECT p.id, p.tvms_reference, p.trust_tier FROM tenant_profiles p JOIN users u ON u.id = p.user_id
          WHERE u.identifier = 'tendai@potvms.test'"
    );
    if ($profile !== null) {
        $pid = (string) $profile['id'];
        echo '    ' . $profile['tvms_reference'] . ', trust tier ' . $profile['trust_tier'] . "\n";
        $table('Tenancy timeline', ['reference', 'stand', 'unit', 'from', 'to / moved out', 'status'], array_map(
            static fn (array $r): array => [
                (string) $r['reference'], (string) $r['stand_number'], (string) ($r['label'] ?? ''), (string) $r['start_date'],
                (string) ($r['moved_out_on'] ?? $r['end_date'] ?? 'open-ended'), (string) $r['status'],
            ],
            $db->fetchAll(
                'SELECT t.reference, p.stand_number, u.label, t.start_date, t.end_date, t.moved_out_on, t.status
                   FROM tenancies t JOIN properties p ON p.id = t.property_id LEFT JOIN units u ON u.id = t.unit_id
                  WHERE t.tenant_profile_id = ? ORDER BY t.start_date',
                [$pid],
            ),
        ));
        $table('Certificates', ['reference', 'issued', 'expires', 'status', 'checks by institutions'], array_map(
            static fn (array $r): array => [
                (string) $r['reference'], substr((string) $r['issued_at'], 0, 10), substr((string) $r['expires_at'], 0, 10),
                (string) $r['live'], (int) $r['checks'],
            ],
            $db->fetchAll(
                "SELECT c.reference, c.issued_at, c.expires_at, {$live} AS live,
                        (SELECT COUNT(*) FROM verification_records v WHERE v.certificate_id = c.id) AS checks
                   FROM certificates c WHERE c.tenant_profile_id = ? ORDER BY c.issued_at",
                [$pid],
            ),
        ));
    }
    $table('Tenants by trust tier', ['tier', 'count'], array_map(
        static fn (array $r): array => [(string) $r['k'], (int) $r['n']],
        $db->fetchAll('SELECT trust_tier AS k, COUNT(*) AS n FROM tenant_profiles GROUP BY trust_tier ORDER BY n DESC'),
    ));
    $table('Other tenants with rich data (most certificate checks)', ['tenant account', 'tenancies', 'certificates', 'checks', 'notices'], array_map(
        static fn (array $r): array => [
            (string) $r['identifier'], (int) $r['tenancies'], (int) $r['certificates'], (int) $r['checks'], (int) $r['notices'],
        ],
        $db->fetchAll(
            "SELECT u.identifier,
                    (SELECT COUNT(*) FROM tenancies t WHERE t.tenant_profile_id = p.id) AS tenancies,
                    (SELECT COUNT(*) FROM certificates c WHERE c.tenant_profile_id = p.id) AS certificates,
                    (SELECT COUNT(*) FROM verification_records v WHERE v.tenant_profile_id = p.id) AS checks,
                    (SELECT COUNT(*) FROM investigative_access_notices n WHERE n.tenant_profile_id = p.id AND n.status = 'sent') AS notices
               FROM tenant_profiles p JOIN users u ON u.id = p.user_id
              ORDER BY checks DESC, certificates DESC LIMIT 8"
        ),
    ));
}
echo "\n";
