-- How much more each service costs per load than wash, dry, fold AT THE SAME SHOP.
-- Comparing within a shop matters: premium shops sell more dry cleaning and also charge more for everything.
WITH prices AS (
    SELECT ss.shop_id, sv.name AS service, ss.price
    FROM shop_services AS ss
    JOIN services AS sv ON sv.id = ss.service_id
),
compared AS (
    SELECT p.service, p.price, 1.0 * p.price / base.price AS ratio -- 1.0 avoids integer division
    FROM prices AS p
    JOIN prices AS base ON base.shop_id = p.shop_id AND base.service = 'wash, dry, fold'
)
SELECT
    service,
    COUNT(*) AS shops,
    ROUND(MIN(ratio), 2) AS lowest_ratio,
    ROUND(AVG(ratio), 2) AS average_ratio,
    ROUND(MAX(ratio), 2) AS highest_ratio
FROM compared
GROUP BY service
ORDER BY average_ratio DESC;
