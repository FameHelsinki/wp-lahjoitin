<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

/**
 * For sites that gate anonymous REST access before WordPress dispatches a route.
 * Core has resolved rest_route by the time rest_authentication_errors runs.
 */
function is_webhook_request(?\WP_REST_Request $request = null): bool
{
    global $wp;
    $route = $request?->get_route() ?? $wp->query_vars['rest_route'] ?? null;
    $method = $request?->get_method() ?? $_SERVER['REQUEST_METHOD'] ?? null;
    return $method === 'POST' && is_string($route) && strcasecmp(rtrim($route, '/'), Receiver::ROUTE) === 0;
}
