<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Tests\Integration;

use Fame\WordPress\Lahjoitukset\Plugin;
use Fame\WordPress\Lahjoitukset\Settings;
use Fame\WordPress\Lahjoitukset\Webhooks\Admin;
use Fame\WordPress\Lahjoitukset\Webhooks\Component;
use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use Fame\WordPress\Lahjoitukset\Webhooks\Event;
use Fame\WordPress\Lahjoitukset\Webhooks\Registry;
use Fame\WordPress\Lahjoitukset\Webhooks\Store;
use WP_Error;
use WP_REST_Request;
use function Fame\WordPress\Lahjoitukset\Webhooks\is_webhook_request;

/** Covers authentication, routing, campaign selection and the metadata retained on delivery. */
final class WebhookDeliveryTest extends WebhookTestCase
{
    public function testDisabledReceiverDoesNotExposeRoute(): void
    {
        $this->options[Config::ENABLED] = '0';
        $this->receiver->register();

        self::assertArrayNotHasKey(self::ROUTE, $this->server->get_routes());
        self::assertSame(404, $this->deliver($this->body('disabled'))->get_status());
        self::assertStringContainsString('Listeners are loaded when the webhook receiver is enabled.', $this->renderAdmin());
    }

    public function testRestExceptionMatchesOnlyTheWebhookPostRoute(): void
    {
        self::assertTrue(is_webhook_request(new WP_REST_Request('POST', self::ROUTE)));
        self::assertTrue(is_webhook_request(new WP_REST_Request('POST', strtoupper(self::ROUTE) . '/')));
        self::assertFalse(is_webhook_request(new WP_REST_Request('GET', self::ROUTE)));
        self::assertFalse(is_webhook_request(new WP_REST_Request('POST', '/fame-lahjoitukset/v1/providers')));
        self::assertFalse(is_webhook_request(new WP_REST_Request('POST', self::ROUTE . '/extra')));

        $this->receiver->register();
        $request = new WP_REST_Request('POST', self::ROUTE);
        $request->set_query_params(['_method' => 'POST']);
        self::assertSame(404, $this->server->dispatch($request)->get_status());
        $request->set_query_params([]);
        $request->set_header('X-HTTP-Method-Override', 'POST');
        self::assertSame(404, $this->server->dispatch($request)->get_status());
    }

    public function testRestExceptionChecksTheActualHttpMethodBeforeDispatch(): void
    {
        global $wp;
        $previousQueryVars = $wp->query_vars;
        $previousServer = $_SERVER;
        $previousGet = $_GET;
        try {
            unset($_GET['_method'], $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $wp->query_vars['rest_route'] = strtoupper(self::ROUTE) . '/';
            self::assertTrue(is_webhook_request());

            $_SERVER['REQUEST_METHOD'] = 'GET';
            self::assertFalse(is_webhook_request());

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_GET['_method'] = 'POST';
            self::assertFalse(is_webhook_request());
            unset($_GET['_method']);

            $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'POST';
            self::assertFalse(is_webhook_request());
            unset($_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE']);

            $wp->query_vars['rest_route'] = '/fame-lahjoitukset/v1/providers';
            self::assertFalse(is_webhook_request());
        } finally {
            $wp->query_vars = $previousQueryVars;
            $_SERVER = $previousServer;
            $_GET = $previousGet;
        }
    }

    public function testRejectsUnauthenticatedMalformedAndMisdirectedRequests(): void
    {
        $this->receiver->register();
        $body = $this->body('rejected-event');

        self::assertSame(404, $this->server->dispatch(new WP_REST_Request('GET', self::ROUTE))->get_status());
        self::assertSame(401, $this->deliver($body . "\n", $this->signature($body))->get_status());
        self::assertSame(401, $this->deliver('{bad-json}', '')->get_status());
        self::assertSame(413, $this->deliver(str_repeat('x', 65537))->get_status());
        self::assertSame(400, $this->deliver('{bad-json}')->get_status());
        self::assertSame(400, $this->deliver('{"version":1,"id":"array-data","type":"donation.completed","organization":{"slug":"test-org"},"data":[]}')->get_status());

        $listenerCalls = 0;
        $this->registry->listen('donation.completed', 'receipt', static function () use (&$listenerCalls): void {
            ++$listenerCalls;
        });
        self::assertSame(409, $this->deliver($this->body('other-org', organization: 'other-org'))->get_status());
        self::assertSame(0, $listenerCalls);

        $this->options[Config::SECRET] = 'invalid-secret';
        self::assertSame(503, $this->deliver($body)->get_status());
        self::assertSame([], $this->store->recentEvents('test-org'));
    }

    public function testServedSuccessAndErrorResponsesForTheRouteAreNotCacheable(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'receipt', static function (): void {});
        $body = $this->body('no-store', ['donor' => ['email' => self::DONOR_EMAIL]]);

        foreach ([$this->signature($body) => 200, 't=0,v1=invalid' => 401] as $signature => $status) {
            $this->serve($body, $signature);
            self::assertSame($status, $this->server->status);
            $headers = array_change_key_case($this->server->sent_headers);
            self::assertSame('private, no-store', $headers['cache-control'] ?? null);
            self::assertStringNotContainsString(self::DONOR_EMAIL, $this->server->sent_body);
        }
    }

    public function testListenerOutputCannotLeakIntoTheRestResponse(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'mail', static function (Event $event): WP_Error {
            echo $event->get('donor.email');
            ob_flush();
            return new WP_Error('mail_failed');
        });

        $body = $this->body('listener-output', ['donor' => ['email' => self::DONOR_EMAIL]]);
        ob_start();
        try {
            $this->serve($body, $this->signature($body));
            self::assertSame('', ob_get_contents(), 'Flushed listener output must not escape the REST server.');
        } finally {
            ob_end_clean();
        }
        self::assertSame(503, $this->server->status);
        self::assertStringNotContainsString(self::DONOR_EMAIL, $this->server->sent_body);
        self::assertSame('listener_incomplete', json_decode($this->server->sent_body, true, 512, JSON_THROW_ON_ERROR)['code']);
    }

    public function testDuplicateRegistrationsDoNotBreakInitOrRunAPartialSetOfListeners(): void
    {
        $calls = 0;
        $register = static function (Registry $registry) use (&$calls): void {
            $registry->listen('donation.completed', 'mail', static function () use (&$calls): void {
                ++$calls;
            });
        };
        add_action('fame_lahjoitukset_webhooks/register', $register, 10);
        add_action('fame_lahjoitukset_webhooks/register', $register, 11);
        $component = new Component(new Settings());
        $component->initialize();
        $component->registerRoute();

        $response = $this->deliver($this->body('duplicate-registration'));
        self::assertSame(503, $response->get_status());
        self::assertSame('listener_registration_failed', $response->get_data()['code']);
        self::assertSame(0, $calls);
        self::assertSame([], $this->store->recentEvents('test-org'));
    }

    public function testInvalidListenerNameShowsARegistrationErrorInAdmin(): void
    {
        $this->registry->listen('donation.completed', 'invalid name', static function (): void {});
        $this->registry->listen('donation.completed', 'site.valid', static function (): void {});
        self::assertSame([], $this->registry->registered());
        self::assertStringContainsString('Listener registration failed.', $this->renderAdmin());
    }

    public function testPluginRegistersAndRunsOnlyMatchingListenersDuringDelivery(): void
    {
        $received = [];
        add_action('fame_lahjoitukset_webhooks/register', static function (Registry $registry) use (&$received): void {
            $registry->listen('*', 'receipt', static function () use (&$received): void {
                $received[] = 'wildcard';
            });
            $registry->listen('donation.completed', 'receipt', static function (Event $event) use (&$received): void {
                $received[] = $event->get('donor.email');
            });
        });
        $component = (new Plugin())->get(Component::class);
        $component->initialize();
        $component->registerRoute();

        $response = $this->deliver($this->body('example', ['donor' => ['email' => self::DONOR_EMAIL]]));
        self::assertSame(200, $response->get_status());
        self::assertSame(['status' => 'processed'], $response->get_data());
        self::assertSame([self::DONOR_EMAIL], $received);
    }

    public function testCampaignRulesDistinguishNullFromMissingAndPreserveCase(): void
    {
        $this->receiver->register();
        $handled = [];
        $this->registry->listen('*', 'test.campaign', static function (Event $event) use (&$handled): void {
            $handled[] = $event->id();
        });
        $this->options[Config::CAMPAIGNS] = ["Keva\u{0308}t", 'Talviyö', "\u{FEFF}Kevät 2026\u{00A0}"];
        $this->options[Config::INCLUDE_UNCAMPAIGNED] = '1';
        // Each delivery has the same event type, including those with no campaign field.
        $cases = [
            'normalized-setting' => [['campaign' => 'Kevät'], 'processed'],
            'normalized-event' => [['campaign' => "Talviyo\u{0308}"], 'processed'],
            'pasted-setting' => [['campaign' => 'Kevät 2026'], 'processed'],
            'different-case' => [['campaign' => 'kevät'], 'ignored'],
            'other' => [['campaign' => 'kesä'], 'ignored'],
            'no-campaign' => [['campaign' => null], 'processed'],
            'unknown-campaign' => [[], 'ignored'],
        ];
        foreach ($cases as $id => [$data, $expected]) {
            $response = $this->deliver($this->body($id, $data));
            self::assertSame(200, $response->get_status());
            self::assertSame($expected, $response->get_data()['status'], $id);
        }

        $this->options[Config::CAMPAIGNS] = [];
        self::assertSame('ignored', $this->deliver($this->body('named', ['campaign' => 'Kevät']))->get_data()['status']);
        self::assertSame('processed', $this->deliver($this->body('only-null', ['campaign' => null]))->get_data()['status']);
        $this->options[Config::INCLUDE_UNCAMPAIGNED] = '0';
        self::assertSame('processed', $this->deliver($this->body('unrestricted', type: 'recurring_donation.cancelled'))->get_data()['status']);
        self::assertSame(['normalized-setting', 'normalized-event', 'pasted-setting', 'no-campaign', 'only-null', 'unrestricted'], $handled);
        self::assertEqualsCanonicalizing($handled, array_column($this->store->recentEvents('test-org'), 'event_id'));
    }

    public function testEventTypeSubscriptionsBelongToDashboardAndSecretsStayWriteOnly(): void
    {
        $this->registry->listen('recurring_donation.updated', 'updates', static function (): void {});
        $this->receiver->register();
        $response = $this->deliver($this->body('event-from-dashboard', type: 'recurring_donation.updated'));
        self::assertSame('processed', $response->get_data()['status']);

        $html = $this->renderAdmin();
        self::assertStringContainsString('event-from-dashboard', $html);
        self::assertStringContainsString(Config::CAMPAIGNS, $html);
        self::assertStringNotContainsString('name="fame_lahjoitukset_webhooks_event_types"', $html);
        self::assertStringNotContainsString(self::SECRET, $html);
    }

    public function testDisabledReceiverPurgesOnlyMetadataOlderThanTheRedeliveryWindow(): void
    {
        global $wpdb;
        $calls = 0;
        $this->registry->listen('*', 'mail', static function () use (&$calls): void {
            ++$calls;
        });
        $this->receiver->register();
        foreach (['retry-window' => 42, 'expired' => 73] as $id => $ageInHours) {
            self::assertSame(200, $this->deliver($this->body($id))->get_status());
            self::assertGreaterThan(0, $wpdb->update(
                $wpdb->prefix . 'fame_lahjoitukset_webhooks_receipts',
                ['received_at' => gmdate('Y-m-d H:i:s', time() - $ageInHours * HOUR_IN_SECONDS)],
                ['event_id' => $id],
            ));
        }

        $this->options[Config::ENABLED] = '0';
        $component = new Component(new Settings());
        $component->initialize();
        self::assertNotFalse(wp_next_scheduled(Store::CLEANUP_HOOK));
        do_action(Store::CLEANUP_HOOK);
        self::assertSame(['retry-window'], array_column($this->store->recentEvents('test-org'), 'event_id'));

        $this->options[Config::ENABLED] = '1';
        self::assertSame(['status' => 'duplicate'], $this->deliver($this->body('retry-window'))->get_data());
        self::assertSame(2, $calls);
    }

    public function testUninstallRemovesReceiptsSecretAndCleanupSchedule(): void
    {
        global $wpdb;
        $table = $wpdb->prefix . 'fame_lahjoitukset_webhooks_receipts';
        $this->registry->listen('*', 'mail', static function (): void {});
        $this->receiver->register();
        self::assertSame('processed', $this->deliver($this->body('uninstall'))->get_data()['status']);
        self::assertSame(1, $wpdb->insert($wpdb->options, [
            'option_name' => Config::SECRET,
            'option_value' => self::SECRET,
            'autoload' => 'off',
        ]));
        wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', Store::CLEANUP_HOOK);

        // The WordPress test framework rewrites DROP TABLE for temporary tables.
        remove_filter('query', [$this, '_drop_temporary_tables']);
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'fame-lahjoitukset/fame-lahjoitukset.php');
        }
        try {
            include dirname(__DIR__, 2) . '/uninstall.php';
            self::assertNull($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))));
            self::assertNull($wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Config::SECRET)));
            self::assertFalse(wp_next_scheduled(Store::CLEANUP_HOOK));
        } finally {
            $wpdb->delete($wpdb->options, ['option_name' => Config::SECRET]);
            self::commit_transaction();
        }
    }

    private function renderAdmin(): string
    {
        $admin = new Admin(new Config(new Settings()), $this->registry, $this->store);
        ob_start();
        try {
            $admin->render();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function serve(string $body, string $signature): void
    {
        $before = $_SERVER;
        $rawBody = $GLOBALS['HTTP_RAW_POST_DATA'] ?? null;
        try {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['CONTENT_TYPE'] = 'application/json';
            $_SERVER['HTTP_X_LAHJOITIN_SIGNATURE'] = $signature;
            $GLOBALS['HTTP_RAW_POST_DATA'] = $body;
            $this->server->sent_headers = [];
            $this->server->serve_request(self::ROUTE);
        } finally {
            $_SERVER = $before;
            if ($rawBody === null) {
                unset($GLOBALS['HTTP_RAW_POST_DATA']);
            } else {
                $GLOBALS['HTTP_RAW_POST_DATA'] = $rawBody;
            }
        }
    }
}
