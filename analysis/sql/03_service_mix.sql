-- Each service's share of orders on slow days (Tuesday and Wednesday) and on all other days.
WITH counts AS (
    SELECT
        service,
        CASE WHEN weekday IN ('Tuesday', 'Wednesday') THEN 'slow' ELSE 'other' END AS day_type,
        COUNT(*) AS orders
    FROM order_facts
    GROUP BY service, day_type
)
SELECT
    service,
    day_type,
    orders,
    ROUND(100.0 * orders / SUM(orders) OVER (PARTITION BY day_type), 1) AS share_percent
FROM counts
ORDER BY service, day_type;
