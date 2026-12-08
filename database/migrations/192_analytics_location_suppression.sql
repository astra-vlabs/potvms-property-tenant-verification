-- Location analytics (new-upgrade/ANALYTICS-IMPLEMENTATION-NOTES.md §9; TC54–TC58).
--
-- The insight dashboards gained a location filter (province → district → city → ward or locality) and a
-- "By location" comparison on every role's page. Where a total and its parts are both published, a hidden
-- small cell could be worked out by subtraction (a city's total minus every other ward). The analytics-refresh
-- job now decides, for every cell of a snapshot, whether it may be shown, coordinated across the whole area
-- hierarchy and within each area's distributions (App\Services\Analytics\AreaSuppression), and stores that
-- decision with the cell, so the same cell reads the same on every page, for every role and in every export:
--   0 = shown, 1 = fewer than 5 behind it (primary), 2 = hidden to protect a smaller group (secondary).
-- The flag is about a figure, never about a person; the table still holds no person key of any kind.
--
-- parent_key now also links the hierarchy above the city: a district row's parent is its province and a city
-- row's parent is its district ('~unknown' for a city the area reference does not know), as well as the city of
-- a ward or locality row.
--
-- Compatible with MySQL 8.0 and MariaDB 10.4 (named CHECK, no JSON functions).

ALTER TABLE analytics_snapshots
    ADD COLUMN suppressed TINYINT UNSIGNED NOT NULL DEFAULT 0
        COMMENT '0 shown, 1 fewer than 5 (primary), 2 hidden to protect a smaller group (secondary)' AFTER n,
    ADD CONSTRAINT chk_analytics_snapshots_suppressed CHECK (suppressed IN (0, 1, 2));
