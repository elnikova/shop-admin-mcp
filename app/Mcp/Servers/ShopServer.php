<?php

namespace App\Mcp\Servers;

use App\Mcp\Prompts\DailyShopReportPrompt;
use App\Mcp\Resources\OrdersTableApp;
use App\Mcp\Tools\CountOrdersByStatusTool;
use App\Mcp\Tools\ListOrdersTool;
use App\Mcp\Tools\ListProductsWithoutImagesTool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Shop Server')]
#[Version('0.1.0')]
#[Instructions('Read-only access to a demo shop for its administrator. Tools answer questions about orders and products from live shop data. No tool changes data and no tool returns customer personal data.')]
class ShopServer extends Server
{
    protected array $tools = [
        CountOrdersByStatusTool::class,
        ListOrdersTool::class,
        ListProductsWithoutImagesTool::class,
    ];

    protected array $resources = [
        OrdersTableApp::class,
    ];

    protected array $prompts = [
        DailyShopReportPrompt::class,
    ];
}
