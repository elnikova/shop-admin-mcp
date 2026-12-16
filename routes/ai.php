<?php

use App\Mcp\Servers\ShopServer;
use Laravel\Mcp\Facades\Mcp;

// Local stdio transport: php artisan mcp:start shop
Mcp::local('shop', ShopServer::class);
