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
 * Verifies signed REST deliveries and acknowledges newly accepted events once stored.
 */
final class Receiver
{
    private const PATH = '/webhooks/receive';

    public const NAMESPACE = Rest::NAMESPACE;
    public const ROUTE = '/' . self::NAMESPACE . self::PATH;

    public function __construct(
        private Config $config,
        private Registry $registry,
        private Store $store,
        private Runner $runner,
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
        $url = rest_url(self::ROUTE);
        $filtered = apply_filters('fame_lahjoitukset_webhooks/endpoint_url', $url);
        return is_string($filtered) ? $filtered : $url;
    }

    public static function signature(string $body, string $secret, int $timestamp): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    public function authorizeBeforeParsing(mixed $result, mixed $server, WP_REST_Request $request): mixed
    {
        if ($result !== null || strcasecmp($request->get_route(), self::ROUTE) !== 0 || $request->get_method() !== 'POST') {
            return $result;
        }
        $authorized = $this->authorize($request);
        return $authorized === true ? null : $authorized;
    }

    public function authorize(WP_REST_Request $request): true|WP_Error
    {
        $secret = $this->config->secret();
        if (trim($this->config->slug()) === '' || !Config::validSecret($secret)) {
            return new WP_Error('not_configured', __('Webhook receiver is not configured.', 'fame_lahjoitukset'), ['status' => 503]);
        }

        $body = $request->get_body();
        if (strlen($body) > 65536) {
            return new WP_Error('body_too_large', __('Webhook body is too large.', 'fame_lahjoitukset'), ['status' => 413]);
        }

        $header = $request->get_header('x-lahjoitin-signature') ?? '';
        if (preg_match('/\At=([0-9]{1,12}),v1=([a-f0-9]{64})\z/', $header, $matches) === 1
            && abs(time() - (int) $matches[1]) <= 300
            && hash_equals(hash_hmac('sha256', $matches[1] . '.' . $body, $secret), $matches[2])
        ) {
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

        if ($event->organizationSlug() !== $this->config->slug()) {
            return new WP_Error('organization_mismatch', __('Webhook organization does not match.', 'fame_lahjoitukset'), ['status' => 409]);
        }

        if (!$this->config->accepts($event)) {
            return $this->response('ignored', 200);
        }
        try {
            if (!apply_filters('fame_lahjoitukset_webhooks/accept', true, $event)) {
                return $this->response('ignored', 200);
            }
        } catch (Throwable) {
            return new WP_Error('accept_failed', __('Webhook acceptance check failed.', 'fame_lahjoitukset'), ['status' => 503]);
        }

        $names = $this->registry->jobNamesFor($event->type());
        $rowId = $this->store->install() ? $this->store->accept($event, $body, $names) : false;
        if ($rowId === false) {
            return new WP_Error('storage_failed', __('Webhook event could not be stored.', 'fame_lahjoitukset'), ['status' => 503]);
        }
        if ($rowId === 0) {
            return $this->response('duplicate', 200);
        }
        if ($names === []) {
            return $this->response('waiting_listener', 202);
        }

        $this->runner->dispatch($rowId);
        return $this->response('queued', 202);
    }

    public function preventCaching(WP_HTTP_Response $response, mixed $server, WP_REST_Request $request): WP_HTTP_Response
    {
        if (strcasecmp($request->get_route(), self::ROUTE) === 0) {
            $response->header('Cache-Control', 'private, no-store');
        }
        return $response;
    }

    private function response(string $status, int $code): WP_REST_Response
    {
        return new WP_REST_Response(['status' => $status], $code, ['Cache-Control' => 'private, no-store']);
    }
}
