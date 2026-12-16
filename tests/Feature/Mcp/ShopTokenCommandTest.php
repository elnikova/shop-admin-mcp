<?php

use App\Console\Commands\ShopTokenCommand;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Sanctum\PersonalAccessToken;

function runShopToken(): string
{
    expect(Artisan::call('shop:token'))->toBe(0);

    return shopTokenFromOutput(Artisan::output());
}

function toolsListStatus(string $token): int
{
    // The test app keeps the resolved user between requests; a real request
    // starts with fresh guards.
    app('auth')->forgetGuards();

    return test()->call('POST', '/mcp/shop', server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json, text/event-stream',
        'HTTP_AUTHORIZATION' => 'Bearer '.$token,
    ], content: json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => []]))
        ->status();
}

it('creates the admin on the first run and reuses it on later runs', function () {
    expect(User::query()->count())->toBe(0);

    runShopToken();
    runShopToken();

    $admin = User::query()->sole();

    expect($admin->email)->toBe(ShopTokenCommand::ADMIN_EMAIL)
        ->and($admin->tokens()->count())->toBe(1);
});

it('uses an existing admin user without changing its password', function () {
    $admin = User::factory()->create(['email' => ShopTokenCommand::ADMIN_EMAIL]);
    $passwordHash = $admin->password;

    runShopToken();

    expect(User::query()->count())->toBe(1)
        ->and($admin->fresh()->password)->toBe($passwordHash);
});

it('prints the token once and revokes the previous mcp token on a new run', function () {
    $first = runShopToken();
    expect(toolsListStatus($first))->toBe(200);

    $second = runShopToken();

    expect($second)->not->toBe($first)
        ->and(toolsListStatus($first))->toBe(401)
        ->and(toolsListStatus($second))->toBe(200);
});

it('keeps the admin tokens that have another name', function () {
    runShopToken();
    $admin = User::query()->sole();
    $other = $admin->createToken('other')->plainTextToken;

    runShopToken();

    expect($admin->tokens()->pluck('name')->sort()->values()->all())->toBe(['mcp', 'other'])
        ->and(PersonalAccessToken::findToken($other))->not->toBeNull();
});

it('stores only the SHA-256 hash of the secret part of the token', function () {
    $token = runShopToken();
    [$id, $secret] = explode('|', $token, 2);

    $row = DB::table('personal_access_tokens')->sole();

    expect((string) $row->id)->toBe($id)
        ->and($row->token)->toBe(hash('sha256', $secret))
        ->and(json_encode($row))->not->toContain($secret);
});

it('writes nothing to the log', function () {
    Log::spy();

    runShopToken();

    Log::shouldNotHaveReceived('log');
    foreach (['emergency', 'alert', 'critical', 'error', 'warning', 'notice', 'info', 'debug', 'write'] as $level) {
        Log::shouldNotHaveReceived($level);
    }
});
