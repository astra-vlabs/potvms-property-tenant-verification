-- Tenancies module (§5.5, docs/architecture-and-domain-rules.md "Domain rules"): "current" residence is always
-- status IN ('active', 'disputed') AND start_date <= CURDATE(). Dashboards, reports, the
-- administrator's KPIs and Level 2 checks count or list current tenancies platform-wide with
-- exactly that predicate; without this index each of them scans the whole table, because every
-- existing tenancies index leads with a property, unit, tenant, invitation or landlord column.
-- (status, start_date) turns the predicate into one index range per status, and it covers a
-- COUNT(*) of current tenancies on its own.
-- Additive index only: compatible with MySQL 8.0 and MariaDB 10.4.

ALTER TABLE tenancies
    ADD INDEX idx_tenancies_status_start (status, start_date);
