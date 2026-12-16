<?php

use App\Http\Middleware\ThrottleMcpRequests;
use App\Providers\AppServiceProvider;
use Illuminate\Auth\Middleware\Authenticate;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

const MCP_URL = '/mcp/shop';

function toolsListBody(): string
{
    return json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]);
}

/**
 * POST a raw JSON-RPC body. No Accept header is added unless given (unlike
 * postJson), so the request looks like a client that does not ask for JSON.
 *
 * @param  array<string, string>  $headers
 */
function postMcp(array $headers = []): TestResponse
{
    $server = ['CONTENT_TYPE' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', MCP_URL, server: $server, content: toolsListBody());
}

function issueToken(): string
{
    Artisan::call('shop:token');

    return shopTokenFromOutput(Artisan::output());
}

function assertJson401(TestResponse $response): void
{
    $response->assertStatus(401)
        ->assertHeader('Content-Type', 'application/json')
        ->assertExactJson(['message' => 'Unauthenticated.']);

    expect($response->headers->get('Location'))->toBeNull();
}

it('returns a JSON 401 without a token, whatever the Accept header', function (array $headers) {
    assertJson401(postMcp($headers));
})->with([
    'no Accept header' => [['Accept' => '']],
    'browser Accept (text/html)' => [['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8']],
    'MCP Accept' => [['Accept' => 'application/json, text/event-stream']],
]);

it('returns a JSON 401 with a wrong or malformed token, without an Accept header', function (string $authorization) {
    issueToken();

    assertJson401(postMcp(['Accept' => '', 'Authorization' => $authorization]));
})->with([
    'unknown token' => ['Bearer 1|thisIsNotTheRightToken'],
    'no id prefix' => ['Bearer thisIsNotTheRightToken'],
    'not a bearer' => ['Basic YWRtaW46c2VjcmV0'],
]);

it('lists the 3 tools with a token from shop:token', function () {
    $response = postMcp(['Accept' => 'application/json, text/event-stream', 'Authorization' => 'Bearer '.issueToken()]);

    $response->assertOk();

    expect(collect($response->json('result.tools'))->pluck('name')->sort()->values()->all())
        ->toBe(['count-orders-by-status', 'list-orders', 'list-products-without-images']);
});

it('keeps the default login redirect for routes outside /mcp', function () {
    Route::get('/needs-login', fn () => 'secret')->middleware('auth');
    Route::get('/login', fn () => 'login page')->name('login');
    Route::getRoutes()->refreshNameLookups();

    $this->get('/needs-login')->assertRedirect('/login');
});

it('runs the rate limiter before authentication on the MCP route', function () {
    $route = Route::getRoutes()->match(request()->create(MCP_URL, 'POST'));
    $middleware = Route::gatherRouteMiddleware($route);

    $throttle = array_search(ThrottleMcpRequests::class, $middleware, true);
    $auth = collect($middleware)->search(fn (string $m): bool => str_starts_with($m, Authenticate::class));

    expect($throttle)->toBeInt()
        ->and($auth)->toBeInt()
        ->and($throttle)->toBeLessThan($auth);
});

it('answers 429 after the per-minute limit, with or without a token', function (bool $withToken) {
    $headers = ['Accept' => 'application/json, text/event-stream'];

    if ($withToken) {
        $headers['Authorization'] = 'Bearer '.issueToken();
    }

    $expected = $withToken ? 200 : 401;

    for ($i = 1; $i <= AppServiceProvider::MCP_REQUESTS_PER_MINUTE; $i++) {
        postMcp($headers)->assertStatus($expected);
    }

    postMcp($headers)
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'application/json')
        ->assertHeader('Retry-After');

    // The window is per minute: after it passes, requests go through again.
    $this->travel(61)->seconds();

    postMcp($headers)->assertStatus($expected);
})->with([
    'without token' => [false],
    'with token' => [true],
]);
