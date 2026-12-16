# Spec: Shop Admin MCP Server (portfolio demo)

Status: implemented (steps 1–14) · Date: 2026-12-16 · Repository: https://github.com/elnikova/shop-admin-mcp

## 1. Problem

A shop administrator answers the same questions every day: how many orders are in each status, which paid orders have not shipped, which products have no photo. Today this means clicking through admin screens. With an MCP server, the admin asks an AI client (Claude Desktop, Claude Code, MCP Inspector) in plain language and gets the answer from live shop data.

For the portfolio, the project must show production habits in Laravel + AI work: typed tools with validated input, tests, CI, auth, privacy by design and a clear README. It must not be "I called an LLM API".

## 2. Goal

A small, public Laravel repository with an MCP server built on `laravel/mcp`, exposing three read-only tools over fake shop data, that a reviewer can understand in about 2 minutes (README + screenshots) and run locally in under 5 minutes.

**Assumption:** the main audience is hiring managers and clients looking for Laravel + AI work, so README and screenshots matter as much as tests and CI.

## 3. First version (scope)

- Laravel 13 app with models and migrations: `Customer`, `Product`, `ProductImage`, `Order`. `Customer` exists so orders look real, but its data is never returned by any tool.
- Seeders with fake data: about 50 customers, 80 products (about 15% without images), 300 orders spread over the last 90 days and all statuses.
- MCP server `ShopServer` with three tools:
  1. `count-orders-by-status`: count per status, plus total. Optional `date_from` / `date_to`.
  2. `list-orders`: returns `number`, `status`, `created_at`, `total_cents`, `currency` per order. Filters: `status` (one or more), `date_from`, `date_to`, `limit` (default 20, max 100). Optional `sort`: `newest` (default) or `oldest`, by creation time.
  3. `list-products-without-images`: returns `sku` and `name` per product that has no image. Optional `limit` (default 20, max 100), `active_only` (boolean, default true). Sort: by SKU.
- Both list tools report the total match count: `total_matching` in structured content and "Showing 20 of 134" in the text.
- One prompt `daily-shop-report` that tells the client to use all three tools and write a short summary.
- Two transports: local stdio (for Claude Desktop and Claude Code) and HTTP with a bearer token (for Claude Code and MCP Inspector).
- Pest tests for every tool, GitHub Actions CI.
- Stage 3: a read-only orders table in plain JavaScript, shown inside the client through MCP Apps (`#[RendersApp]`).
- Stage 4: README in English with screenshots, an architecture diagram, design decisions and connection config for all three clients. A demo GIF is optional.

## 4. Out of scope

- Any write action: changing status, refunds, editing products.
- Any customer data in tool output: name, email, phone, address. No filter by customer.
- Order line items (`OrderItem`), per-product sales stats.
- OAuth (Passport), multi-tenant shops, user roles. Mentioned in README as next steps only.
- Own chat UI or calls to an LLM API.
- Classic admin panel (Blade, Filament, Nova).
- In the MCP Apps table: editing, server-side pagination, sorting that calls back to the server.
- Currency conversion, money reports, regions, real payment or shipping integrations.

## 5. User flow

Setup (all clients): `git clone`, `cd`, `composer install`, `cp .env.example .env`, `php artisan key:generate`, `php artisan migrate --seed`.

**A. Claude Desktop (local stdio, no token)**
1. Developer adds the server to `claude_desktop_config.json`: command `php`, args `["<path>/artisan", "mcp:start", "shop"]` (example in README).
2. Claude Desktop starts the server as a local process.

**B. Claude Code and MCP Inspector (HTTP + token)**
1. Developer runs `php artisan serve` and `php artisan shop:token` (prints a token).
2. Claude Code: `claude mcp add --transport http shop-http http://127.0.0.1:8000/mcp/shop --header "Authorization: Bearer <token>"`.
3. MCP Inspector: set `APP_URL` in `.env` to the address of `php artisan serve`, run `php artisan mcp:inspector mcp/shop`, then add the `Authorization` header in the Inspector UI.

**Then, in any client:**
1. Admin asks: "Show paid orders from last week that are not shipped yet."
2. The client calls `list-orders` with `status=["paid"]`, `date_from`, `date_to`.
3. The server validates input, queries the database and returns a text table with "Showing N of M". If the client supports MCP Apps, it also shows the orders table.
4. Admin asks: "Which products have no photo?" and gets SKU and name with "Showing N of M".

## 6. Rules

- **Read-only.** No tool writes to the database. All tools carry `#[IsReadOnly]` (`Laravel\Mcp\Server\Tools\Annotations\IsReadOnly`).
- **No customer data.** No tool response (text, structured content or MCP App data) contains customer name, email, phone or address. Queries select only the needed columns; `Customer` is never eager-loaded into tool output.
- **Statuses** (enum `OrderStatus`): `pending`, `paid`, `processing`, `shipped`, `delivered`, `cancelled`, `refunded`. **Assumption:** this list is enough for the demo.
- **Money:** `orders.total` is an unsigned integer in minor units (cents), `orders.currency` is an ISO 4217 code. No floats anywhere. The response gives the amount as `total_cents` (integer in minor units, named so a client does not read cents as whole units) plus `currency`; the database column stays `orders.total`. The text table shows it formatted, e.g. `1250.00 EUR`. **Assumption:** seeders use only currencies with 2 minor digits (EUR, USD).
- **Order number:** unique human-readable string, e.g. `ORD-000123`.
- **Totals:** each list response includes the count of all rows that match the filters (before `limit`) as `total_matching`, shown in the text as "Showing {returned} of {total_matching}".
- **List responses.** Structured content of both list tools: `filters` (the applied values, defaults filled in), the rows, `returned` and `total_matching`. Rows of `list-orders` are `orders`; rows of `list-products-without-images` are `products`, each with exactly `sku` and `name`, sorted by `sku`, then `id` (stable order). The text shows "Showing {returned} of {total_matching} active products without images, by SKU:" (without "active" when `active_only` is false), then one `SKU | name` line per product.
- **`sort`** (`list-orders`): `newest` (default) or `oldest`, by `created_at`. Orders created in the same second keep a stable order: `id` descending for `newest`, ascending for `oldest`. Omitted, `null` or blank means `newest`. Matching is exact: any other string (e.g. `"asc"`, `"OLDEST"`, `" oldest "`) returns `Unknown sort "asc". Allowed values: newest, oldest.`; a non-string (number, boolean, list) returns `sort must be one of: newest, oldest.` The schema declares `"type": "string"`, `"enum": ["newest", "oldest"]` and `"default": "newest"`. The applied value is `filters.sort` in structured content, and the text and the orders table name it: "Showing 10 of 77 orders, oldest first". Without `sort`, the text is the same as before the parameter existed ("…, newest first").
- **`active_only`** (`list-products-without-images`): omitted, `null` or blank means `true` (only products with `is_active = true`); `false` also lists inactive products. Accepted values are those of Laravel's `boolean` rule: `true`, `false`, `1`, `0`, `"1"`, `"0"`; anything else (e.g. `"yes"`, `"true"`, `5`) returns "active_only must be true or false." The schema declares it as `"type": "boolean"` with `"default": true`.
- **Validation:** unknown status, `limit` outside 1–100, wrong date format (not `Y-m-d`) or `date_from` after `date_to` return a validation error with a clear message, never an exception or a 500.
  - **Dates (all tools, one shared implementation).** If `date_from` has a wrong format, only its format error is returned; the "date_to must be the same day as date_from or later" check runs only when `date_from` is a valid date.
  - **`null` and blank strings = missing parameter (all tools).** An optional parameter sent as `null`, `""` or a whitespace-only string behaves exactly as if it were left out (no filter, or its default). Clients such as MCP Inspector send `""` for a cleared form field. Any other value in a wrong format is a validation error.
  - **The schema does not declare these values.** The server accepts them, but the input schema stays simple: optional parameters with their own type only (e.g. `"type": "string"` for a date), no `"null"` in the type, and descriptions say "Omit for …" without mentioning `null` or empty strings.
- **Empty result:** return a clear text such as "No orders found for status=paid, 2026-12-01..2026-12-07" or "No active products without images found.", not an empty array.
- **Counts:** `count-orders-by-status` returns every status, including those with 0. The sum equals the total.
- **"Without images":** a product with zero rows in `product_images`. **Assumption:** images live in a separate table, not in a `photo` column.
- **Auth:** the HTTP route requires `Authorization: Bearer <token>`; missing or wrong token gives 401. Sanctum personal access token on a single admin user, created by `shop:token`. Demo level, stated as such in README. The stdio transport has no token: it runs only as a local process started by the admin's own client.
- **Rate limit:** 60 requests per minute per client IP on the HTTP route, then 429. It is checked before the token, so requests with a missing or wrong token count too.
- **Dates** are stored in UTC and returned in ISO 8601.

## 7. Technical notes

Based on the `laravel/mcp` docs and source (checked 2026-12-16) and kept in step with the code.

- **Stack:** Laravel 13 (latest stable, released 2026-03-17), PHP 8.3+, `laravel/mcp` ^1.4 (latest tag v1.4.0), `laravel/sanctum`, Pest, SQLite for local and CI. CI matrix: PHP 8.3 and 8.4.
- **Server:** `app/Mcp/Servers/ShopServer.php` (`php artisan make:mcp-server`), registered in `routes/ai.php`:
  - `Mcp::local('shop', ShopServer::class)` — started by `php artisan mcp:start shop`.
  - `Mcp::web('/mcp/shop', ShopServer::class)->middleware([ThrottleMcpRequests::class, 'auth:sanctum'])`. `app/Http/Middleware/ThrottleMcpRequests.php` wraps Laravel's throttle so that it runs before authentication.
- **Tools** in `app/Mcp/Tools/`: `CountOrdersByStatusTool`, `ListOrdersTool`, `ListProductsWithoutImagesTool`. Each defines `schema(JsonSchema $schema)` and validates in `handle(Request $request)` with `$request->validate([...])`.
- **Prompt:** `app/Mcp/Prompts/DailyShopReportPrompt.php`. For orders waiting for shipment it asks for `list-orders` with `status=["paid","processing"]`, `sort="oldest"`, `limit=10`. The report names the count and the oldest order by creation date; the data has no payment date, so the prompt never speaks of how long an order has waited. It lists up to 10 orders, oldest first, and skips the list (and the "only the 10 oldest are listed" note) only when the client knows for certain that it has shown the orders table for that call. With no orders waiting, the report says "No orders are waiting for shipment.", names no oldest order and does not suggest checking shipments.
- **Queries** in small classes (`app/Queries/`) that return `{items, total}`; tools stay thin. `ListOrdersQuery` selects only `number, status, created_at, total, currency`; `ListOrdersTool` returns the `total` column as `total_cents`. `ListProductsWithoutImagesQuery` selects only `sku, name` (`whereDoesntHave('images')`). Shared input handling lives in traits in `app/Mcp/Tools/Concerns/`: `TreatsBlankAsMissing` (null and blank = omitted, all tools), `ValidatesDateRange` (date filters, every tool with dates) and `ValidatesLimit` (`limit` rules, messages, default and schema, both list tools).
- **Data:** `orders(id, number unique, customer_id, status, total unsigned int, currency char(3), created_at, updated_at)`. Indexes: `orders(status, created_at)`, `product_images(product_id)`. Enum `app/Enums/OrderStatus.php` used in migration, factory, validation and schema.
- **Seeders vs tests:** `DatabaseSeeder` uses a fixed seed (`fake()->seed(42)`) for the demo only. Tests never use the seeder (except the seeder's own test): each test builds its own data with factories and freezes time with `$this->travelTo('2026-06-15 12:00:00')`.
- **README numbers:** only numbers that do not depend on the current date: total orders, products, products without images, counts by status across all time. No "last 7 days" figures. Exception: one example report, marked as sample output, naming the day the demo data was seeded and saying that order dates depend on the day the seeder was run, may show daily counts, dates and order numbers from that seed.
- **Tests** in `tests/Feature/Mcp/*` with the package helpers: `ShopServer::tool(ListOrdersTool::class, [...])->assertOk()->assertSee(...)`, `->assertHasErrors([...])`, `->assertDontSee(...)` if available. HTTP tests for 401 on the web route. The privacy test (`tests/Feature/Mcp/PrivacyTest.php`) reads the tool list from `ShopServer` itself (`createContext()->tools()`), so a newly registered tool is called automatically; each tool needs an entry in the test's `privacyChecks()` naming the records it must return, and the test fails for a tool without one. It creates a customer with known name, email, phone and address, that customer's orders and a product without images; for each tool it first asserts the call succeeds and returns those records (text and structured content), then that none of the customer values appear in the text or the structured content: the full fields and the first and last name on their own (case-insensitive), and the phone as digits only, compared with spaces and hyphens removed from the response.
- **MCP Apps (stage 3).** Supported since `laravel/mcp` v0.7.0 (PR #196); the Laravel docs page has no Apps section yet, so the source and PR are the reference.
  - `php artisan make:mcp-app-resource OrdersTableApp` creates `app/Mcp/Resources/OrdersTableApp.php` (extends `Laravel\Mcp\Server\AppResource`, MIME `text/html;profile=mcp-app`) and the view `resources/views/mcp/orders-table-app.blade.php`. The resource sets `#[Uri('ui://orders-table')]` and `#[AppMeta(domain: false)]`: the stdio server has no URL to hash for `ui.domain`, and the app runs no OAuth flow of its own.
  - `ListOrdersTool` gets `#[RendersApp(resource: OrdersTableApp::class)]` (`Laravel\Mcp\Server\Attributes\RendersApp`), which adds `_meta.ui.resourceUri` to the tool listing. The server advertises the UI capability once an `AppResource` is registered.
  - The view uses the `<x-mcp::app>` Blade component, which inlines the package's JS SDK (`createMcpApp`, `app.onToolResult(...)`, `app.callServerTool(...)`, `app.autoResize()`). The SDK applies the host theme: `data-theme` and `color-scheme` on `<html>`, host style variables (`--color-*`, `--font-*`) on `:root`; the view gives `light-dark()` fallbacks. No external scripts, styles or CDNs.
  - **Decision (step 11): no Vue.** The table stays plain JavaScript in the Blade view. It is read-only, so Vue would add a Vite build and a bundle to inline without any benefit.
  - **Confirmed (step 10):** the app gets the orders from the result of the `list-orders` call that opened it (`app.onToolResult`, which receives `structuredContent`); it never calls a tool itself. An error result, or one without `structuredContent.orders`, shows the tool's error text, not "No orders found".

## 8. Acceptance criteria

1. `php artisan migrate:fresh --seed` runs without errors and creates at least 300 orders covering all 7 statuses, and at least 10 products without images.
2. `count-orders-by-status` returns all 7 statuses; the sum of counts equals the number of orders created in the test.
3. With time frozen, `count-orders-by-status` with `date_from`/`date_to` counts only orders created in that range (inclusive).
4. `list-orders` with `status=["paid","processing"]` returns only orders with those statuses, newest first; with `sort="oldest"` oldest first. Orders created in the same second are ordered by `id` (descending for newest, ascending for oldest).
5. Each `list-orders` row has exactly the fields `number`, `status`, `created_at`, `total_cents`, `currency`; `total_cents` is an integer in minor units equal to the stored `orders.total`.
6. `list-orders` returns 20 rows by default and never more than `limit`.
7. `list-orders` and `list-products-without-images` include `total_matching` in structured content and "Showing {returned} of {total_matching}" in the text; with 25 matching orders and `limit=10`, the response says "Showing 10 of 25" and `total_matching` is 25.
8. `list-orders` with `limit=101`, `status=["unknown"]`, `sort="asc"`, `date_from="16-12-2026"` or `date_from` after `date_to` returns a validation error message, not an exception. A wrongly formatted `date_from` gives only the format error, not the date order error (both date tools).
9. `list-orders` with filters that match nothing returns a "No orders found" text that names the filters.
10. `list-products-without-images` returns only products with no images; a product that gets one image disappears from the result. Each row has exactly `sku` and `name`; only active products unless `active_only` is false.
11. No tool response contains customer data: a test creates customers with known name, email, phone and address, calls every tool registered on `ShopServer` (and, from step 8, the prompt), checks that each call returns the expected records, and none of these values appear in any response.
12. No tool changes the database: row counts of all tables are the same before and after calling every tool.
13. HTTP: `POST /mcp/shop` without a token returns 401; with a wrong token returns 401; with a token from `shop:token` `tools/list` returns the 3 tools.
14. stdio: `php artisan mcp:start shop` answers `tools/list` with the 3 tools without any token (smoke test or documented manual check).
15. Every tool has Pest tests; tests use only factories and frozen time, never the demo seeder (except criterion 1). CI is green on PHP 8.3 and 8.4 for the main branch.
16. Prompt `daily-shop-report` is listed by `prompts/list` and its text names all three tools.
17. Stage 3: `tools/list` shows `_meta.ui.resourceUri` on `list-orders` pointing to the `ui://` resource; in a client with MCP Apps support the plain JavaScript table shows the same rows and the same sort ("newest first" / "oldest first") as the text result; in a client without support the text result still works.
18. Stage 4: README has setup in 6 commands or fewer, including `git clone` and `cd`, checked on a clean clone; config for Claude Desktop (stdio), Claude Code (HTTP + token) and MCP Inspector (HTTP + token); screenshots; an architecture diagram; a "Design decisions" section; a CI badge; the tool list; a "Limitations / next steps" section; and only numbers that do not depend on the current date (except the example report marked with its seed day, see §7 "README numbers").
19. `list-orders` with `sort` omitted, `null`, blank or `"newest"` returns the same text as before the parameter existed; with `sort="oldest"` the text starts "Showing N of M orders, oldest first" and `filters.sort` is `"oldest"`.
20. `daily-shop-report` asks for `list-orders` with `sort="oldest"` and `limit=10`, names the oldest order by creation date, lists the orders unless the orders table is certainly shown, says plainly when no orders are waiting (no oldest order, no advice to check shipments), and never calls `created_at` a payment date.

## 9. Risks

- **MCP Apps docs (low).** `laravel/mcp` supports MCP Apps (`AppResource`, `#[RendersApp]`), but the official docs have no Apps section yet; the source and PR #196 are the reference. The table uses only Blade with the inlined SDK, the path the package shows.
- **MCP Apps API churn (medium).** The classes were renamed during the PR (`UiResource` → `AppResource`) and `ui.domain` handling changed in v0.8.2 and v1.1.2. Pin `laravel/mcp` in `composer.lock`; CI catches breaks.
- **Client support for MCP Apps (medium).** Clients render MCP Apps differently or not at all. Clients that support MCP Apps show the table; the rest get the full text result, so text output must always stay complete.
- **Privacy leak by accident (medium).** A later change could eager-load `customer`. Criterion 11 guards it.
- **Token approach (low).** Sanctum bearer token is fine for a demo but is not the MCP auth spec (OAuth). README says so openly. HTTP routes also validate the `Origin` header since `laravel/mcp` v1.2.0; Inspector setup must allow for it.
- **Fake data looks fake (low).** Fixed seed and realistic product names make the screenshots convincing.

## 10. Build order

Each step ends in a working, committable state.

1. Laravel 13 skeleton, Pest, Pint, SQLite. CI workflow running the empty test suite.
2. Enum, migrations, models, factories, seeders with fixed seed. Test for criterion 1.
3. `ShopServer` + `count-orders-by-status` on local transport, with tests (2, 3, 12).
4. `list-orders` with fields, totals, filters and validation, with tests (4–9).
5. `list-products-without-images`, with tests (7, 10).
6. Privacy test across all tools (11).
7. HTTP route + Sanctum + `shop:token`, stdio smoke check, with tests (13, 14).
8. Prompt `daily-shop-report`, with test (16).
9. First README draft, text only, with a text example of the daily report (before stage 3, so the project is showable even if stage 3 slips). `ReadmeTest` keeps tool and prompt names, arguments and numbers in the README in step with the code.
10. `make:mcp-app-resource` with a plain Blade + JS table (styled, tested, checked in MCP Inspector and Claude Desktop).
11. No Vue (see §7): the table stays plain JavaScript, with a test for the tool's `_meta.ui.resourceUri` (17).
12. Final README in English: screenshots, architecture diagram, design decisions, limitations and next steps, CI badge, `git clone` and `cd` as the first Quick start commands (18). A demo GIF is optional and not included.
13. `list-orders` optional `sort` (`newest` default, `oldest`), shown in the text, structured content and orders table, with tests (4, 8, 17, 19).
14. `daily-shop-report` asks for the oldest orders waiting for shipment (step 13) and repeats no table rows when the table is certainly shown, with tests (20).
