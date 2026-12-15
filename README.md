# BubbleLink

[![Tests](https://github.com/jbmondragon/BubbleLink/actions/workflows/tests.yml/badge.svg)](https://github.com/jbmondragon/BubbleLink/actions/workflows/tests.yml)

**An online marketplace that connects customers in Tacloban City with laundry shops that pick up and deliver.**

Customers compare shops and book online. Shop owners set prices and manage orders. A platform admin approves each new shop owner.

**Built with:** Laravel 12, PHP, MySQL, Blade, Tailwind CSS, Alpine.js and Pest

![Shop listing page with search, services and starting prices](documentation/screenshots/shops.png)

![Owner analytics page with revenue trend, busiest days, top services and turnaround time](documentation/screenshots/analytics.png)

| Shop owner: order management | Platform admin: owner approvals |
| --- | --- |
| ![Order management page](documentation/screenshots/orders.png) | ![Owner approval queue](documentation/screenshots/admin.png) |

_Screenshots use sample data._

## Features

| Customer | Shop owner | Platform admin |
| --- | --- | --- |
| Search shops by name, address or service | See revenue, busiest days, top services and turnaround time | Approve or reject new shop owners |
| Book walk-in, pickup, delivery or both | Offer services with prices and load limits | Remove an owner and their shop |
| Track orders and view order history | Update order status, loads and payment | Review a log of every decision |
| | Filter orders and see paid and unpaid totals | |

## Try it

### With Docker

No PHP or MySQL needed. The demo creates its own database with a year of sample data.

```bash
docker build -t bubblelink .
docker run --rm -p 8080:8080 bubblelink
```

Wait about 15 seconds, then open <http://localhost:8080>. The data resets each time the demo starts.

### Demo accounts

Each role has its own login page. The password for every account is `password`.

| Role | Login page | Email |
| --- | --- | --- |
| Customer | `/login` | `bob@example.com` |
| Shop owner | `/shop-owner/login` | `sofia@bubblelink.test` |
| Platform admin | `/platform-admin/login` | `admin@bubblelink.test` |

### Local development

You need PHP 8.2+, Composer, Node.js 20.19+ or 22.12+, and MySQL or MariaDB. Create an empty database named `bubblelink`, then run:

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm install
npm run build
php artisan serve
```

If your MySQL login is not `root` with no password, change the `DB_*` values in `.env` before migrating.

## How it works

```mermaid
erDiagram
    users ||--o{ shops : owns
    users ||--o{ orders : places
    users |o--o{ owner_registration_reviews : "is reviewed in"
    shops ||--o{ shop_services : offers
    services ||--o{ shop_services : "is priced as"
    shops ||--o{ orders : receives
    shop_services ||--o{ orders : "is booked in"
    orders ||--o{ order_status_history : "moves through"

    users {
        int id PK
        string email
        boolean is_platform_admin
        string owner_registration_status
    }
    shops {
        int id PK
        int owner_user_id FK
        string shop_name
    }
    services {
        int id PK
        string name
    }
    shop_services {
        int id PK
        int shop_id FK
        int service_id FK
        decimal price
        decimal max_weight_kg
        timestamp deleted_at
    }
    orders {
        int id PK
        int customer_id FK
        int shop_id FK
        int shop_service_id FK
        string service_mode
        int number_of_loads
        decimal unit_price
        decimal total_price
        string status
        string payment_status
    }
    order_status_history {
        int id PK
        int order_id FK
        string from_status
        string to_status
        datetime changed_at
    }
    owner_registration_reviews {
        int id PK
        int shop_owner_user_id FK
        string shop_owner_name
        string action
    }
```

### Design decisions

- **Removing a service keeps its order history.** Services are hidden instead of deleted. Adding one back creates a new record, so old orders keep their original price.
- **Deleting an account keeps its orders.** Customer orders become anonymous, and an owner's shop is hidden. Revenue and customers' order history stay correct.
- **Every status change is timed.** This makes it possible to measure how long shops take to accept and finish orders.
- **Analytics compare like with like.** Reports use complete days and whole weeks, and only show a change when there is a full earlier period to compare with. Turnaround uses the median, so one slow order does not distort it.
- **Charts need no library.** They are HTML and SVG drawn on the server, work with a keyboard, and have labels or a table with the same numbers.
- **Revenue means money received.** Only paid orders that were not rejected count. Unpaid orders are shown separately.
- **The admin log outlives the accounts in it.** Each entry stores the names of the people involved, so it stays readable after an account is deleted.
- **Access is checked twice.** Middleware limits each area by role, and policies check that a user owns the shop or order they are opening.

More detail: [back end](documentation/BACKEND.md) · [front end](documentation/FRONTEND.md)

## Sample data

Seeding the database creates about 5,000 **synthetic** orders covering the past year, for demos and analysis. They do not describe real shops or customers. The patterns built into them are listed in [the sample data guide](documentation/DEMO_DATA.md).

## Data analysis

[**Which services should a shop promote on slow days?**](analysis/README.md) answers a business question with SQL and Python, using the sample data. It covers the slowest days, service mix, prices, turnaround time and whether a discount would pay for itself.

## Tests

```bash
php artisan test
```

Tests cover sign-in, role permissions, ordering, owner approval, revenue and analytics. GitHub Actions runs them on SQLite and MySQL for every pull request and every push to `main`.

## Deployment

[`render.yaml`](render.yaml) sets up the Docker demo on [Render](https://render.com). Create a Blueprint from this repository and enter an `APP_KEY` when asked. Demo data resets whenever the service restarts.

To keep data permanently, set `DB_CONNECTION=mysql` and the other `DB_*` values for a hosted MySQL database. This starts empty, without the demo accounts.

## Why we built it

Many laundry shops in Tacloban take orders through walk-ins, calls and messages, which makes them hard to track. Customers also have no easy way to compare prices or find shops that pick up. BubbleLink puts both in one place. It supports UN Sustainable Development Goals 8, 9 and 11 by helping small local businesses go digital.

## Team

| Member | Main contributions |
| --- | --- |
| **Jake B. Mondragon** | Project setup, database design, back end, main interface, role-based access, owner approval and tests |
| **Louis Kent S. Dela Cruz** | Unified login, live shop search, owner removal and demo shop data |
| **Harry Gomez** | Pricing by number of loads |
