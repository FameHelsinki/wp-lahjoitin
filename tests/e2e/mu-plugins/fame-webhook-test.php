<?php

/**
 * Plugin Name: Fame local webhook test listener
 * Description: Lets wp-env handle a signed send-test donation without an integration plugin.
 */

declare(strict_types=1);

use Fame\WordPress\Lahjoitukset\Webhooks\Registry;
use function Fame\WordPress\Lahjoitukset\Webhooks\is_webhook_request;

add_action('fame_lahjoitukset_webhooks/register', static function (Registry $registry): void {
    // Wait for signature verification. Registering unconditionally would acknowledge real donations.
    add_filter('rest_dispatch_request', static function ($result, WP_REST_Request $request) use ($registry) {
        if ($result !== null || !is_webhook_request($request) || $registry->registered() !== []) {
            return $result;
        }

        $body = $request->get_json_params();
        if (($body['type'] ?? null) === 'donation.completed' && ($body['data']['_lahjoitin_test'] ?? null) === true) {
            $registry->listen('donation.completed', 'test.listener', static function (): void {});
        }

        return $result;
    }, 10, 2);
});
