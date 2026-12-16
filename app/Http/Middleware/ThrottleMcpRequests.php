<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Symfony\Component\HttpFoundation\Response;

/**
 * Applies the "mcp" rate limiter before authentication.
 *
 * Laravel sorts route middleware by priority, and ThrottleRequests (and any
 * subclass of it) ranks below AuthenticatesRequests, so `throttle:mcp` would
 * run after `auth:sanctum` and requests with a missing or wrong token would
 * never be counted. This class wraps ThrottleRequests instead of extending it,
 * so it is not in the priority list and keeps its place in the route: before
 * auth. The global middleware priority stays unchanged.
 */
class ThrottleMcpRequests
{
    public const LIMITER = 'mcp';

    public function __construct(private readonly ThrottleRequests $throttle) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        return $this->throttle->handle($request, $next, self::LIMITER);
    }
}
