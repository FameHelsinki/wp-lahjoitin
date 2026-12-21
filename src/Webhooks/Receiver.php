<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use DateTimeImmutable;
use DateTimeZone;
use Fame\WordPress\Lahjoitukset\Rest;
use InvalidArgumentException;
use Throwable;
use WP_Error;
use WP_HTTP_Response;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Verifies signed REST deliveries and runs the site's listeners before acknowledging them.
 */
final class Receiver
{
    private const PATH = '/webhooks/receive';
    private const MAX_BODY_BYTES = 65536;

    public const NAMESPACE = Rest::NAMESPACE;
    public const ROUTE = '/' . self::NAMESPACE . self::PATH;

    public function __construct(
        private Config $config,
        private Registry $registry,
        private Store $store,
    ) {
    }

    public function register(): void
    {
        if (!$this->config->enabled()) {
            return;
        }

        register_rest_route(self::NAMESPACE, self::PATH, [
            'methods' => 'POST',
            'callback' => [$this, 'receive'],
            'permission_callback' => [$this, 'authorize'],
        ]);

        // WP normally validates JSON parameters before the permission callback.
        // Check the signed bytes before WordPress parses the body as JSON.
        add_filter('rest_pre_dispatch', [$this, 'authorizeBeforeParsing'], -10, 3);
        add_filter('rest_post_dispatch', [$this, 'preventCaching'], PHP_INT_MAX, 3);
    }

    public static function endpointUrl(): string
    {
        return rest_url(self::ROUTE);
    }

    public function authorizeBeforeParsing(mixed $result, mixed $server, WP_REST_Request $request): mixed
    {
        if ($result !== null || $request->get_method() !== 'POST' || strcasecmp(rtrim($request->get_route(), '/'), self::ROUTE) !== 0) {
            return $result;
        }
        $authorized = $this->authorize($request);
        return $authorized === true ? null : $authorized;
    }

    public function authorize(WP_REST_Request $request): true|WP_Error
    {
        if (!is_webhook_request($request)) {
            return new WP_Error('rest_no_route', __('No route was found matching the URL and request method.'), ['status' => 404]);
        }
        $secret = $this->config->secret();
        if (trim($this->config->slug()) === '' || !Config::validSecret($secret)) {
            return new WP_Error('not_configured', __('Webhook receiver is not configured.', 'fame_lahjoitukset'), ['status' => 503]);
        }

        $body = $request->get_body();
        if (strlen($body) > self::MAX_BODY_BYTES) {
            return new WP_Error('body_too_large', __('Webhook body is too large.', 'fame_lahjoitukset'), ['status' => 413]);
        }

        $header = $request->get_header('x-lahjoitin-signature') ?? '';
        if (Signature::verify($body, $header, $secret, time())) {
            return true;
        }

        return new WP_Error('invalid_signature', __('Invalid webhook signature.', 'fame_lahjoitukset'), ['status' => 401]);
    }

    public function receive(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $request->get_body();
        try {
            $event = Event::fromBody($body, new DateTimeImmutable('now', new DateTimeZone('UTC')));
        } catch (InvalidArgumentException) {
            return new WP_Error('invalid_event', __('Invalid webhook event.', 'fame_lahjoitukset'), ['status' => 400]);
        }

        if ($event->getOrganizationSlug() !== $this->config->slug()) {
            return new WP_Error('organization_mismatch', __('Webhook organization does not match.', 'fame_lahjoitukset'), ['status' => 409]);
        }
        if ($this->registry->registrationFailed()) {
            return new WP_Error('listener_registration_failed', __('Webhook processing is incomplete.', 'fame_lahjoitukset'), ['status' => 503]);
        }

        $listeners = $this->registry->listenersFor($event->getType());
        $states = false;
        if ($this->store->install()) {
            // An empty registry may be temporary. Honor existing receipts without creating new ones.
            $states = $this->registry->registered() === []
                ? $this->store->listenerStates($event)
                : $this->store->begin($event, array_keys($listeners));
        }
        if ($states === null) {
            return new WP_Error('listeners_unavailable', __('No webhook listeners are registered.', 'fame_lahjoitukset'), ['status' => 503]);
        }
        if ($states === false) {
            error_log('Lahjoitin Webhooks: receipt_storage_failed');
            return new WP_Error('storage_failed', __('Could not record the webhook delivery.', 'fame_lahjoitukset'), ['status' => 503]);
        }
        if ($states === []) {
            return $this->response('ignored');
        }

        return $this->runListeners($event, $listeners, $states);
    }

    /**
     * @param array<string, callable(Event): mixed> $listeners
     * @param array<string, string> $states
     */
    private function runListeners(Event $event, array $listeners, array $states): WP_REST_Response|WP_Error
    {
        // If a listener flushes HTTP headers early, the backend must retry.
        // WordPress sets the final status after a normal REST dispatch.
        if (is_webhook_request()) {
            status_header(503);
        }
        $ran = false;
        $complete = true;
        foreach ($states as $name => $state) {
            if ($state === 'done') {
                continue;
            }
            $token = wp_generate_uuid4();
            if ($state === 'running' || !isset($listeners[$name]) || !$this->store->claim($event, $name, $token)) {
                $complete = false;
                continue;
            }
            $ran = true;
            $success = self::invokeListener($listeners[$name], $event);
            if (!$this->store->finish($event, $name, $token, $success) || !$success) {
                $complete = false;
            }
        }
        if (!$complete) {
            return new WP_Error('listener_incomplete', __('Webhook processing is incomplete.', 'fame_lahjoitukset'), ['status' => 503]);
        }

        return $this->response($ran ? 'processed' : 'duplicate');
    }

    /** @param callable(Event): mixed $listener */
    private static function invokeListener(callable $listener, Event $event): bool
    {
        // exit skips finally. Set the failure status before WordPress flushes buffers on shutdown.
        $interrupted = static function (): void {
            status_header(503);
        };
        add_action('shutdown', $interrupted, 0);
        $level = ob_get_level();
        // Discard listener output even on flush or exit. It may contain donor data.
        ob_start(static fn (): string => '', 8192);
        try {
            return !is_wp_error($listener($event));
        } catch (Throwable) {
            return false;
        } finally {
            remove_action('shutdown', $interrupted, 0);
            while (ob_get_level() > $level) {
                if (!ob_end_clean()) {
                    break;
                }
            }
        }
    }

    public function preventCaching(WP_HTTP_Response $response, mixed $server, WP_REST_Request $request): WP_HTTP_Response
    {
        if (strcasecmp(rtrim($request->get_route(), '/'), self::ROUTE) === 0) {
            $response->header('Cache-Control', 'private, no-store');
        }
        return $response;
    }

    private function response(string $status): WP_REST_Response
    {
        return new WP_REST_Response(['status' => $status], 200, ['Cache-Control' => 'private, no-store']);
    }
}
