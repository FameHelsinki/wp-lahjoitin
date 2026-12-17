<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Tests\Integration;

use Fame\WordPress\Lahjoitukset\Settings;
use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use Fame\WordPress\Lahjoitukset\Webhooks\Receiver;
use Fame\WordPress\Lahjoitukset\Webhooks\Registry;
use Fame\WordPress\Lahjoitukset\Webhooks\Store;
use Spy_REST_Server;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTestCase;

/** Provides an isolated webhook receiver and storage for WordPress integration tests. */
abstract class WebhookTestCase extends WP_UnitTestCase
{
    protected const ROUTE = '/fame-lahjoitukset/v1/webhooks/receive';
    protected const SECRET = 'whsec_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijk';
    protected const DONOR_EMAIL = 'donor@example.test';

    /** @var array<string, mixed> */
    protected array $options;

    private ?WP_REST_Server $previousServer;
    protected Spy_REST_Server $server;
    protected Receiver $receiver;
    protected Registry $registry;
    protected Store $store;

    public function set_up(): void
    {
        parent::set_up();

        $this->options = [
            'slug' => 'test-org',
            Config::ENABLED => '1',
            Config::SECRET => self::SECRET,
            Config::CAMPAIGNS => [],
            Config::INCLUDE_UNCAMPAIGNED => '0',
        ];

        $this->previousServer = $GLOBALS['wp_rest_server'] ?? null;
        $this->server = new Spy_REST_Server();
        $GLOBALS['wp_rest_server'] = $this->server;
        // The global plugin instance sees its default disabled setting; each
        // test registers a receiver with an isolated listener registry below.
        do_action('rest_api_init', $this->server);

        // Keep site settings isolated even when the schema setup commits.
        foreach (array_keys($this->options) as $option) {
            add_filter('pre_option_' . $option, fn () => $this->options[$option]);
        }

        $config = new Config(new Settings());
        $this->store = new Store();
        $this->registry = new Registry();
        $this->receiver = new Receiver($config, $this->registry, $this->store);

        // The second connection in the concurrent delivery test must see the receipt table.
        remove_filter('query', [$this, '_create_temporary_tables']);
        try {
            self::assertTrue($this->store->install());
        } finally {
            add_filter('query', [$this, '_create_temporary_tables']);
        }
    }

    public function tear_down(): void
    {
        global $wpdb;
        // The core test suite disables autocommit. Drop the real tables and
        // commit the accompanying schema-option deletion before core rolls back.
        $wpdb->query('ROLLBACK');
        $GLOBALS['wp_rest_server'] = $this->previousServer;
        remove_filter('query', [$this, '_drop_temporary_tables']);
        $this->store->drop();
        self::commit_transaction();
        parent::tear_down();
    }

    /** @param array<string, mixed> $data */
    protected function body(
        string $id,
        array $data = [],
        string $type = 'donation.completed',
        string $organization = 'test-org',
    ): string {
        return json_encode([
            'version' => 1,
            'id' => $id,
            'created_at' => gmdate(DATE_ATOM),
            'type' => $type,
            'organization' => ['slug' => $organization, 'id' => 'org-123'],
            'data' => (object) $data,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    }

    protected function signature(string $body): string
    {
        $timestamp = time();
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);
    }

    protected function deliver(string $body, ?string $signature = null): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', self::ROUTE);
        $request->set_body($body);
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('X-Lahjoitin-Signature', $signature ?? $this->signature($body));
        return $this->server->dispatch($request);
    }
}
