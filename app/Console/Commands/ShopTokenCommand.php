<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Issues the bearer token for the HTTP MCP route (/mcp/shop).
 *
 * Demo-level auth: one admin user, one active "mcp" token. Running the command
 * again revokes the previous "mcp" token. Sanctum stores only the SHA-256 hash
 * of the token; the plain text is printed once to the console and never logged.
 */
#[Signature('shop:token')]
#[Description('Create the shop admin if missing and issue a new MCP bearer token (revokes the previous one)')]
class ShopTokenCommand extends Command
{
    public const ADMIN_EMAIL = 'admin@shop.test';

    public const ADMIN_NAME = 'Shop Admin';

    public const TOKEN_NAME = 'mcp';

    public function handle(): int
    {
        $token = DB::transaction(function (): string {
            $admin = User::query()->firstOrCreate(
                ['email' => self::ADMIN_EMAIL],
                // Nobody logs in with a password: the account exists only to own the token.
                ['name' => self::ADMIN_NAME, 'password' => Str::password(32)],
            );

            $admin->tokens()->where('name', self::TOKEN_NAME)->delete();

            return $admin->createToken(self::TOKEN_NAME)->plainTextToken;
        });

        $this->components->info('New MCP token for '.self::ADMIN_EMAIL.'. It is shown only once; the previous "'.self::TOKEN_NAME.'" token no longer works.');
        $this->line($token);
        $this->newLine();
        $this->line('Use it as: Authorization: Bearer <token>');

        return self::SUCCESS;
    }
}
