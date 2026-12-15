-- A year of slow-day orders at the shops that offer both services:
-- what wash, dry, fold and express wash brought in, and how their prices compare.
WITH prices AS (
    SELECT
        ss.shop_id,
        MAX(CASE WHEN sv.name = 'wash, dry, fold' THEN ss.price END) AS basic_price,
        MAX(CASE WHEN sv.name = 'express wash' THEN ss.price END) AS express_price
    FROM shop_services AS ss
    JOIN services AS sv ON sv.id = ss.service_id
    GROUP BY ss.shop_id
)
SELECT
    f.shop_name,
    ROUND(1.0 * p.express_price / p.basic_price, 2) AS price_ratio,
    SUM(f.service = 'wash, dry, fold') AS basic_orders,
    SUM(CASE WHEN f.service = 'wash, dry, fold' THEN f.total_price ELSE 0 END) AS basic_value,
    SUM(f.service = 'express wash') AS express_orders,
    SUM(CASE WHEN f.service = 'express wash' THEN f.total_price ELSE 0 END) AS express_value,
    COUNT(*) AS all_orders,
    SUM(f.total_price) AS all_value
FROM order_facts AS f
JOIN prices AS p ON p.shop_id = f.shop_id
WHERE f.weekday IN ('Tuesday', 'Wednesday')
  AND f.status <> 'rejected'
  AND p.basic_price IS NOT NULL
  AND p.express_price IS NOT NULL
GROUP BY f.shop_id
ORDER BY f.shop_name;
