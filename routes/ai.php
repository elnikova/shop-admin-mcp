<?php

use App\Http\Middleware\ThrottleMcpRequests;
use App\Mcp\Servers\ShopServer;
use Laravel\Mcp\Facades\Mcp;

// Local stdio transport, no token: php artisan mcp:start shop
Mcp::local('shop', ShopServer::class);

// HTTP transport: Authorization: Bearer <token from php artisan shop:token>.
// The rate limit runs before auth, so wrong tokens are limited too.
Mcp::web('/mcp/shop', ShopServer::class)
    ->middleware([ThrottleMcpRequests::class, 'auth:sanctum']);
