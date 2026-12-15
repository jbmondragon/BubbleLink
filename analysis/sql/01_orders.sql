-- One row per order, with its service, its timings and the flags the other queries use.
-- Covers the 52 complete weeks before the export, so every weekday appears 52 times.
CREATE VIEW order_facts AS
WITH export AS (
    SELECT DATE(MAX(changed_at)) AS export_date
    FROM order_status_history
),
timings AS (
    SELECT
        order_id,
        MIN(CASE WHEN to_status = 'in_progress' THEN changed_at END) AS started_at,
        MAX(CASE WHEN to_status = 'completed' THEN changed_at END) AS completed_at
    FROM order_status_history
    GROUP BY order_id
)
SELECT
    o.id AS order_id,
    o.customer_id,
    o.shop_id,
    s.shop_name,
    sv.name AS service,
    o.created_at AS placed_at,
    DATE(o.created_at) AS placed_on,
    CAST(STRFTIME('%w', o.created_at) AS INTEGER) AS weekday_number, -- 0 is Sunday
    CASE STRFTIME('%w', o.created_at)
        WHEN '0' THEN 'Sunday' WHEN '1' THEN 'Monday' WHEN '2' THEN 'Tuesday' WHEN '3' THEN 'Wednesday'
        WHEN '4' THEN 'Thursday' WHEN '5' THEN 'Friday' ELSE 'Saturday'
    END AS weekday,
    o.service_mode,
    o.number_of_loads,
    o.unit_price,
    o.total_price,
    o.status,
    o.payment_status,
    o.payment_method,
    o.shop_rating,
    t.started_at,
    t.completed_at,
    ROUND((JULIANDAY(t.completed_at) - JULIANDAY(t.started_at)) * 24, 2) AS turnaround_hours,
    o.payment_status = 'paid' AND o.status <> 'rejected' AS is_revenue
FROM orders AS o
JOIN shops AS s ON s.id = o.shop_id
JOIN shop_services AS ss ON ss.id = o.shop_service_id
JOIN services AS sv ON sv.id = ss.service_id
LEFT JOIN timings AS t ON t.order_id = o.id
CROSS JOIN export AS e
WHERE DATE(o.created_at) >= DATE(e.export_date, '-364 days')
  AND DATE(o.created_at) < e.export_date;
