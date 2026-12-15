-- Orders placed on every date, including dates with none, so averages are not inflated.
WITH RECURSIVE calendar(day) AS (
    SELECT DATE(MAX(changed_at), '-364 days') FROM order_status_history
    UNION ALL
    SELECT DATE(day, '+1 day')
    FROM calendar
    WHERE day < (SELECT DATE(MAX(changed_at), '-1 day') FROM order_status_history)
)
SELECT
    c.day,
    CAST(STRFTIME('%w', c.day) AS INTEGER) AS weekday_number,
    COUNT(f.order_id) AS orders,
    COALESCE(SUM(CASE WHEN f.is_revenue THEN f.total_price END), 0) AS revenue
FROM calendar AS c
LEFT JOIN order_facts AS f ON f.placed_on = c.day
GROUP BY c.day
ORDER BY c.day;
