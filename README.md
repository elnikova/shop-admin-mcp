# Shop Admin MCP

A Laravel MCP server that lets a shop administrator ask an AI client (Claude Code, Claude Desktop, MCP Inspector) about shop data in plain language: orders by status, paid orders that have not shipped, products without a photo. It is built on [`laravel/mcp`](https://github.com/laravel/mcp), runs on fake demo data, is read-only, and never returns customer personal data.

## What it does

| Name | Kind | Answers | Example question |
|---|---|---|---|
| `count-orders-by-status` | tool | How many orders are in each status, plus the total | "How many orders did we get last week, by status?" |
| `list-orders` | tool | Orders filtered by status and date, newest or oldest first, with "Showing N of M" | "Show paid orders from last week that are not shipped yet." |
| `list-products-without-images` | tool | Products with no image, by SKU, with "Showing N of M" | "Which products have no photo?" |
| `daily-shop-report` | prompt | Tells the client to call all three tools for one day and write a short report | `/mcp__shop__daily-shop-report 2026-12-10` |

## Quick start

Requires PHP 8.3+ with `pdo_sqlite`, and Composer.

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

The database is SQLite (`database/database.sqlite`). If `migrate` asks whether to create it, answer yes.

## Connect a client

### Claude Code (stdio, no token)

The simplest way. Run this in the project folder:

```bash
claude mcp add shop -- php artisan mcp:start shop
```

Then ask a question, or run the prompt for one day:

```text
/mcp__shop__daily-shop-report 2026-12-10
```

### Claude Desktop (stdio, no token)

Add the server to `claude_desktop_config.json`. Replace `<ABSOLUTE_PATH_TO_PROJECT>` with the full path to this folder; Claude Desktop does not start in the project folder, so a relative path does not work.

```json
{
  "mcpServers": {
    "shop": {
      "command": "php",
      "args": ["<ABSOLUTE_PATH_TO_PROJECT>/artisan", "mcp:start", "shop"]
    }
  }
}
```

On Windows, escape every backslash in the path:

```json
{
  "mcpServers": {
    "shop": {
      "command": "php",
      "args": ["C:\\Users\\<YOU>\\projects\\shop-admin-mcp\\artisan", "mcp:start", "shop"]
    }
  }
}
```

If `php` is not on the `PATH` that Claude Desktop sees, put the absolute path to the PHP executable in `command`.

### Claude Code over HTTP (bearer token)

Start the app in one terminal:

```bash
php artisan serve
```

In a second terminal, issue a token:

```bash
php artisan shop:token
```

`shop:token` creates the admin user `admin@shop.test` if it is missing and prints a new token once. Copy it now: only its hash is stored. The token does not expire; running `shop:token` again revokes it and issues a new one.

Then connect:

```bash
claude mcp add --transport http shop-http http://127.0.0.1:8000/mcp/shop --header "Authorization: Bearer <token>"
```

The name `shop-http` keeps it apart from the stdio server `shop` added above.

### MCP Inspector (HTTP)

`mcp:inspector` builds the server URL from `APP_URL`, so first set it in `.env` to the address of `php artisan serve`:

```dotenv
APP_URL=http://127.0.0.1:8000
```

Then, with `php artisan serve` running:

```bash
php artisan mcp:inspector mcp/shop
```

In the Inspector UI, add the header `Authorization: Bearer <token>` with a token from `php artisan shop:token`.

## Tools reference

All tools are read-only. Dates are `Y-m-d` and in UTC; date ranges are inclusive. An optional argument sent as `null`, `""` or only spaces counts as omitted. Wrong input returns a validation message, never a server error.

Order statuses: `pending`, `paid`, `processing`, `shipped`, `delivered`, `cancelled`, `refunded`.

### `count-orders-by-status`

| Argument | Type | Default | Notes |
|---|---|---|---|
| `date_from` | string | none | First creation day to count, `Y-m-d` |
| `date_to` | string | none | Last creation day to count, `Y-m-d`; not before `date_from` |

Returns every status, including those with 0, and the total.

### `list-orders`

| Argument | Type | Default | Notes |
|---|---|---|---|
| `status` | array of strings | all statuses | One or more order statuses |
| `date_from` | string | none | First creation day, `Y-m-d` |
| `date_to` | string | none | Last creation day, `Y-m-d`; not before `date_from` |
| `limit` | integer | 20 | 1 to 100 |
| `sort` | string | newest | `newest` or `oldest`, by creation time; orders created in the same second keep a stable order |

Each row has `number`, `status`, `created_at` (ISO 8601, UTC), `total_cents` (integer, minor units) and `currency`. `created_at` is when the order was created, not when it was paid or changed status. The structured content also has `filters` (including the applied `sort`), `returned` and `total_matching`. The text starts with the applied sort, for example "Showing 10 of 77 orders, oldest first"; the orders table shows the same line.

### `list-products-without-images`

| Argument | Type | Default | Notes |
|---|---|---|---|
| `active_only` | boolean | true | `false` also lists inactive products |
| `limit` | integer | 20 | 1 to 100 |

Each row has `sku` and `name`, sorted by SKU. The structured content also has `filters`, `returned` and `total_matching`.

## Prompt `daily-shop-report`

| Argument | Required | Default | Notes |
|---|---|---|---|
| `date` | no | yesterday (UTC) | Day of the report, `Y-m-d`; not later than today |

The prompt reads no data itself. It tells the client to call `count-orders-by-status` for that day, `list-orders` for paid and processing orders (not shipped yet, from any date) with `sort=oldest` and `limit=10`, and `list-products-without-images`, then to write a short report from the numbers the tools return. The report gives the number of orders waiting for shipment and the oldest of them by creation date (the data has no payment date). It lists up to 10 of them, oldest first, unless the client has certainly shown the orders table for that call already; then it does not repeat the rows. If no orders are waiting, the report says so, names no oldest order and does not suggest checking shipments. It forbids estimating revenue. When `date` is today, the report starts with a note that the day is not over yet.

Sample output, written by the client from the tool results on demo data seeded on 2026-12-16. Order dates depend on the day the seeder was run, so your order dates and daily counts will differ:

```text
Daily shop report for 2026-12-10 (UTC)

Orders on 2026-12-10: 3 in total. shipped: 1, refunded: 2.
Waiting for shipment as of now: 77 orders. The oldest was created on 2026-09-18 (ORD-212119). Only the 10 oldest are listed; newer ones are not shown.
  ORD-212119 | processing | 2026-09-18 | 954.05 USD
  ORD-927670 | paid | 2026-09-19 | 703.60 EUR
  ORD-491628 | processing | 2026-09-19 | 1945.97 USD
  ...
Products without images as of now: 12, for example SKU-12615 Leather Water Bottle, SKU-13617 Wireless Water Bottle.
Attention: 77 orders (paid or processing) are waiting for shipment.
```

## Security and privacy

- **Read-only.** Every tool is marked `readOnlyHint`, and tests check that no table changes when a tool runs.
- **No customer data.** No tool or prompt returns a customer's name, email, phone or address. A test creates a customer with known values and checks every tool and prompt on the server.
- **Bearer token on HTTP.** `/mcp/shop` needs `Authorization: Bearer <token>`. A missing or wrong token gets `401` with `{"message":"Unauthenticated."}`, also when the client sends no `Accept` header. The token is a Sanctum personal access token; the database keeps only its SHA-256 hash. This is demo-level auth, not MCP OAuth.
- **Rate limit.** 60 requests per minute per client IP on `/mcp/shop`, then `429` with `Retry-After`. The limit is checked before the token, so wrong tokens count too.
- **Origin check.** Browser requests with an `Origin` header are accepted only from `localhost`, `127.0.0.1`, `[::1]` or `APP_URL`; others get `403`.
- **stdio has no token.** It runs only as a local process started by the admin's own client.

## Demo data

`php artisan migrate --seed` uses a fixed seed, so these numbers are the same on every run:

| Data | Count |
|---|---|
| Customers | 50 |
| Products | 80 |
| Products without images | 12 |
| Orders | 300 |

Orders by status, all time:

| Status | Orders |
|---|---|
| `pending` | 35 |
| `paid` | 42 |
| `processing` | 35 |
| `shipped` | 43 |
| `delivered` | 47 |
| `cancelled` | 53 |
| `refunded` | 45 |

Order dates are spread over the 90 days before the seed runs, so counts for a given day or week depend on when you seeded.

## Development

```bash
php artisan test
vendor/bin/pint --test
```

Tests use factories and frozen time, never the demo seeder (except the seeder's own test). CI runs Pint and the tests on PHP 8.3 and 8.4.

## Limitations and next steps

- Auth is a single admin with a Sanctum token. Next: MCP OAuth, user roles.
- To connect from claude.ai, the server needs a public HTTPS address; `localhost` does not work there.
- The rate limit is per IP. Behind a proxy, configure trusted proxies, or all clients share one limit.
- No revenue totals: no tool sums money, and orders come in different currencies.
- Clients that support MCP Apps also show `list-orders` as a read-only orders table; other clients get the full text result. The table has no sorting, paging or editing.

## License

[MIT](LICENSE)
