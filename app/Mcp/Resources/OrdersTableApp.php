<?php

namespace App\Mcp\Resources;

use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\AppResource;
use Laravel\Mcp\Server\Attributes\AppMeta;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Attributes\Uri;

/**
 * Read-only table of the orders returned by list-orders, shown inside clients that support MCP Apps.
 * The page reads no data itself: it renders the structuredContent of the list-orders call that opened it.
 * Clients without MCP Apps keep using the tool's text result.
 *
 * domain: false leaves ui.domain out. The stdio server has no URL to hash, and the app runs no
 * OAuth flow of its own, so it does not need a dedicated sandbox domain.
 */
#[Name('orders-table')]
#[Uri('ui://orders-table')]
#[Title('Orders table')]
#[Description('Read-only table of the orders returned by list-orders.')]
#[AppMeta(domain: false)]
class OrdersTableApp extends AppResource
{
    public function handle(Request $request): Response
    {
        return Response::view('mcp.orders-table-app', [
            'title' => $this->title(),
        ]);
    }
}
