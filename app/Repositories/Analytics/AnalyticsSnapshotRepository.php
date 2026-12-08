<?php

declare(strict_types=1);

namespace App\Repositories\Analytics;

use App\Core\Database;

/**
 * analytics_snapshots (migration 191): the nightly, already de-identified aggregates. Written only by
 * AnalyticsRefreshService (the analytics-refresh job), read by the insight dashboards. A row is a metric
 * for one area (and optionally one dimension: a band, a type or a month) with its value and n.
 */
final class AnalyticsSnapshotRepository
{
    /** The columns a snapshot row is written with, in order. */
    private const COLUMNS = ['id', 'snapshot_date', 'metric', 'area_level', 'area_key', 'area_label', 'parent_key', 'dimension',
        'value', 'n', 'suppressed', 'computed_at'];

    /** The format marker row (AnalyticsRefreshService::FORMAT_METRIC) and the format the pages read. */
    private const FORMAT_METRIC = '_format';

    private const FORMAT = 2;

    /** Rows per INSERT statement. */
    private const CHUNK = 200;

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * The most recent snapshot day written in the current format (with the location hierarchy and the stored
     * suppression decisions) and when it was computed, or null before the first such refresh. An older day is
     * never read: its cells carry no coordinated suppression.
     *
     * @return array{date: string, computed_at: string, rows: int}|null
     */
    public function latest(): ?array
    {
        $row = $this->db->fetchOne(
            'SELECT snapshot_date, MAX(computed_at) AS computed_at, COUNT(*) AS n FROM analytics_snapshots
              WHERE snapshot_date = (SELECT MAX(snapshot_date) FROM analytics_snapshots
                                      WHERE metric = ? AND area_level = \'platform\' AND value >= ?)
              GROUP BY snapshot_date',
            [self::FORMAT_METRIC, self::FORMAT],
        );

        return $row === null ? null : [
            'date' => (string) $row['snapshot_date'],
            'computed_at' => (string) $row['computed_at'],
            'rows' => (int) $row['n'],
        ];
    }

    /**
     * Whether $date already has a snapshot in the current format (an older-format day is recomputed).
     */
    public function existsFor(string $date): bool
    {
        return $this->db->fetchValue(
            'SELECT 1 FROM analytics_snapshots WHERE snapshot_date = ? AND metric = ? AND area_level = \'platform\' AND value >= ? LIMIT 1',
            [$date, self::FORMAT_METRIC, self::FORMAT],
        ) !== null;
    }

    /**
     * Replace one day's snapshot with $rows (the caller holds the transaction). Returns the rows written.
     *
     * @param list<array{id: string, snapshot_date: string, metric: string, area_level: string, area_key: string,
     *     area_label: string, parent_key: string, dimension: string, value: int|float, n: int, suppressed: int, computed_at: string}> $rows
     */
    public function replaceDay(string $date, array $rows): int
    {
        $this->db->run('DELETE FROM analytics_snapshots WHERE snapshot_date = ?', [$date]);
        $columns = '`' . implode('`, `', self::COLUMNS) . '`';
        $tuple = '(' . implode(', ', array_fill(0, count(self::COLUMNS), '?')) . ')';
        foreach (array_chunk($rows, self::CHUNK) as $chunk) {
            $placeholders = implode(', ', array_fill(0, count($chunk), $tuple));
            $params = [];
            foreach ($chunk as $row) {
                foreach (self::COLUMNS as $column) {
                    $value = $row[$column];
                    $params[] = is_float($value) ? number_format($value, 4, '.', '') : $value;
                }
            }
            $this->db->run('INSERT INTO analytics_snapshots (' . $columns . ') VALUES ' . $placeholders, $params);
        }

        return count($rows);
    }

    /**
     * Snapshots older than $before are removed (history is kept for a year; only the latest day is shown).
     */
    public function pruneBefore(string $before): int
    {
        return $this->db->run('DELETE FROM analytics_snapshots WHERE snapshot_date < ?', [$before])->rowCount();
    }

    /**
     * One day's cells, optionally for some area levels, some metrics and one city (its own row and the
     * locality and ward rows under it; never the province or district rows, whose keys can share a city's name).
     *
     * @param list<string> $levels
     * @param list<string> $metrics
     * @return list<array{metric: string, area_level: string, area_key: string, area_label: string, parent_key: string,
     *     dimension: string, value: float, n: int, suppressed: int}>
     */
    public function cells(string $date, array $levels = [], array $metrics = [], ?string $city = null): array
    {
        $where = ['snapshot_date = ?'];
        $params = [$date];
        if ($levels !== []) {
            $where[] = 'area_level IN (' . Database::placeholders($levels) . ')';
            $params = array_merge($params, $levels);
        }
        if ($metrics !== []) {
            $where[] = 'metric IN (' . Database::placeholders($metrics) . ')';
            $params = array_merge($params, $metrics);
        }
        if ($city !== null) {
            $where[] = '((area_level = \'city\' AND area_key = ?) OR (area_level IN (\'ward\', \'locality\') AND parent_key = ?))';
            $params[] = $city;
            $params[] = $city;
        }

        return array_map(static fn (array $r): array => [
            'metric' => (string) $r['metric'],
            'area_level' => (string) $r['area_level'],
            'area_key' => (string) $r['area_key'],
            'area_label' => (string) $r['area_label'],
            'parent_key' => (string) $r['parent_key'],
            'dimension' => (string) $r['dimension'],
            'value' => (float) $r['value'],
            'n' => (int) $r['n'],
            'suppressed' => (int) $r['suppressed'],
        ], $this->db->fetchAll(
            'SELECT metric, area_level, area_key, area_label, parent_key, dimension, value, n, suppressed FROM analytics_snapshots
              WHERE ' . implode(' AND ', $where) . ' ORDER BY area_level, area_label, metric, dimension',
            $params,
        ));
    }

    /**
     * The cities in a snapshot, largest (most properties) first.
     *
     * @return list<string>
     */
    public function cities(string $date): array
    {
        return array_map('strval', array_column($this->db->fetchAll(
            'SELECT area_key FROM analytics_snapshots
              WHERE snapshot_date = ? AND area_level = \'city\' AND metric = \'properties\' AND dimension = \'\'
              ORDER BY value DESC, area_key',
            [$date],
        ), 'area_key'));
    }
}
