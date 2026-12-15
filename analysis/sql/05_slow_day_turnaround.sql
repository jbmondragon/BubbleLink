-- For completed orders placed on Tuesday or Wednesday: how many were finished before Saturday, the busiest day?
WITH slow_day_orders AS (
    SELECT
        service,
        weekday,
        turnaround_hours,
        -- 'weekday 6' moves a date forward to the next Saturday.
        completed_at < DATE(placed_on, 'weekday 6') AS done_before_saturday
    FROM order_facts
    WHERE weekday IN ('Tuesday', 'Wednesday')
      AND status = 'completed'
),
ranked AS (
    SELECT
        *,
        ROW_NUMBER() OVER (PARTITION BY service, weekday ORDER BY turnaround_hours) AS position,
        COUNT(*) OVER (PARTITION BY service, weekday) AS orders
    FROM slow_day_orders
)
SELECT
    service,
    weekday,
    MAX(orders) AS orders,
    -- SQLite has no MEDIAN function, so average the middle one or two rows.
    ROUND(AVG(CASE WHEN position IN ((orders + 1) / 2, (orders + 2) / 2) THEN turnaround_hours END), 1) AS median_hours,
    SUM(done_before_saturday) AS finished_before_saturday,
    ROUND(100.0 * AVG(done_before_saturday), 1) AS finished_percent
FROM ranked
GROUP BY service, weekday
ORDER BY service, weekday;
