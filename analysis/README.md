# Which services should a laundry shop promote on slow days?

**Promote express wash on Tuesdays and Wednesdays, at full price, and use it to bring in extra orders.** Shops without express wash can promote delicate care on Tuesdays only.

> **The data is synthetic.** It comes from BubbleLink's [sample data generator](../documentation/DEMO_DATA.md). The results show the method and are not evidence about real laundry shops.

**[Read the full analysis →](slow_day_promotions.ipynb)**

## What the data shows

Based on 5,070 orders from 10 shops over 52 weeks:

- **Tuesday and Wednesday are slow.** They average 9.5 orders a day, against 15.7 on other days.
- **Customers want the same services on slow days.** There is no detectable difference in service mix (chi-square, p = 0.96), so popularity cannot decide what to promote.
- **Express wash is worth more and still finishes in time.** It costs 1.5 to 2.1 times as much as a basic wash at the same shop, and all 93 completed slow-day orders were done before Saturday, the busiest day.
- **Dry cleaning is a poor choice for Wednesday.** It has the highest price, but only about 25% was finished before Saturday.
- **Discounts are hard to earn back.** At 15% off, about 22% of basic-wash spending would have to move to express just to break even.

The data has no costs, staffing figures or past promotions. It can compare order value, but not profit or how customers would respond. The notebook ends with a way to test the recommendation.

## Files

| Path | Contents |
| --- | --- |
| [`slow_day_promotions.ipynb`](slow_day_promotions.ipynb) | The analysis, with charts, statistical tests and limits |
| [`sql/`](sql) | Six SQLite queries. `01_orders.sql` creates the view that the others use |
| [`data/`](data) | Five tables exported from the app, plus `order_facts.csv`, a flat file for dashboards |

The export leaves out names, emails, phone numbers and addresses.

## Run it

With Python 3.12 or newer, install the packages from this folder:

```bash
python -m pip install -r requirements.txt
```

Then open the notebook in VS Code and choose **Run All**, or run it from the command line:

```bash
jupyter execute --inplace slow_day_promotions.ipynb
```

If Windows blocks `jupyter`, this does the same thing:

```bash
python -c "from nbclient.cli import main; main()" --inplace slow_day_promotions.ipynb
```

To export new data from a seeded app, run `php artisan analysis:export` from the project root. The sample data ends on the day it is generated, so new figures will differ slightly from the ones written here.

## Dashboard guide

`data/order_facts.csv` has one row per order and works in Power BI or Tableau without any joins.

**Set up the data**

1. Import the file. Set `placed_on` to a date, and `placed_at`, `started_at` and `completed_at` to date and time.
2. Sort `weekday` by `weekday_number`, where 0 is Sunday.
3. Add the measures below. They are written in DAX for Power BI.

```dax
Orders = COUNTROWS(order_facts)

Revenue = CALCULATE(SUM(order_facts[total_price]), order_facts[is_revenue] = 1)

Orders per Day = DIVIDE([Orders], DISTINCTCOUNT(order_facts[placed_on]))

Median Turnaround Hours = MEDIAN(order_facts[turnaround_hours])
```

Use `Orders per Day` for all shops together. For a single shop it skips days with no orders, so the average would be too high.

**Suggested one-page layout**

| Position | Visual | Question it answers |
| --- | --- | --- |
| Top row | Cards: Orders, Revenue, Median Turnaround Hours | How is the business doing? |
| Middle left | Columns: Orders per Day by `weekday`, with Tuesday and Wednesday highlighted | Which days are slow? |
| Middle right | Bars: Revenue by `service` | What brings in the money? |
| Bottom | Bars: Median Turnaround Hours by `service` | What can be finished quickly? |
| Filters | `shop_name`, `service`, `placed_on` | Does this hold for one shop? |

To check the setup with no filters applied, `Orders` should show 5,070 and Tuesday should average 9.2 orders a day. Include the words "synthetic data" on the dashboard itself, so a screenshot cannot be mistaken for real results.
