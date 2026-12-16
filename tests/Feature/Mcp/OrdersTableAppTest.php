<?php

use App\Enums\OrderStatus;
use App\Mcp\Resources\OrdersTableApp;
use App\Mcp\Servers\ShopServer;
use App\Mcp\Tools\ListOrdersTool;
use App\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

const ORDERS_TABLE_VIEW = 'resources/views/mcp/orders-table-app.blade.php';

beforeEach(function () {
    $this->travelTo('2026-06-15 12:00:00');
});

/**
 * The HTML page the resource serves.
 */
function ordersTableHtml(): string
{
    $response = ShopServer::resource(OrdersTableApp::class)->assertOk();

    return implode("\n", (fn (): array => $this->content())->call($response));
}

/**
 * Runs the pure functions of the page (between the <orders-table-logic> markers) in Node
 * with the given JavaScript and returns what it prints as JSON.
 */
function runOrdersTableLogic(string $javascript): mixed
{
    $view = file_get_contents(base_path(ORDERS_TABLE_VIEW));
    preg_match('#// <orders-table-logic>(.*?)// </orders-table-logic>#s', $view, $match);

    expect($match)->not->toBeEmpty('The view has no <orders-table-logic> block.');

    $result = Process::timeout(30)
        ->input($match[1]."\nprocess.stdout.write(JSON.stringify(({$javascript})));\n")
        ->run(['node', '--input-type=module']);

    expect($result->successful())->toBeTrue($result->errorOutput());

    return json_decode($result->output(), true, flags: JSON_THROW_ON_ERROR);
}

function nodeIsAvailable(): bool
{
    return Process::run(['node', '--version'])->successful();
}

/**
 * Locally the JavaScript tests skip without Node; in CI (GitHub sets CI=true) they run and fail instead.
 */
function skipOrdersTableLogic(): bool
{
    return ! getenv('CI') && ! nodeIsAvailable();
}

it('links list-orders to the ui:// orders table for the model and the app', function () {
    $meta = app(ListOrdersTool::class)->toArray()['_meta']['ui'];

    expect(app(OrdersTableApp::class)->uri())->toBe('ui://orders-table')
        ->and($meta['resourceUri'])->toBe('ui://orders-table')
        ->and($meta['visibility'])->toBe(['model', 'app']);
});

it('is listed as an MCP App resource without a ui.domain', function () {
    ShopServer::resources()->assertRegistered(OrdersTableApp::class);

    $resource = app(OrdersTableApp::class)->toArray();

    expect($resource['uri'])->toBe('ui://orders-table')
        ->and($resource['mimeType'])->toBe('text/html;profile=mcp-app')
        ->and($resource['_meta']['ui'] ?? [])->not->toHaveKey('domain');
});

it('serves a self-contained page: inline SDK, no external resources, no innerHTML', function () {
    $html = ordersTableHtml();

    expect($html)->toContain('window.createMcpApp', 'app.onToolResult(render)', 'app.autoResize()', '<table id="orders">')
        ->not->toMatch('#<script[^>]*\bsrc=#i')
        ->not->toMatch('#<link\b#i')
        ->not->toMatch('#@import#i')
        ->not->toMatch('#https?://#i')
        ->not->toContain('innerHTML');
});

it('styles the page from the host theme with light and dark fallbacks', function () {
    $html = ordersTableHtml();

    expect($html)->toContain(
        'color-scheme: light dark',
        '--color-background-primary: light-dark(',
        '--color-text-primary: light-dark(',
        'font-family: var(--font-sans)',
        'position: sticky',
        'font-variant-numeric: tabular-nums',
        'max-height: 420px',
        'overflow: auto',
    );
});

it('turns a list-orders result into rows with UTC dates, money and the applied filters', function () {
    $view = runOrdersTableLogic(<<<'JS'
        viewModel({
            content: [{ type: 'text', text: 'Showing 2 of 25 orders' }],
            structuredContent: {
                filters: { status: ['paid', 'processing'], date_from: '2026-12-01', date_to: '2026-12-14', limit: 2 },
                orders: [
                    { number: 'ORD-000002', status: 'paid', created_at: '2026-12-14T19:59:12Z', total_cents: 123456, currency: 'EUR' },
                    { number: 'ORD-000001', status: 'processing', created_at: '2026-12-01T00:05:00Z', total_cents: 5, currency: 'USD' },
                ],
                returned: 2,
                total_matching: 25,
            },
        })
        JS);

    expect($view)->toBe([
        'kind' => 'rows',
        'summary' => 'Showing 2 of 25 orders, newest first',
        'filters' => 'Status: paid, processing · Created (UTC): 2026-12-01 to 2026-12-14 · Limit: 2',
        'rows' => [
            ['ORD-000002', 'paid', '14 Dec 2026, 19:59', '1234.56 EUR'],
            ['ORD-000001', 'processing', '1 Dec 2026, 00:05', '0.05 USD'],
        ],
    ]);
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('shows the applied sort in the summary, newest first when sort is missing', function () {
    $summaries = runOrdersTableLogic(<<<'JS'
        ['oldest', 'newest', undefined, 'sideways'].map((sort) => viewModel({
            structuredContent: {
                filters: sort === undefined ? { limit: 10 } : { limit: 10, sort },
                orders: [{ number: 'ORD-000001', status: 'paid', created_at: '2026-12-01T10:00:00Z', total_cents: 100, currency: 'EUR' }],
                returned: 1,
                total_matching: 77,
            },
        }).summary)
        JS);

    expect($summaries)->toBe([
        'Showing 1 of 77 orders, oldest first',
        'Showing 1 of 77 orders, newest first',
        'Showing 1 of 77 orders, newest first',
        'Showing 1 of 77 orders, newest first',
    ]);
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('shows the same orders and sort as the text result of list-orders with sort=oldest', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-14 19:59:12')->create(['total' => 123456, 'currency' => 'EUR']);
    Order::factory()->status(OrderStatus::Processing)->createdAt('2026-06-01 00:05:00')->create(['total' => 5, 'currency' => 'USD']);

    $response = ShopServer::tool(ListOrdersTool::class, ['status' => ['paid', 'processing'], 'sort' => 'oldest'])->assertOk();
    $result = (fn (): array => $this->response->toArray())->call($response)['result'];

    $view = runOrdersTableLogic('viewModel('.json_encode($result, JSON_THROW_ON_ERROR).')');
    $lines = explode("\n", $result['content'][0]['text']);

    expect($lines[0])->toBe('Showing 2 of 2 orders, oldest first (status=paid,processing):')
        ->and($view['summary'])->toBe('Showing 2 of 2 orders, oldest first')
        ->and(array_column($view['rows'], 1))->toBe(['processing', 'paid']);
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('shows dates in UTC whatever offset the timestamp has', function () {
    expect(runOrdersTableLogic("formatDate('2026-12-14T21:59:00+02:00')"))->toBe('14 Dec 2026, 19:59');
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('describes missing filters as all statuses and any date', function () {
    expect(runOrdersTableLogic("[describeFilters({ status: null, date_from: null, date_to: null, limit: 20 }), describeFilters({ date_from: '2026-12-01', limit: 5 }), describeFilters({ date_to: '2026-12-07', limit: 5 })]"))
        ->toBe([
            'Status: all · Created (UTC): any · Limit: 20',
            'Status: all · Created (UTC): from 2026-12-01 · Limit: 5',
            'Status: all · Created (UTC): until 2026-12-07 · Limit: 5',
        ]);
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('says "No orders found." only for a successful empty result', function () {
    expect(runOrdersTableLogic("viewModel({ structuredContent: { filters: { status: ['refunded'], limit: 20 }, orders: [], returned: 0, total_matching: 0 } })"))
        ->toBe(['kind' => 'empty', 'message' => 'No orders found.', 'filters' => 'Status: refunded · Created (UTC): any · Limit: 20']);
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('shows the tool error text for an error result or one without order data', function (string $result, string $message) {
    expect(runOrdersTableLogic("viewModel({$result})"))->toBe(['kind' => 'error', 'message' => $message]);
})->with([
    'isError with text' => [
        "{ isError: true, content: [{ type: 'text', text: 'date_from must be a date in Y-m-d format, for example 2026-12-01.' }] }",
        'Error: date_from must be a date in Y-m-d format, for example 2026-12-01.',
    ],
    'isError even with structured content' => [
        "{ isError: true, content: [{ type: 'text', text: 'Boom' }], structuredContent: { orders: [], returned: 0, total_matching: 0 } }",
        'Error: Boom',
    ],
    'no structured content' => [
        "{ content: [{ type: 'text', text: 'Something unexpected' }] }",
        'Error: Something unexpected',
    ],
    'no orders array' => [
        '{ content: [], structuredContent: { returned: 0 } }',
        'Error: list-orders returned no order data.',
    ],
    'nothing at all' => [
        'undefined',
        'Error: list-orders returned no order data.',
    ],
])->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('shows the same orders as the text result of the real list-orders tool', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-14 19:59:12')->create(['total' => 123456, 'currency' => 'EUR']);
    Order::factory()->status(OrderStatus::Processing)->createdAt('2026-06-01 00:05:00')->create(['total' => 5, 'currency' => 'USD']);
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-05-31 23:59:59')->create(['total' => 99900, 'currency' => 'USD']);
    Order::factory()->status(OrderStatus::Cancelled)->createdAt('2026-06-10 10:00:00')->create();

    $response = ShopServer::tool(ListOrdersTool::class, ['status' => ['paid', 'processing'], 'date_from' => '2026-06-01', 'limit' => 5])->assertOk();
    $result = (fn (): array => $this->response->toArray())->call($response)['result'];

    $view = runOrdersTableLogic('viewModel('.json_encode($result, JSON_THROW_ON_ERROR).')');

    // The text result: a "Showing N of M" line, then "number | status | created_at | money" per order.
    $lines = explode("\n", $result['content'][0]['text']);
    $expectedRows = array_map(function (string $line): array {
        [$number, $status, $createdAt, $money] = explode(' | ', $line);

        return [$number, $status, CarbonImmutable::parse($createdAt)->utc()->format('j M Y, H:i'), $money];
    }, array_slice($lines, 1));

    expect($expectedRows)->toHaveCount(2)
        ->and($view['kind'])->toBe('rows')
        ->and($view['rows'])->toBe($expectedRows)
        ->and($lines[0])->toStartWith('Showing 2 of 2 orders, newest first')
        ->and($view['summary'])->toBe('Showing 2 of 2 orders, newest first')
        ->and($view['filters'])->toBe('Status: paid, processing · Created (UTC): from 2026-06-01 · Limit: 5');
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('says the call was cancelled instead of waiting forever', function () {
    expect(runOrdersTableLogic("[cancelledView({ reason: ' User stopped it ' }), cancelledView({}), cancelledView(undefined)]"))->toBe([
        ['kind' => 'notice', 'message' => 'The list-orders call was cancelled (User stopped it). Ask again to see the orders.'],
        ['kind' => 'notice', 'message' => 'The list-orders call was cancelled. Ask again to see the orders.'],
        ['kind' => 'notice', 'message' => 'The list-orders call was cancelled. Ask again to see the orders.'],
    ]);
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('says the table could not connect when initialization fails', function () {
    expect(runOrdersTableLogic("[connectionFailedView(new Error('Method not found: ui/initialize')), connectionFailedView(undefined), connectionFailedView(new Error('no answer within 10 seconds'))]"))->toBe([
        ['kind' => 'error', 'message' => 'Error: the table could not connect to the client: Method not found: ui/initialize. The text answer above is still complete.'],
        ['kind' => 'error', 'message' => 'Error: the table could not connect to the client. The text answer above is still complete.'],
        ['kind' => 'error', 'message' => 'Error: the table could not connect to the client: no answer within 10 seconds. The text answer above is still complete.'],
    ]);
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('shows a failure to show the result as such, not as a connection error', function () {
    $shown = runOrdersTableLogic(<<<'JS'
        (() => {
            const result = {
                structuredContent: {
                    filters: { limit: 1 },
                    orders: [{ number: 'ORD-000001', status: 'paid', created_at: '2026-12-14T19:59:00Z', total_cents: 100, currency: 'USD' }],
                    returned: 1,
                    total_matching: 1,
                },
            };
            const shown = [];

            // Showing the rows throws (for example, a DOM error), then the failure message is shown.
            renderWith((view) => {
                if (view.kind === 'rows') {
                    throw new Error('Cannot read properties of null.');
                }
                shown.push(view);
            }, result);

            // Building the rows throws: an order that is null.
            renderWith((view) => shown.push(view), { structuredContent: { ...result.structuredContent, orders: [null] } });

            return shown;
        })()
        JS);

    expect($shown)->toHaveCount(2)
        ->and($shown[0])->toBe(['kind' => 'error', 'message' => 'Error: the table could not show the list-orders result: Cannot read properties of null. The text answer above is still complete.'])
        ->and($shown[1]['kind'])->toBe('error')
        ->and($shown[1]['message'])->toStartWith('Error: the table could not show the list-orders result: ')
        ->and(json_encode($shown))->not->toContain('could not connect');
})->skip(fn () => skipOrdersTableLogic(), 'Node is not installed (skipped outside CI only).');

it('wires cancellation, a failed or silent initialization, wrapping and the sticky header line into the page', function () {
    $html = ordersTableHtml();

    // Cancellation and resizing are registered before onToolResult, which runs queued results at once.
    $cancelled = strpos($html, 'app.onToolCancelled((params) => show(cancelledView(params)))');
    $resize = strpos($html, 'app.autoResize()');
    $result = strpos($html, 'app.onToolResult(render)');

    expect($cancelled)->toBeInt()
        ->and($resize)->toBeInt()
        ->and($result)->toBeInt()
        ->and($cancelled)->toBeLessThan($result)
        ->and($resize)->toBeLessThan($result);

    expect($html)->toContain(
        'renderWith(show, result)',
        '.catch((error) => {',
        'show(connectionFailedView(error))',
        'const CONNECT_TIMEOUT_MS = 10000;',
        'overflow-wrap: anywhere',
        'border-collapse: separate; border-spacing: 0',
    );
});

it('keeps the text result of list-orders unchanged', function () {
    Order::factory()->status(OrderStatus::Paid)->createdAt('2026-06-14 19:59:12')->create(['number' => 'ORD-000002', 'total' => 123456, 'currency' => 'EUR']);

    $response = ShopServer::tool(ListOrdersTool::class, ['status' => ['paid']])->assertOk();
    $text = implode("\n", (fn (): array => $this->content())->call($response));

    expect($text)->toBe(implode("\n", [
        'Showing 1 of 1 orders, newest first (status=paid):',
        'ORD-000002 | paid | 2026-06-14T19:59:12Z | 1234.56 EUR',
    ]));
});

it('reads nothing from the database and changes nothing when the page is read', function () {
    Order::factory()->count(3)->create();
    $before = tableRowCounts();

    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });

    ordersTableHtml();

    expect($queries)->toBe(0)
        ->and(tableRowCounts())->toBe($before);
});

it('serves the page over HTTP only with a token', function () {
    $body = json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'resources/read', 'params' => ['uri' => 'ui://orders-table']]);
    $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json, text/event-stream'];

    $this->call('POST', '/mcp/shop', server: $server, content: $body)->assertStatus(401);

    Artisan::call('shop:token');
    $token = shopTokenFromOutput(Artisan::output());

    $response = $this->call('POST', '/mcp/shop', server: [...$server, 'HTTP_AUTHORIZATION' => 'Bearer '.$token], content: $body);

    $response->assertOk();
    expect($response->json('result.contents.0.uri'))->toBe('ui://orders-table')
        ->and($response->json('result.contents.0.mimeType'))->toBe('text/html;profile=mcp-app')
        ->and($response->json('result.contents.0.text'))->toContain('<table id="orders">');
});
