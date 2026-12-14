<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Tests\Integration;

use Fame\WordPress\Lahjoitukset\Plugin;
use Fame\WordPress\Lahjoitukset\Settings;
use Fame\WordPress\Lahjoitukset\Webhooks\Admin;
use Fame\WordPress\Lahjoitukset\Webhooks\Cli;
use Fame\WordPress\Lahjoitukset\Webhooks\Component;
use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use Fame\WordPress\Lahjoitukset\Webhooks\Event;
use Fame\WordPress\Lahjoitukset\Webhooks\PermanentFailure;
use Fame\WordPress\Lahjoitukset\Webhooks\Receiver;
use Fame\WordPress\Lahjoitukset\Webhooks\Registry;
use Fame\WordPress\Lahjoitukset\Webhooks\Runner;
use Fame\WordPress\Lahjoitukset\Webhooks\Store;
use Spy_REST_Server;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;
use WP_UnitTestCase;
use function Fame\WordPress\Lahjoitukset\Webhooks\is_webhook_request;

final class WebhooksTest extends WP_UnitTestCase
{
    private const ROUTE = '/fame-lahjoitukset/v1/webhooks/receive';
    private const SECRET = 'whsec_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijk';
    private const DONOR_EMAIL = 'donor@example.test';
    private const CLEANUP_WARNING = 'Some webhook event bodies are past their retention limit and still await cleanup.';

    /** @var array<string, mixed> */
    private array $options;

    private ?WP_REST_Server $previousServer;
    private Spy_REST_Server $server;
    private Receiver $receiver;
    private Registry $registry;
    private Runner $runner;
    private Store $store;

    public function set_up(): void
    {
        parent::set_up();

        $this->options = [
            'slug' => 'test-org',
            Config::ENABLED => '1',
            Config::SECRET => self::SECRET,
            Config::CAMPAIGNS => [],
            Config::INCLUDE_UNCAMPAIGNED => '0',
            Config::EVENT_TYPES => [],
            Config::LOG_DAYS => '90',
        ];

        $this->previousServer = $GLOBALS['wp_rest_server'] ?? null;
        $this->server = new Spy_REST_Server();
        $GLOBALS['wp_rest_server'] = $this->server;
        // The global plugin instance sees its default disabled setting; each
        // test registers a receiver with an isolated listener registry below.
        do_action('rest_api_init', $this->server);

        // The receiver commits its inbox transaction. Use option filters so
        // these test settings cannot be committed to the shared test database.
        foreach (array_keys($this->options) as $option) {
            add_filter('pre_option_' . $option, fn () => $this->options[$option]);
        }

        $config = new Config(new Settings());
        $this->store = new Store();
        $this->registry = new Registry();
        $this->runner = new Runner($config, $this->registry, $this->store, static function (): void {
        });
        $this->receiver = new Receiver($config, $this->registry, $this->store, $this->runner);

        // dbDelta needs introspectable tables, rather than the temporary
        // tables that the core test suite creates by default.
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
        if (Runner::schedulerReady()) {
            \ActionScheduler::store()->cancel_actions_by_group(Runner::GROUP);
        }
        remove_filter('query', [$this, '_drop_temporary_tables']);
        $this->store->drop();
        self::commit_transaction();
        parent::tear_down();
    }

    public function testDisabledReceiverDoesNotExposeRoute(): void
    {
        $this->options[Config::ENABLED] = '0';
        $this->receiver->register();

        self::assertArrayNotHasKey(self::ROUTE, $this->server->get_routes());
        self::assertSame(404, $this->deliver($this->body('disabled'))->get_status());
    }

    public function testAcknowledgementQueuesListenersRegisteredThroughThePlugin(): void
    {
        $this->loadScheduler();
        // Use the plugin registered below instead of the instance from bootstrap.
        remove_all_actions(Runner::RUN);
        remove_all_actions('rest_api_init');

        $ran = [];
        add_action('fame_lahjoitukset_webhooks/register', static function (Registry $registry) use (&$ran): void {
            $registry->listen('donation.completed', 'delivery.receipt', static function (Event $event) use (&$ran): void {
                $ran['delivery.receipt'][] = [$event->id(), $event->get('donor.email')];
            });
            $registry->listen('*', 'delivery.crm', static function (Event $event) use (&$ran): void {
                $ran['delivery.crm'][] = [$event->id(), $event->get('donor.email')];
            });
        });
        $component = (new Plugin())->get(Component::class);
        self::assertInstanceOf(Component::class, $component);
        // Run webhook initialization without registering the site's blocks again.
        $component->initialize();
        do_action('rest_api_init', $this->server);

        $body = $this->body('signed-event', ['campaign' => 'Kevät 2026', 'donor' => ['email' => self::DONOR_EMAIL]]);
        $response = $this->deliver($body);

        self::assertSame(202, $response->get_status());
        self::assertSame(['status' => 'queued'], $response->get_data());
        self::assertSame([], $ran);
        $events = $this->store->recentEvents();
        self::assertCount(1, $events);
        self::assertStringNotContainsString(self::DONOR_EMAIL, json_encode($events, JSON_THROW_ON_ERROR));
        self::assertEqualsCanonicalizing(
            ['delivery.receipt', 'delivery.crm'],
            array_column($this->store->dueJobs($events[0]['id']), 'listener'),
        );
        $actionQuery = [
            'hook' => Runner::RUN,
            'group' => Runner::GROUP,
            'status' => \ActionScheduler_Store::STATUS_PENDING,
        ];
        $actionIds = as_get_scheduled_actions($actionQuery, 'ids');
        self::assertCount(2, $actionIds);

        $payloadQueries = 0;
        $errorsBefore = $GLOBALS['EZSQL_ERROR'] ?? [];
        $observeQueries = static function (string $sql) use (&$payloadQueries): string {
            if (str_contains($sql, self::DONOR_EMAIL)) {
                ++$payloadQueries;
            }
            return $sql;
        };
        add_filter('query', $observeQueries);
        try {
            $duplicate = $this->deliver($body);
        } finally {
            remove_filter('query', $observeQueries);
        }
        self::assertSame(200, $duplicate->get_status());
        self::assertSame(['status' => 'duplicate'], $duplicate->get_data());
        self::assertSame(0, $payloadQueries);
        self::assertSame($errorsBefore, $GLOBALS['EZSQL_ERROR'] ?? []);
        self::assertCount(1, $this->store->recentEvents());
        self::assertCount(2, $this->store->dueJobs($events[0]['id']));
        self::assertEqualsCanonicalizing($actionIds, as_get_scheduled_actions($actionQuery, 'ids'));
        self::assertSame([], $ran);

        foreach ($actionIds as $actionId) {
            \ActionScheduler::runner()->process_action($actionId);
        }
        // Keep the scheduler's completion writes when the test framework rolls back.
        self::commit_transaction();
        foreach ($actionIds as $actionId) {
            self::assertSame(\ActionScheduler_Store::STATUS_COMPLETE, \ActionScheduler::store()->get_status($actionId));
        }

        $received = [['signed-event', self::DONOR_EMAIL]];
        ksort($ran);
        self::assertSame(['delivery.crm' => $received, 'delivery.receipt' => $received], $ran);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
    }

    /**
     * @dataProvider databaseRouters
     * @param class-string<WebhooksTestDatabaseRouter> $routerClass
     */
    public function testDatabaseDropInRoutesTransactionsAwayFromTheReader(string $dropIn, string $routerClass): void
    {
        global $wpdb;
        if (!class_exists($dropIn, false)) {
            class_alias($routerClass, $dropIn);
        }
        self::assertTrue(is_a($dropIn, $routerClass, true));
        self::commit_transaction();

        $router = new $routerClass(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $router->set_prefix($wpdb->prefix);
        $reader = $router->__get('dbh');
        $writer = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        try {
            self::assertNotFalse($router->query('SET SESSION TRANSACTION READ ONLY'));
            $connection = $writer->__get('dbh');
            self::assertInstanceOf(\mysqli::class, $connection);
            $router->writer = $connection;

            $store = new Store($router);
            self::assertTrue($store->databaseReady());
            self::assertSame($reader, $router->__get('dbh'));
            $router->writeTables = [];
            $config = new Config(new Settings());
            $this->registry->listen('*', 'crm.sync', static function (): void {});
            $receiver = new Receiver($config, $this->registry, $store, new Runner($config, $this->registry, $store));
            $receiver->register();

            $response = $this->deliver($this->body('routed-database-writer'));

            self::assertSame(202, $response->get_status());
            self::assertSame($reader, $router->__get('dbh'));
            $events = $this->store->recentEvents();
            self::assertSame(['routed-database-writer'], array_column($events, 'event_id'));
            self::assertSame(['crm.sync'], array_column($this->store->dueJobs($events[0]['id']), 'listener'));
            self::assertSame(
                [
                    $wpdb->prefix . 'fame_lahjoitukset_webhooks_events',
                    $wpdb->prefix . 'fame_lahjoitukset_webhooks_jobs',
                    $wpdb->prefix . 'fame_lahjoitukset_webhooks_notices',
                ],
                $router->writeTables,
            );
        } finally {
            $router->__set('dbh', $reader);
            $router->close();
            $writer->close();
        }
    }

    /** @return array<string, array{string, class-string<WebhooksTestDatabaseRouter>}> */
    public static function databaseRouters(): array
    {
        return [
            'HyperDB' => ['HyperDB', WebhooksTestDatabaseRouter::class],
            'LudicrousDB' => ['LudicrousDB', WebhooksTestLudicrousDatabaseRouter::class],
        ];
    }

    public function testUnavailableNativeDatabaseHandleReturns503AndDisplaysAdminWarning(): void
    {
        global $wpdb;
        self::commit_transaction();
        $client = new class (DB_USER, DB_PASSWORD, DB_NAME, DB_HOST) extends \wpdb {
            public function __get($name)
            {
                return $name === 'dbh' ? null : parent::__get($name);
            }
        };
        $client->set_prefix($wpdb->prefix);
        try {
            $store = new Store($client);
            $config = new Config(new Settings());
            $runner = new Runner($config, $this->registry, $store);
            $receiver = new Receiver($config, $this->registry, $store, $runner);
            $receiver->register();

            $response = $this->deliver($this->body('unavailable-database-writer'));

            self::assertSame(503, $response->get_status());
            self::assertSame('storage_failed', $response->get_data()['code']);
            self::assertSame([], $this->store->recentEvents());
            $admin = new Admin($config, $this->registry, $store, $runner);
            ob_start();
            try {
                $admin->render();
                self::assertStringContainsString(
                    'Webhook storage could not open a writable MySQL or MariaDB connection',
                    (string) ob_get_contents(),
                );
            } finally {
                ob_end_clean();
            }
        } finally {
            $client->close();
        }
    }

    public function testLostConnectionBeforeCommitIsNotAcknowledged(): void
    {
        global $wpdb;
        self::commit_transaction();

        // Use a dedicated test connection so core's test connection stays alive.
        $client = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $client->set_prefix($wpdb->prefix);
        $connectionId = (int) $client->get_var('SELECT CONNECTION_ID()');
        self::assertGreaterThan(0, $connectionId);

        $store = new Store($client);
        $config = new Config(new Settings());
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        $receiver = new Receiver($config, $this->registry, $store, new Runner($config, $this->registry, $store));
        $receiver->register();

        $disconnected = false;
        $cutConnection = static function (string $sql) use ($wpdb, $connectionId, &$disconnected): string {
            if ($sql === 'COMMIT' && !$disconnected) {
                $disconnected = true;
                self::assertNotFalse($wpdb->query($wpdb->prepare('KILL CONNECTION %d', $connectionId)));
            }
            return $sql;
        };
        $body = $this->body('commit-connection-lost');
        add_filter('query', $cutConnection);
        try {
            $response = $this->deliver($body);
        } finally {
            remove_filter('query', $cutConnection);
            $client->close();
        }

        self::assertTrue($disconnected);
        self::assertSame(503, $response->get_status());
        self::assertSame('storage_failed', $response->get_data()['code']);
        self::assertSame([], $this->store->recentEvents());
        self::assertSame([], $this->store->dueJobs());
    }

    public function testCommittedDeliveryWithLostReplyIsDeduplicatedAndRepaired(): void
    {
        global $wpdb;
        $this->loadScheduler();
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        self::commit_transaction();

        $client = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $client->set_prefix($wpdb->prefix);
        $connectionId = (int) $client->get_var('SELECT CONNECTION_ID()');
        self::assertGreaterThan(0, $connectionId);

        $store = new Store($client);
        $config = new Config(new Settings());
        $receiver = new Receiver($config, $this->registry, $store, new Runner($config, $this->registry, $store));
        $receiver->register();

        $committed = false;
        $loseReply = static function (string $sql) use ($client, $wpdb, $connectionId, &$committed): string {
            if ($sql === 'COMMIT' && !$committed) {
                // Commit on the original connection before losing its acknowledgement.
                $connection = $client->__get('dbh');
                self::assertInstanceOf(\mysqli::class, $connection);
                self::assertTrue($connection->commit());
                $committed = true;
                self::assertNotFalse($wpdb->query($wpdb->prepare('KILL CONNECTION %d', $connectionId)));
            }
            return $sql;
        };
        $body = $this->body('commit-reply-lost');
        add_filter('query', $loseReply);
        try {
            $response = $this->deliver($body);
        } finally {
            remove_filter('query', $loseReply);
            $client->close();
        }

        self::assertTrue($committed);
        self::assertSame(503, $response->get_status());
        self::assertSame('storage_failed', $response->get_data()['code']);
        $events = $this->store->recentEvents();
        self::assertCount(1, $events);
        $rowId = $events[0]['id'];
        $args = [$rowId, 'crm.sync'];
        self::assertFalse(as_has_scheduled_action(Runner::RUN, $args, Runner::GROUP));

        $this->server = new Spy_REST_Server();
        $GLOBALS['wp_rest_server'] = $this->server;
        $this->receiver->register();
        $duplicate = $this->deliver($body);
        self::assertSame(200, $duplicate->get_status());
        self::assertSame(['status' => 'duplicate'], $duplicate->get_data());
        self::assertSame(['crm.sync'], array_column($this->store->dueJobs($rowId), 'listener'));
        self::assertFalse(as_has_scheduled_action(Runner::RUN, $args, Runner::GROUP));

        $this->runner->repair();

        self::assertTrue(as_has_scheduled_action(Runner::RUN, $args, Runner::GROUP));
    }

    public function testFailedInitialPayloadWriteKeepsDonorDataOutOfSqlDiagnostics(): void
    {
        global $wpdb;
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});

        $trigger = $wpdb->prefix . 'lhj_test_reject_payload_write';
        self::assertNotFalse($wpdb->query($wpdb->prepare(
            "CREATE TRIGGER %i BEFORE UPDATE ON %i FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Test payload write failure'",
            $trigger,
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_events',
        )));

        $errorsBefore = $GLOBALS['EZSQL_ERROR'] ?? [];
        $donorInQuery = false;
        $observeQueries = static function (string $sql) use (&$donorInQuery): string {
            $donorInQuery = $donorInQuery || str_contains($sql, self::DONOR_EMAIL);
            return $sql;
        };
        add_filter('query', $observeQueries);
        try {
            $response = $this->deliver($this->body('body-write-fails', ['donor' => ['email' => self::DONOR_EMAIL]]));
            $newErrors = array_slice($GLOBALS['EZSQL_ERROR'] ?? [], count($errorsBefore));
        } finally {
            remove_filter('query', $observeQueries);
            $GLOBALS['EZSQL_ERROR'] = $errorsBefore;
            $wpdb->query($wpdb->prepare('DROP TRIGGER IF EXISTS %i', $trigger));
        }

        self::assertSame(503, $response->get_status());
        self::assertSame('storage_failed', $response->get_data()['code']);
        self::assertFalse($donorInQuery);
        self::assertStringNotContainsString(self::DONOR_EMAIL, json_encode($newErrors, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->store->recentEvents());
        self::assertSame([], $this->store->dueJobs());
    }

    public function testWaitingEventCanBeQueuedAfterItsListenersAreRegistered(): void
    {
        $this->receiver->register();
        $body = $this->body('waiting', ['donor' => ['email' => self::DONOR_EMAIL]]);
        $response = $this->deliver($body);

        self::assertSame(202, $response->get_status());
        self::assertSame(['status' => 'waiting_listener'], $response->get_data());
        $events = $this->store->recentEvents('waiting_listener');
        self::assertCount(1, $events);
        $rowId = $events[0]['id'];
        self::assertTrue($events[0]['payload_available']);
        self::assertFalse($this->runner->retry('waiting'));
        self::assertSame([], $this->store->dueJobs($rowId));
        self::assertSame(['status' => 'duplicate'], $this->deliver($body)->get_data());

        $seen = [];
        $this->registry->listen('*', 'crm.first', static function (Event $event) use (&$seen): void {
            $seen[] = $event->get('donor.email');
        });
        $this->registry->listen('*', 'crm.second', static function (): void {});

        $this->withQueryFailure(
            static fn (string $sql): bool => str_starts_with($sql, 'INSERT')
                && str_contains($sql, 'fame_lahjoitukset_webhooks_jobs') && str_contains($sql, 'crm.second'),
            fn (): bool => $this->runner->retry('waiting'),
        );
        self::assertSame([], $this->store->dueJobs($rowId));
        self::assertCount(1, $this->store->recentEvents('waiting_listener'));

        self::assertTrue($this->runner->retry('waiting'));
        self::assertSame(['crm.first', 'crm.second'], array_column($this->store->dueJobs($rowId), 'listener'));
        self::assertFalse($this->runner->retry('waiting'));
        $this->runner->run($rowId, 'crm.first');
        $this->runner->run($rowId, 'crm.second');

        self::assertSame([self::DONOR_EMAIL], $seen);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
    }

    public function testExpiredWaitingPayloadCannotBeQueuedAndIsClearedByCleanup(): void
    {
        $this->receiver->register();
        $body = $this->body('waiting-expired', ['donor' => ['email' => self::DONOR_EMAIL]]);
        self::assertSame(202, $this->deliver($body)->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $this->setOldReceiptTime($rowId);

        $this->registry->listen('*', 'crm.sync', static function (): void {});
        self::assertSame($body, $this->storedPayload($rowId));
        self::assertFalse($this->runner->retry('waiting-expired'));
        self::assertSame([], $this->store->dueJobs($rowId));

        $this->runner->cleanup();
        self::assertNull($this->storedPayload($rowId));
        self::assertSame(['waiting-expired'], array_column($this->store->recentEvents(), 'event_id'));
    }

    public function testLastSuccessfulListenerClearsPayloadAndLateRedeliveryIsDeduplicated(): void
    {
        $this->options[Config::LOG_DAYS] = '1';
        self::assertSame(3, (new Config(new Settings()))->logDays());
        $this->receiver->register();
        $received = [];
        foreach (['receipt', 'crm.sync'] as $name) {
            $this->registry->listen('*', $name, static function (Event $event) use ($name, &$received): void {
                $received[] = [$name, $event->get('donor.email')];
            });
        }

        $body = $this->body('clear-on-success', ['donor' => ['email' => self::DONOR_EMAIL]]);
        self::assertSame(202, $this->deliver($body)->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];

        $this->runner->run($rowId, 'receipt');
        self::assertSame($body, $this->storedPayload($rowId));
        $this->runner->run($rowId, 'crm.sync');

        self::assertNull($this->storedPayload($rowId));
        $event = $this->store->recentEvents()[0];
        self::assertSame('clear-on-success', $event['event_id']);
        self::assertSame('done', $event['status']);
        self::assertFalse($event['payload_available']);

        $this->setOldReceiptTime($rowId, 41 * HOUR_IN_SECONDS + 30 * MINUTE_IN_SECONDS);
        $this->runner->cleanup();

        $response = $this->deliver($body);
        self::assertSame(200, $response->get_status());
        self::assertSame(['status' => 'duplicate'], $response->get_data());
        self::assertSame([$rowId], array_column($this->store->recentEvents(), 'id'));
        self::assertNull($this->storedPayload($rowId));
        self::assertSame([], $this->store->dueJobs($rowId));
        $this->runner->run($rowId, 'receipt');
        $this->runner->run($rowId, 'crm.sync');
        self::assertSame([['receipt', self::DONOR_EMAIL], ['crm.sync', self::DONOR_EMAIL]], $received);
    }

    public function testOldPayloadCannotBeUsedByWorkersOrManualRetryBeforeCleanup(): void
    {
        $this->receiver->register();
        $runs = [];
        $this->registry->listen('*', 'crm.sync', static function (Event $event) use (&$runs): void {
            $runs[] = $event->id();
            if ($event->id() === 'old-failed') {
                throw new PermanentFailure();
            }
        });

        $queued = $this->body('old-queued', ['donor' => ['email' => self::DONOR_EMAIL]]);
        $failed = $this->body('old-failed', ['donor' => ['email' => self::DONOR_EMAIL]]);
        self::assertSame(202, $this->deliver($queued)->get_status());
        self::assertSame(202, $this->deliver($failed)->get_status());
        $rowIds = array_column($this->store->recentEvents(), 'id', 'event_id');
        $this->runner->run($rowIds['old-failed'], 'crm.sync');
        $this->setOldReceiptTime($rowIds['old-queued']);
        $this->setOldReceiptTime($rowIds['old-failed']);
        self::assertSame($queued, $this->storedPayload($rowIds['old-queued']));
        self::assertSame($failed, $this->storedPayload($rowIds['old-failed']));

        foreach ($this->store->recentEvents() as $event) {
            self::assertFalse($event['payload_available']);
        }
        self::assertSame([], $this->store->dueJobs($rowIds['old-queued']));
        self::assertFalse($this->runner->retry('old-failed'));
        $this->runner->run($rowIds['old-queued'], 'crm.sync');
        self::assertSame(['old-failed'], $runs);
    }

    public function testDisabledReceiverStillClearsExpiredAndPreviouslyCompletedPayloads(): void
    {
        global $wpdb;
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (Event $event): void {
            if ($event->id() === 'cleanup-failed') {
                throw new PermanentFailure();
            }
        });

        $bodies = [];
        foreach (['cleanup-queued', 'cleanup-failed', 'cleanup-done', 'cleanup-fresh'] as $id) {
            $bodies[$id] = $this->body($id, ['donor' => ['email' => self::DONOR_EMAIL]]);
            self::assertSame(202, $this->deliver($bodies[$id])->get_status());
        }
        $rowIds = array_column($this->store->recentEvents(), 'id', 'event_id');
        $this->runner->run($rowIds['cleanup-failed'], 'crm.sync');
        $this->runner->run($rowIds['cleanup-done'], 'crm.sync');
        $this->setOldReceiptTime($rowIds['cleanup-queued']);
        $this->setOldReceiptTime($rowIds['cleanup-failed']);

        // Simulate a completed event that still has its body from an earlier version.
        self::assertSame(1, $wpdb->update(
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_events',
            ['payload' => $bodies['cleanup-done']],
            ['id' => $rowIds['cleanup-done']],
        ));
        self::commit_transaction();
        $this->options[Config::ENABLED] = '0';
        $this->runner->cleanup();

        foreach (['cleanup-queued', 'cleanup-failed', 'cleanup-done'] as $id) {
            self::assertNull($this->storedPayload($rowIds[$id]));
        }
        self::assertSame($bodies['cleanup-fresh'], $this->storedPayload($rowIds['cleanup-fresh']));
        self::assertEqualsCanonicalizing(array_keys($bodies), array_column($this->store->recentEvents(), 'event_id'));
    }

    public function testDisabledReceiverStillSchedulesCleanupForExistingStorage(): void
    {
        $this->options[Config::ENABLED] = '0';
        $this->loadScheduler();
        \ActionScheduler::store()->cancel_actions_by_group(Runner::GROUP);
        $component = new Component(new Settings());

        $component->initialize();

        self::assertTrue(as_has_scheduled_action(Runner::CLEANUP, [], Runner::GROUP));
        self::assertFalse(as_has_scheduled_action(Runner::REPAIR, [], Runner::GROUP));
    }

    public function testLogCleanupFailureIsLoggedWithoutBlockingPayloadExpiry(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        self::assertSame(202, $this->deliver($this->body('cleanup-log-failure', [
            'donor' => ['email' => self::DONOR_EMAIL],
        ]))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $this->setOldReceiptTime($rowId);
        $this->options[Config::LOG_DAYS] = (string) Config::MIN_LOG_DAYS;

        $logFile = tempnam(sys_get_temp_dir(), 'lahjoitin-cleanup-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        try {
            self::assertNotFalse(ini_set('error_log', $logFile));
            $this->withQueryFailure(
                static fn (string $sql): bool => str_starts_with($sql, 'DELETE events, jobs'),
                fn () => $this->runner->cleanup(),
            );
            $log = file_get_contents($logFile);
            self::assertIsString($log);
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($logFile);
        }

        self::assertSame(1, substr_count($log, 'Lahjoitin Webhooks: log_cleanup_failed'));
        self::assertStringNotContainsString('payload_expiry_failed', $log);
        self::assertNull($this->storedPayload($rowId));
        self::assertSame(['cleanup-log-failure'], array_column($this->store->recentEvents(), 'event_id'));

        $this->runner->cleanup();
        self::assertSame([], $this->store->recentEvents());
    }

    /** @return array<string, array{string, int}> */
    public static function uninstallSchedulerFailures(): array
    {
        return [
            'temporary group lookup failure' => ['list', 0],
            'temporary action lookup failure' => ['read', 0],
            'temporary action deletion failure' => ['delete', 0],
            'persistent group lookup failure leaves both actions' => ['list', 2],
            'one undeletable action leaves only that action' => ['delete', 1],
        ];
    }

    /** @dataProvider uninstallSchedulerFailures */
    public function testUninstallRecoversOrReportsRemainingActions(string $operation, int $remainingCount): void
    {
        global $wpdb;
        $this->loadScheduler();
        // Other tests leave cancelled actions in the group. Start with this test's actions only.
        $this->deleteScheduledWebhookActions();
        $logFile = tempnam(sys_get_temp_dir(), 'lahjoitin-uninstall-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        $previousSuppression = $wpdb->suppress_errors();
        try {
            self::assertNotFalse(ini_set('error_log', $logFile));
            self::assertSame(1, $wpdb->insert($wpdb->options, [
                'option_name' => Config::SECRET,
                'option_value' => self::SECRET,
                'autoload' => 'off',
            ]));
            $first = as_schedule_single_action(time() + HOUR_IN_SECONDS, Runner::RECORD, [1, 'crm.sync', 'first'], Runner::GROUP);
            $second = as_schedule_single_action(time() + 2 * HOUR_IN_SECONDS, Runner::RECORD, [2, 'crm.sync', 'second'], Runner::GROUP);
            self::assertGreaterThan(0, $first);
            self::assertGreaterThan(0, $second);
            if ($remainingCount === 1) {
                // A stuck action at the front must not hide the next page of this group.
                for ($i = 2; $i <= 100; ++$i) {
                    as_schedule_single_action(time() + HOUR_IN_SECONDS, Runner::RECORD, [$i, 'crm.sync', 'page'], Runner::GROUP);
                }
                self::assertCount(101, as_get_scheduled_actions(['group' => Runner::GROUP, 'per_page' => -1], 'ids'));
            }

            // Uninstall drops the real tables, not the core suite's temporary ones.
            remove_filter('query', [$this, '_drop_temporary_tables']);
            if (!defined('WP_UNINSTALL_PLUGIN')) {
                define('WP_UNINSTALL_PLUGIN', 'fame-lahjoitukset/fame-lahjoitukset.php');
            }
            $actionsTable = $wpdb->prefix . 'actionscheduler_actions';
            $matches = match ($operation) {
                'list' => static fn (string $sql): bool => str_starts_with($sql, 'SELECT a.action_id FROM ' . $actionsTable . ' ')
                    && str_contains($sql, Runner::GROUP),
                'read' => static fn (string $sql): bool => str_starts_with($sql, 'SELECT a.*, g.slug')
                    && str_ends_with($sql, 'WHERE a.action_id=' . $first),
                'delete' => static fn (string $sql): bool => str_starts_with($sql, 'DELETE FROM `' . $actionsTable . '`')
                    && preg_match('/`action_id` = ' . $first . '\b/', $sql) === 1,
            };
            // A finite fault budget also prevents an unbounded retry regression from hanging the suite.
            $this->withQueryFailure(
                $matches,
                static function (): void {
                    include dirname(__DIR__, 2) . '/uninstall.php';
                },
                $remainingCount === 0 ? 1 : 10,
            );

            $log = file_get_contents($logFile);
            self::assertIsString($log);
            self::assertSame($remainingCount === 0 ? 0 : 1, substr_count($log, 'Lahjoitin Webhooks: scheduled_action_delete_failed'));
            self::assertFalse($this->store->hasStorage());
            self::assertNull($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->prefix . 'fame_lahjoitukset_webhooks_events')));
            self::assertNull($wpdb->get_var($wpdb->prepare(
                'SELECT option_value FROM %i WHERE option_name = %s',
                $wpdb->options,
                Config::SECRET,
            )));
            self::assertEqualsCanonicalizing(
                array_slice([$first, $second], 0, $remainingCount),
                array_map('intval', as_get_scheduled_actions(['group' => Runner::GROUP, 'per_page' => -1], 'ids')),
            );
        } finally {
            $wpdb->suppress_errors($previousSuppression);
            ini_set('error_log', (string) $previousLog);
            unlink($logFile);
            // Dropping the tables committed the setup. Commit its removal too,
            // before tear_down() rolls back the open transaction.
            $wpdb->delete($wpdb->options, ['option_name' => Config::SECRET]);
            $this->deleteScheduledWebhookActions();
        }
    }

    public function testRestExceptionMatchesOnlyTheWebhookPostRoute(): void
    {
        self::assertTrue(is_webhook_request(new WP_REST_Request('POST', self::ROUTE)));
        self::assertTrue(is_webhook_request(new WP_REST_Request('POST', strtoupper(self::ROUTE) . '/')));
        self::assertFalse(is_webhook_request(new WP_REST_Request('GET', self::ROUTE)));
        self::assertFalse(is_webhook_request(new WP_REST_Request('POST', '/fame-lahjoitukset/v1/providers')));
        self::assertFalse(is_webhook_request(new WP_REST_Request('POST', self::ROUTE . '/extra')));
    }

    public function testRestExceptionChecksTheActualHttpMethodBeforeDispatch(): void
    {
        global $wp;
        $previousQueryVars = $wp->query_vars;
        $previousServer = $_SERVER;
        $previousGet = $_GET;
        try {
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $wp->query_vars['rest_route'] = strtoupper(self::ROUTE) . '/';
            self::assertTrue(is_webhook_request());

            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_GET['_method'] = 'POST';
            $_SERVER['HTTP_X_HTTP_METHOD_OVERRIDE'] = 'POST';
            self::assertFalse(is_webhook_request());

            $_SERVER['REQUEST_METHOD'] = 'POST';
            $wp->query_vars['rest_route'] = '/fame-lahjoitukset/v1/providers';
            self::assertFalse(is_webhook_request());
        } finally {
            $wp->query_vars = $previousQueryVars;
            $_SERVER = $previousServer;
            $_GET = $previousGet;
        }
    }

    public function testRejectsWrongSignatureTimestampOrganizationAndEnvelope(): void
    {
        $this->receiver->register();
        $body = $this->body('rejected-event');

        self::assertSame(404, $this->server->dispatch(new WP_REST_Request('GET', self::ROUTE))->get_status());
        self::assertSame(401, $this->deliver($body . "\n", $this->signature($body))->get_status());
        self::assertSame(401, $this->deliver($body, $this->signature($body, time() - 600))->get_status());
        self::assertSame(401, $this->deliver($body, $this->signature($body, time() + 600))->get_status());
        self::assertSame(401, $this->deliver('{bad-json}', '')->get_status());
        self::assertSame(413, $this->deliver(str_repeat('x', 65537))->get_status());
        self::assertSame(400, $this->deliver('{bad-json}')->get_status());
        self::assertSame(400, $this->deliver('{"version":1,"id":"array-data","type":"donation.completed","organization":{"slug":"test-org"},"data":[]}')->get_status());
        self::assertSame(409, $this->deliver($this->body('other-org', organization: 'other-org'))->get_status());

        $this->options[Config::SECRET] = 'invalid-secret';
        self::assertSame(503, $this->deliver($body)->get_status());
        self::assertSame([], $this->store->recentEvents());
    }

    public function testServedSuccessAndErrorResponsesForTheRouteAreNotCacheable(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'receipt', static function (): void {});
        $body = $this->body('no-store', ['donor' => ['email' => self::DONOR_EMAIL]]);

        foreach ([$this->signature($body) => 202, 't=0,v1=invalid' => 401] as $signature => $status) {
            $this->serve($body, $signature);
            self::assertSame($status, $this->server->status);
            $headers = array_change_key_case($this->server->sent_headers);
            self::assertSame('private, no-store', $headers['cache-control'] ?? null);
            self::assertStringNotContainsString(self::DONOR_EMAIL, $this->server->sent_body);
        }
    }

    public function testCampaignFilteringUsesExactTagsAndExplicitNull(): void
    {
        global $wpdb;
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});

        // Names are set in WordPress. The webhook needs no campaign lookup.
        $this->options[Config::CAMPAIGNS] = ['Spring-2026'];
        $cases = [
            ['named', ['campaign' => 'Spring-2026'], 202],
            ['wrong-case', ['campaign' => 'spring-2026'], 200],
            ['different', ['campaign' => 'Summer-2026'], 200],
            ['null', ['campaign' => null], 200],
            ['missing', [], 200],
        ];
        foreach ($cases as [$id, $data, $expected]) {
            $response = $this->deliver($this->body($id, $data + ['donor' => ['email' => self::DONOR_EMAIL]]));
            self::assertSame($expected, $response->get_status(), $id);
            self::assertSame($expected === 202 ? 'queued' : 'ignored', $response->get_data()['status'], $id);
        }

        $this->options[Config::INCLUDE_UNCAMPAIGNED] = '1';
        self::assertSame(202, $this->deliver($this->body('combined-name', ['campaign' => 'Spring-2026']))->get_status());
        self::assertSame(202, $this->deliver($this->body('combined-null', ['campaign' => null]))->get_status());
        self::assertSame(200, $this->deliver($this->body('combined-missing', type: 'recurring_donation.updated'))->get_status());

        $this->options[Config::CAMPAIGNS] = [];
        self::assertSame(200, $this->deliver($this->body('null-only-named', ['campaign' => 'Spring-2026']))->get_status());
        self::assertSame(202, $this->deliver($this->body('null-only-null', ['campaign' => null]))->get_status());
        self::assertSame(200, $this->deliver($this->body('null-only-missing', type: 'recurring_donation.cancelled'))->get_status());

        $this->options[Config::INCLUDE_UNCAMPAIGNED] = '0';
        self::assertSame(202, $this->deliver($this->body('all-missing', type: 'recurring_donation.cancelled'))->get_status());

        $this->options[Config::EVENT_TYPES] = ['donation.completed'];
        self::assertSame(200, $this->deliver($this->body('excluded-type', type: 'recurring_donation.cancelled'))->get_status());

        $events = $this->store->recentEvents();
        self::assertEqualsCanonicalizing(
            ['named', 'combined-name', 'combined-null', 'null-only-null', 'all-missing'],
            array_column($events, 'event_id'),
        );
        self::assertEqualsCanonicalizing(
            array_column($events, 'id'),
            array_map('intval', $wpdb->get_col($wpdb->prepare(
                'SELECT event_row_id FROM %i',
                $wpdb->prefix . 'fame_lahjoitukset_webhooks_jobs',
            ))),
        );
    }

    public function testCampaignFilteringNormalizesBothSidesWithoutFoldingCase(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});

        $this->options[Config::CAMPAIGNS] = ['Kevät 2026'];
        $nfd = $this->body('nfd-payload', ['campaign' => "Keva\u{0308}t 2026"]);
        self::assertSame(202, $this->deliver($nfd)->get_status());

        $this->options[Config::CAMPAIGNS] = ["Keva\u{0308}t 2026"];
        $nfc = $this->body('nfc-payload', ['campaign' => 'Kevät 2026']);
        self::assertSame(202, $this->deliver($nfc)->get_status());
        $differentCase = $this->body('case-variant', ['campaign' => 'kevät 2026']);
        self::assertSame(['status' => 'ignored'], $this->deliver($differentCase)->get_data());
    }

    public function testOnlyFailedListenerIsRetried(): void
    {
        $this->receiver->register();
        $receivedEmails = [];
        $failedRuns = 0;
        $fail = true;
        $notifications = [];
        $this->captureFailureNotifications($notifications);
        $this->registry->listen('*', 'receipt', static function (Event $event) use (&$receivedEmails): void {
            $receivedEmails[] = $event->get('donor.email');
        });
        $this->registry->listen('*', 'crm.sync', static function () use (&$failedRuns, &$fail): void {
            ++$failedRuns;
            if ($fail) {
                throw new PermanentFailure('CRM error for ' . self::DONOR_EMAIL);
            }
        });

        $response = $this->deliver($this->body('manual-retry', ['donor' => ['email' => self::DONOR_EMAIL]]));
        self::assertSame(202, $response->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $this->runner->run($rowId, 'receipt');
        $this->runner->run($rowId, 'crm.sync');

        self::assertSame([['manual-retry', 'donation.completed', 'crm.sync', 'permanent_failure']], $notifications);
        $failed = $this->store->recentEvents('failed');
        self::assertCount(1, $failed);
        self::assertStringNotContainsString(self::DONOR_EMAIL, json_encode($failed, JSON_THROW_ON_ERROR));
        self::assertSame([], $this->store->dueJobs($rowId));
        $fail = false;
        self::assertTrue($this->runner->retry('manual-retry'));
        self::assertSame(['crm.sync'], array_column($this->store->dueJobs($rowId), 'listener'));

        $this->runner->run($rowId, 'receipt'); // A stale scheduler action may still fire.
        $this->runner->run($rowId, 'crm.sync');

        self::assertSame([self::DONOR_EMAIL], $receivedEmails);
        self::assertSame(2, $failedRuns);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
        self::assertFalse($this->runner->retry('manual-retry'));
    }

    public function testTransientFailuresBackOffAndEventuallyFail(): void
    {
        global $wpdb;
        $this->receiver->register();
        $delays = [30, 75];
        add_filter('fame_lahjoitukset_webhooks/retry_delays', static fn (): array => $delays);
        $runs = 0;
        $notifications = [];
        $this->captureFailureNotifications($notifications);
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): WP_Error {
            ++$runs;
            return new WP_Error('temporary', 'CRM error for ' . self::DONOR_EMAIL);
        });

        $eventId = 'transient-failure';
        self::assertSame(202, $this->deliver($this->body($eventId))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $jobsTable = $wpdb->prefix . 'fame_lahjoitukset_webhooks_jobs';
        foreach ($delays as $attempt => $delay) {
            $startedAt = time();
            self::assertSame('listener_error', $this->runner->run($rowId, 'crm.sync'));
            $finishedAt = time();
            self::assertSame('queued', $this->store->recentEvents()[0]['status']);
            self::assertSame([], $notifications);
            $availableAt = $wpdb->get_var($wpdb->prepare(
                'SELECT available_at FROM %i WHERE event_row_id = %d AND listener = %s',
                $jobsTable,
                $rowId,
                'crm.sync',
            ));
            self::assertIsString($availableAt);
            self::assertGreaterThanOrEqual(gmdate('Y-m-d H:i:s', $startedAt + $delay), $availableAt);
            self::assertLessThanOrEqual(gmdate('Y-m-d H:i:s', $finishedAt + $delay), $availableAt);
            self::assertSame([], $this->store->dueJobs($rowId));
            self::assertNull($this->runner->run($rowId, 'crm.sync'));
            self::assertSame($attempt + 1, $runs);

            self::assertSame(1, $wpdb->update(
                $jobsTable,
                ['available_at' => gmdate('Y-m-d H:i:s', time() - MINUTE_IN_SECONDS)],
                ['event_row_id' => $rowId, 'listener' => 'crm.sync'],
            ));
            self::commit_transaction();
            self::assertSame(['crm.sync'], array_column($this->store->dueJobs($rowId), 'listener'));
        }

        self::assertSame('listener_error', $this->runner->run($rowId, 'crm.sync'));
        self::assertSame('failed', $this->store->recentEvents()[0]['status']);
        self::assertSame([], $this->store->dueJobs($rowId));
        $this->runner->repair();
        self::assertNull($this->runner->run($rowId, 'crm.sync'));
        self::assertSame(3, $runs);
        self::assertSame([[$eventId, 'donation.completed', 'crm.sync', 'listener_error']], $notifications);
    }

    public function testExpiredClaimCanBeRetriedBeforeEnteringCallback(): void
    {
        $this->receiver->register();
        $runs = 0;
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): void {
            ++$runs;
        });
        add_filter('fame_lahjoitukset_webhooks/retry_delays', static fn (): array => [0]);

        self::assertSame(202, $this->deliver($this->body('abandoned-claim'))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        $this->expireLease($rowId, 'crm.sync');
        self::assertFalse($this->store->startJob($rowId, 'crm.sync', $claim['token']));

        $this->runner->repair();

        self::assertSame(0, $runs);
        self::assertSame(['crm.sync'], array_column($this->store->dueJobs($rowId), 'listener'));
        self::assertNull($this->runner->run($rowId, 'crm.sync'));
        self::assertSame(1, $runs);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
    }

    /**
     * @dataProvider lateResultsAfterReview
     * @param list<string> $expectedDueListeners
     */
    public function testExpiredStartedListenerWaitsForReviewAndAcceptsLateResult(
        string $result,
        ?string $code,
        string $expectedStatus,
        array $expectedDueListeners,
    ): void {
        $this->receiver->register();
        $runs = 0;
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): void {
            ++$runs;
        });
        $notifications = [];
        $this->captureFailureNotifications($notifications);

        $eventId = 'late-result';
        $body = $this->body($eventId, ['donor' => ['email' => self::DONOR_EMAIL]]);
        self::assertSame(202, $this->deliver($body)->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        self::assertTrue($this->store->startJob($rowId, 'crm.sync', $claim['token']));
        $this->expireLease($rowId, 'crm.sync');

        $this->runner->repair();

        self::assertSame([[$eventId, 'donation.completed', 'crm.sync', 'listener_outcome_unknown']], $notifications);
        self::assertSame('needs_review', $this->store->recentEvents()[0]['status']);
        self::assertSame([], $this->store->dueJobs($rowId));
        $this->runner->run($rowId, 'crm.sync');
        self::assertSame(0, $runs);

        self::assertTrue($this->store->finishJob($rowId, 'crm.sync', $claim['token'], $result, $code));
        self::assertSame($expectedStatus, $this->store->recentEvents()[0]['status']);
        self::assertSame($expectedDueListeners, array_column($this->store->dueJobs($rowId), 'listener'));
        self::assertSame(0, $runs);
    }

    /** @return array<string,array{string,?string,string,list<string>}> */
    public static function lateResultsAfterReview(): array
    {
        return [
            'success' => ['done', null, 'done', []],
            'retryable failure' => ['pending', 'listener_error', 'queued', ['crm.sync']],
        ];
    }

    public function testTransientCompletionWriteFailureDoesNotRepeatCallback(): void
    {
        $this->receiver->register();
        $runs = 0;
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): void {
            ++$runs;
        });

        self::assertSame(202, $this->deliver($this->body('transient-complete-write'))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $result = $this->withQueryFailure(
            self::isDoneWrite(...),
            fn (): ?string => $this->runner->run($rowId, 'crm.sync'),
        );

        self::assertNull($result);
        self::assertSame(1, $runs);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
        self::assertSame([], $this->store->dueJobs($rowId));
    }

    public function testPersistentCompletionWriteFailureIsDeferredWithoutRepeatingCallback(): void
    {
        $this->receiver->register();
        $this->loadScheduler();
        $runs = 0;
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): void {
            ++$runs;
        });

        $eventId = 'persistent-complete-write';
        self::assertSame(202, $this->deliver($this->body($eventId))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $result = $this->withQueryFailure(
            self::isDoneWrite(...),
            fn (): ?string => $this->runner->run($rowId, 'crm.sync'),
            limit: null,
        );
        self::assertSame('finish_deferred', $result);
        self::assertSame(1, $runs);

        $deferred = $this->deferredResults();
        self::assertCount(1, $deferred);
        self::assertSame([$rowId, 'crm.sync'], array_slice($deferred[0], 0, 2));
        self::assertSame(['done', '', 0, 0], array_slice($deferred[0], 3));

        // The lease expires before the deferred write runs: retry stays on hold.
        $this->expireLease($rowId, 'crm.sync');
        $this->runner->repair();
        self::assertSame('needs_review', $this->store->recentEvents()[0]['status']);
        self::assertFalse($this->runner->retry($eventId, 'needs_review'));

        // Even after the review hold, the outstanding success takes precedence.
        $this->endReviewHold($rowId, 'crm.sync');
        self::assertFalse($this->runner->retry($eventId, 'needs_review'));
        self::assertSame([], $this->store->dueJobs($rowId));

        $actionIds = as_get_scheduled_actions([
            'hook' => Runner::RECORD,
            'group' => Runner::GROUP,
            'args' => $deferred[0],
            'status' => \ActionScheduler_Store::STATUS_PENDING,
        ], 'ids');
        self::assertCount(1, $actionIds);
        $actionStore = \ActionScheduler::store();
        $actionId = (int) reset($actionIds);
        $actionStore->log_execution($actionId);
        try {
            self::assertSame(\ActionScheduler_Store::STATUS_RUNNING, $actionStore->get_status($actionId));
            self::assertFalse($this->runner->retry($eventId, 'needs_review'));
            self::assertSame([], $this->store->dueJobs($rowId));
            $this->runner->recordResult(...$deferred[0]);
        } finally {
            $actionStore->mark_complete($actionId);
        }
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
        self::assertSame([], $this->store->dueJobs($rowId));
        $this->runner->run($rowId, 'crm.sync');
        self::assertSame(1, $runs);
    }

    public function testDeferredResultWriteIsDeferredAgainWhileStillOwned(): void
    {
        $this->receiver->register();
        $this->loadScheduler();
        $this->registry->listen('*', 'crm.sync', static function (): void {});

        self::assertSame(202, $this->deliver($this->body('deferred-again'))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        self::assertTrue($this->store->startJob($rowId, 'crm.sync', $claim['token']));

        $this->withQueryFailure(
            self::isDoneWrite(...),
            fn () => $this->runner->recordResult($rowId, 'crm.sync', $claim['token'], 'done', '', 0, 0),
        );

        $deferred = $this->deferredResults();
        self::assertCount(1, $deferred);
        self::assertSame([$rowId, 'crm.sync', $claim['token'], 'done', '', 0, 1], $deferred[0]);
    }

    public function testDeferringResultAndManualRetryCannotBothTakeOwnership(): void
    {
        global $wpdb;
        $eventId = 'result-defer-versus-retry';
        [$rowId, $token] = $this->reviewableEvent($eventId);

        $client = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $client->set_prefix($wpdb->prefix);
        self::assertNotFalse($client->query('SET SESSION innodb_lock_wait_timeout = 1'));
        $config = new Config(new Settings());
        $competingRunner = new Runner($config, $this->registry, new Store($client));

        $retryAccepted = null;
        $interleave = static function (mixed $pre, int $timestamp, string $hook) use ($competingRunner, $eventId, &$retryAccepted): mixed {
            if ($hook === Runner::RECORD && $retryAccepted === null) {
                // Pause the deferral just before the Scheduler insert. The
                // other connection should time out on the held event lock.
                $retryAccepted = $competingRunner->retry($eventId, 'needs_review');
            }
            return $pre;
        };
        add_filter('pre_as_schedule_single_action', $interleave, 10, 3);
        try {
            $this->withQueryFailure(
                self::isDoneWrite(...),
                fn () => $this->runner->recordResult($rowId, 'crm.sync', $token, 'done', '', 0, 0),
            );
        } finally {
            remove_filter('pre_as_schedule_single_action', $interleave, 10);
            $client->close();
        }

        self::assertFalse($retryAccepted);
        self::assertSame('needs_review', $this->store->recentEvents()[0]['status']);
        self::assertCount(1, $this->deferredResults());
        self::assertFalse($this->runner->retry($eventId, 'needs_review'));
        self::assertSame([], $this->store->dueJobs($rowId));
    }

    public function testManualRetryWaitsForReviewHoldAndSupersedesTheStoppedAttempt(): void
    {
        $this->receiver->register();
        $this->loadScheduler();
        $runs = 0;
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): void {
            ++$runs;
        });

        $eventId = 'review-hold';
        self::assertSame(202, $this->deliver($this->body($eventId))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        self::assertTrue($this->store->startJob($rowId, 'crm.sync', $claim['token']));
        $this->expireLease($rowId, 'crm.sync');
        $this->runner->repair();

        $event = $this->store->recentEvents()[0];
        self::assertSame('needs_review', $event['status']);
        self::assertNotNull($event['review_until']);
        self::assertGreaterThan(gmdate('Y-m-d H:i:s', time() + 50 * MINUTE_IN_SECONDS), $event['review_until']);
        self::assertFalse($this->runner->retry($eventId, 'needs_review'));

        $this->endReviewHold($rowId, 'crm.sync');
        self::assertFalse($this->runner->retry($eventId, 'failed'));
        self::assertFalse($this->runner->retry($eventId));
        self::assertSame([], $this->store->dueJobs($rowId));
        self::assertTrue($this->runner->retry($eventId, 'needs_review'));

        // The stopped attempt finishes after the retry took over its job.
        self::assertFalse($this->store->finishJob($rowId, 'crm.sync', $claim['token'], 'done'));
        $this->runner->recordResult($rowId, 'crm.sync', $claim['token'], 'done', '', 0, 0);
        self::assertSame([], $this->deferredResults());
        self::assertSame(['crm.sync'], array_column($this->store->dueJobs($rowId), 'listener'));

        $this->runner->run($rowId, 'crm.sync');
        self::assertSame(1, $runs);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
    }

    public function testCliRetryRequiresAnExplicitBooleanReviewFlag(): void
    {
        if (!class_exists('WP_CLI', false)) {
            class_alias(WebhooksTestCli::class, 'WP_CLI');
        }
        self::assertTrue(is_a('WP_CLI', WebhooksTestCli::class, true));

        $eventId = 'cli-review-retry';
        [$rowId] = $this->reviewableEvent($eventId);
        $cli = new Cli(new Config(new Settings()), $this->registry, $this->store, $this->runner);
        foreach ([[], ['confirm-review' => 'yes']] as $options) {
            try {
                $cli->retry([$eventId], $options);
                self::fail('The CLI accepted a review retry without the boolean flag.');
            } catch (WebhooksTestCliError $error) {
                self::assertStringContainsString('--confirm-review', $error->getMessage());
            }
            self::assertSame([], $this->store->dueJobs($rowId));
        }

        $cli->retry([$eventId], ['confirm-review' => true]);
        self::assertSame(['crm.sync'], array_column($this->store->dueJobs($rowId), 'listener'));
    }

    public function testAdminSubmitWithValidStaleNonceCannotRetryReview(): void
    {
        $eventId = 'admin-stale-retry';
        [$rowId] = $this->reviewableEvent($eventId);
        $admin = new Admin(new Config(new Settings()), $this->registry, $this->store, $this->runner);
        $previousUser = get_current_user_id();
        $previousPost = $_POST;
        $previousRequest = $_REQUEST;
        $previousServer = $_SERVER;
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $_REQUEST = [
            'event_id' => $eventId,
            'expected_status' => 'failed',
            '_wpnonce' => wp_create_nonce('fame_lahjoitukset_webhooks_retry:failed:' . $eventId),
        ];
        $captureRedirect = static function (string $location): never {
            // Stop the admin action at the redirect, before it exits PHP.
            throw new WebhooksTestRedirect($location);
        };
        add_filter('wp_redirect', $captureRedirect);
        try {
            $admin->retry();
            self::fail('The admin action did not perform a redirect.');
        } catch (WebhooksTestRedirect $redirect) {
            parse_str((string) wp_parse_url($redirect->getMessage(), PHP_URL_QUERY), $args);
            self::assertSame('retry-unavailable', $args['webhooks_notice'] ?? null);
        } finally {
            remove_filter('wp_redirect', $captureRedirect);
            $_POST = $previousPost;
            $_REQUEST = $previousRequest;
            $_SERVER = $previousServer;
            wp_set_current_user($previousUser);
        }

        self::assertSame([], $this->store->dueJobs($rowId));
        self::assertSame('needs_review', $this->store->recentEvents()[0]['status']);
    }

    public function testDeferredFailureIsNotifiedOnceAfterReenabling(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});

        $body = $this->body('disabled-deferred-failure', ['donor' => ['email' => self::DONOR_EMAIL]]);
        self::assertSame(202, $this->deliver($body)->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        self::assertTrue($this->store->startJob($rowId, 'crm.sync', $claim['token']));

        $notifications = [];
        $this->captureFailureNotifications($notifications);
        $this->options[Config::ENABLED] = '0';
        $this->runner->recordResult($rowId, 'crm.sync', $claim['token'], 'failed', 'permanent_failure', 0, 0);

        self::assertSame('failed', $this->store->recentEvents()[0]['status']);
        $this->runner->repair();
        self::assertSame([], $notifications);

        $this->options[Config::ENABLED] = '1';
        self::assertTrue($this->runner->retry('disabled-deferred-failure'));
        self::assertNull($this->runner->run($rowId, 'crm.sync'));
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
        self::assertNull($this->store->loadEvent($rowId));
        $this->runner->repair();
        self::assertSame([['disabled-deferred-failure', 'donation.completed', 'crm.sync', 'permanent_failure']], $notifications);
        $this->runner->repair();
        self::assertCount(1, $notifications);
    }

    public function testExpiredQueuedRetryIsNotifiedOnceAfterSuccessfulCleanup(): void
    {
        $this->receiver->register();
        $runs = 0;
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): WP_Error {
            ++$runs;
            return new WP_Error('temporary', 'CRM error for ' . self::DONOR_EMAIL);
        });
        $notifications = [];
        $this->captureFailureNotifications($notifications);

        $eventId = 'queued-retry-after-expiry';
        $body = $this->body($eventId, ['donor' => ['email' => self::DONOR_EMAIL]]);
        self::assertSame(202, $this->deliver($body)->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        self::assertSame('listener_error', $this->runner->run($rowId, 'crm.sync'));
        $this->setOldReceiptTime($rowId);
        $this->options[Config::ENABLED] = '0';

        $this->runner->cleanup();
        $this->runner->cleanup();
        self::assertSame('failed', $this->store->recentEvents()[0]['status']);
        self::assertNull($this->storedPayload($rowId));
        $this->runner->repair();
        self::assertSame([], $notifications);

        $this->options[Config::ENABLED] = '1';
        $expected = [[$eventId, 'donation.completed', 'crm.sync', 'payload_expired']];
        $this->runner->repair();
        self::assertSame($expected, $notifications);
        $this->runner->repair();
        self::assertSame($expected, $notifications);
        self::assertNull($this->runner->run($rowId, 'crm.sync'));
        self::assertSame(1, $runs);
    }

    public function testAdminWarnsOnlyWhenExpiredPayloadCleanupIsOverdue(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        $body = $this->body('cleanup-overdue');
        self::assertSame(202, $this->deliver($body)->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];

        $this->setOldReceiptTime($rowId, 7 * DAY_IN_SECONDS + HOUR_IN_SECONDS);
        self::assertSame($body, $this->storedPayload($rowId));
        self::assertNull($this->store->loadEvent($rowId));
        self::assertStringNotContainsString(self::CLEANUP_WARNING, $this->renderWebhooksAdmin());

        $this->setOldReceiptTime($rowId, 7 * DAY_IN_SECONDS + 27 * HOUR_IN_SECONDS);
        $this->options[Config::ENABLED] = '0';
        self::assertStringContainsString(self::CLEANUP_WARNING, $this->renderWebhooksAdmin());
    }

    public function testPersistentExpiryNoticeFailureLeavesOnlyAffectedPayloadsAndWarns(): void
    {
        global $wpdb;
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});

        $data = ['donor' => ['email' => self::DONOR_EMAIL]];
        $pendingBody = $this->body('cleanup-expired-pending', $data);
        $completedBody = $this->body('cleanup-legacy-completed', $data);
        self::assertSame(202, $this->deliver($pendingBody)->get_status());
        self::assertSame(202, $this->deliver($completedBody)->get_status());
        $rowIds = array_column($this->store->recentEvents(), 'id', 'event_id');
        $pendingId = $rowIds['cleanup-expired-pending'];
        $completedId = $rowIds['cleanup-legacy-completed'];
        self::assertNull($this->runner->run($completedId, 'crm.sync'));
        self::assertSame(1, $wpdb->update(
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_events',
            ['payload' => $completedBody],
            ['id' => $completedId],
        ));
        $this->setOldReceiptTime($pendingId, 7 * DAY_IN_SECONDS + 27 * HOUR_IN_SECONDS);
        $this->setOldReceiptTime($completedId);
        $this->options[Config::ENABLED] = '0';

        $logFile = tempnam(sys_get_temp_dir(), 'lahjoitin-cleanup-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        try {
            self::assertNotFalse(ini_set('error_log', $logFile));
            $this->withQueryFailure(self::isFailureNoticeInsert(...), function (): void {
                $this->runner->cleanup();
                $this->runner->cleanup();
            }, null);
            $log = file_get_contents($logFile);
            self::assertIsString($log);
        } finally {
            ini_set('error_log', (string) $previousLog);
            unlink($logFile);
        }

        self::assertSame(2, substr_count($log, 'Lahjoitin Webhooks: payload_expiry_failed'));
        self::assertStringNotContainsString(self::DONOR_EMAIL, $log);
        self::assertNull($this->storedPayload($completedId));
        self::assertSame($pendingBody, $this->storedPayload($pendingId));
        self::assertSame('pending', $wpdb->get_var($wpdb->prepare(
            'SELECT status FROM %i WHERE event_row_id = %d AND listener = %s',
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_jobs',
            $pendingId,
            'crm.sync',
        )));
        self::assertSame([], $this->store->pendingFailureNotices());

        $html = $this->renderWebhooksAdmin();
        self::assertStringContainsString(self::CLEANUP_WARNING, $html);
        self::assertStringNotContainsString(self::DONOR_EMAIL, $html);

        $this->runner->cleanup();
        self::assertNull($this->storedPayload($pendingId));
        self::assertStringNotContainsString(self::CLEANUP_WARNING, $this->renderWebhooksAdmin());
        self::assertCount(1, $this->store->pendingFailureNotices());

        $this->setOldReceiptTime($pendingId, 91 * DAY_IN_SECONDS);
        $this->runner->cleanup();

        // The notice reader hides orphaned rows, so check both tables directly.
        self::assertNull($wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE id = %d',
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_events',
            $pendingId,
        )));
        self::assertNull($wpdb->get_var($wpdb->prepare(
            'SELECT id FROM %i WHERE event_row_id = %d',
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_notices',
            $pendingId,
        )));
    }

    public function testConcurrentCleanupQueuesOnlyOneNoticeForAnExpiredClaim(): void
    {
        global $wpdb;
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        $notifications = [];
        $this->captureFailureNotifications($notifications);

        $eventId = 'claim-expired-during-cleanup';
        self::assertSame(202, $this->deliver($this->body($eventId))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        self::assertNotNull($this->store->claimJob($rowId, 'crm.sync'));
        $this->setOldReceiptTime($rowId);

        $client = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $client->set_prefix($wpdb->prefix);
        $competingStore = new Store($client);
        $competed = false;
        $interleave = static function (string $sql) use ($competingStore, &$competed): string {
            if (!$competed && self::isFailureNoticeInsert($sql)) {
                $competed = true;
                // The first cleanup holds the job lock as it prepares to enqueue the notice.
                $competingStore->cleanup();
            }
            return $sql;
        };
        $errorsBefore = $GLOBALS['EZSQL_ERROR'] ?? [];
        add_filter('query', $interleave);
        try {
            self::assertNotFalse($client->query('SET SESSION innodb_lock_wait_timeout = 1'));
            $this->runner->cleanup();
        } finally {
            remove_filter('query', $interleave);
            $GLOBALS['EZSQL_ERROR'] = $errorsBefore;
            $client->close();
        }

        self::assertTrue($competed);
        self::assertSame('failed', $this->store->recentEvents()[0]['status']);
        self::assertCount(1, $this->store->pendingFailureNotices());
        $this->runner->repair();
        $this->runner->repair();
        self::assertSame([[$eventId, 'donation.completed', 'crm.sync', 'payload_expired']], $notifications);
    }

    public function testCleanupRollsBackExpiryNoticesWhenTheSecondPageFails(): void
    {
        global $wpdb;
        $this->receiver->register();
        $notifications = [];
        $this->captureFailureNotifications($notifications);
        $callback = static function (): void {};
        $expected = [];
        for ($index = 1; $index <= 51; ++$index) {
            $listener = sprintf('listener.%02d', $index);
            $this->registry->listen('donation.completed', $listener, $callback);
            $expected[] = ['first-expired-event', 'donation.completed', $listener, 'payload_expired'];
        }
        $this->registry->listen('recurring_donation.started', 'crm.sync', $callback);
        $expected[] = ['second-expired-event', 'recurring_donation.started', 'crm.sync', 'payload_expired'];

        $bodies = [
            'first-expired-event' => $this->body('first-expired-event'),
            'second-expired-event' => $this->body('second-expired-event', [], 'recurring_donation.started'),
        ];
        foreach ($bodies as $body) {
            self::assertSame(202, $this->deliver($body)->get_status());
        }
        $rowIds = array_column($this->store->recentEvents(), 'id', 'event_id');
        foreach ($rowIds as $rowId) {
            $this->setOldReceiptTime($rowId);
        }

        $noticeInserts = 0;
        self::assertFalse($this->withQueryFailure(
            static function (string $sql) use (&$noticeInserts): bool {
                return self::isFailureNoticeInsert($sql) && ++$noticeInserts === 2;
            },
            fn (): bool => $this->store->cleanup(),
        ));
        self::assertSame(2, $noticeInserts);
        self::assertSame([], $this->store->pendingFailureNotices());
        self::assertSame(array_fill(0, count($expected), 'pending'), $wpdb->get_col($wpdb->prepare(
            'SELECT status FROM %i WHERE event_row_id IN (%d, %d)',
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_jobs',
            $rowIds['first-expired-event'],
            $rowIds['second-expired-event'],
        )));
        foreach ($rowIds as $eventId => $rowId) {
            self::assertSame($bodies[$eventId], $this->storedPayload($rowId));
        }

        $this->runner->cleanup();
        $this->runner->repair();
        $this->runner->repair();

        self::assertEqualsCanonicalizing($expected, $notifications);
        self::assertSame([], $this->store->pendingFailureNotices());
    }

    /** @dataProvider resultsAfterPayloadExpiry */
    public function testStartedListenerCanRecordResultAfterPayloadExpiry(
        string $result,
        string $resultCode,
        string $expectedStatus,
        ?string $noticeCode,
    ): void {
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        $notifications = [];
        $this->captureFailureNotifications($notifications);

        $eventId = 'result-after-expiry';
        self::assertSame(202, $this->deliver($this->body($eventId, ['donor' => ['email' => self::DONOR_EMAIL]]))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        self::assertTrue($this->store->startJob($rowId, 'crm.sync', $claim['token']));
        $this->setOldReceiptTime($rowId);

        $this->options[Config::ENABLED] = '0';
        $this->runner->recordResult($rowId, 'crm.sync', $claim['token'], $result, $resultCode, 0, 0);
        $this->runner->cleanup();
        self::assertSame($expectedStatus, $this->store->recentEvents()[0]['status']);
        self::assertNull($this->storedPayload($rowId));
        self::assertSame([], $this->store->dueJobs($rowId));
        self::assertSame([], $notifications);

        $expectedNotifications = $noticeCode === null ? [] : [[$eventId, 'donation.completed', 'crm.sync', $noticeCode]];
        $this->options[Config::ENABLED] = '1';
        $this->runner->repair();
        self::assertSame($expectedNotifications, $notifications);
        $this->runner->repair();
        self::assertSame($expectedNotifications, $notifications);
    }

    /** @return array<string,array{string,string,string,?string}> */
    public static function resultsAfterPayloadExpiry(): array
    {
        return [
            'success' => ['done', '', 'done', null],
            'permanent failure' => ['failed', 'permanent_failure', 'failed', 'permanent_failure'],
            'retry expired' => ['pending', 'listener_error', 'failed', 'payload_expired'],
        ];
    }

    public function testExpiredLeaseStillNotifiesReviewAndAcceptsLateOutcomeAfterPayloadExpiry(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        $notifications = [];
        $this->captureFailureNotifications($notifications);

        $eventId = 'review-after-expiry';
        self::assertSame(202, $this->deliver($this->body($eventId, ['donor' => ['email' => self::DONOR_EMAIL]]))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        self::assertTrue($this->store->startJob($rowId, 'crm.sync', $claim['token']));
        $this->setOldReceiptTime($rowId);
        $this->runner->cleanup();
        self::assertNull($this->storedPayload($rowId));
        $this->expireLease($rowId, 'crm.sync');

        $expected = [[$eventId, 'donation.completed', 'crm.sync', 'listener_outcome_unknown']];
        $this->runner->repair();
        self::assertSame('needs_review', $this->store->recentEvents()[0]['status']);
        self::assertSame($expected, $notifications);
        $this->runner->repair();
        self::assertSame($expected, $notifications);
        $this->endReviewHold($rowId, 'crm.sync');
        self::assertFalse($this->runner->retry($eventId, 'needs_review'));

        $admin = new Admin(new Config(new Settings()), $this->registry, $this->store, $this->runner);
        ob_start();
        try {
            $admin->render();
            $html = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
        self::assertStringContainsString('The retry window has expired.', $html);
        self::assertStringNotContainsString('Retry after verifying outcome', $html);

        $this->runner->recordResult($rowId, 'crm.sync', $claim['token'], 'done', '', 0, 0);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
        self::assertSame($expected, $notifications);
    }

    public function testTransientPayloadReadFailureRetriesBeforeEnteringCallback(): void
    {
        $this->receiver->register();
        $runs = 0;
        $this->registry->listen('*', 'crm.sync', static function () use (&$runs): void {
            ++$runs;
        });
        add_filter('fame_lahjoitukset_webhooks/retry_delays', static fn (): array => [0]);

        self::assertSame(202, $this->deliver($this->body('payload-read-error'))->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $result = $this->withQueryFailure(
            static fn (string $sql): bool => str_starts_with($sql, 'SELECT payload, received_at'),
            fn (): ?string => $this->runner->run($rowId, 'crm.sync'),
        );
        self::assertSame('payload_read_failed', $result);
        self::assertSame(0, $runs);
        self::assertSame('queued', $this->store->recentEvents()[0]['status']);

        self::assertNull($this->runner->run($rowId, 'crm.sync'));
        self::assertSame(1, $runs);
        self::assertSame('done', $this->store->recentEvents()[0]['status']);
    }

    public function testRepairSchedulesDurableJobAfterInitialEnqueueFails(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'crm.repair', static function (): void {});

        $this->loadScheduler();

        $rejectEnqueue = static fn (): int => 0;
        add_filter('pre_as_enqueue_async_action', $rejectEnqueue);
        try {
            $response = $this->deliver($this->body('repair-job'));
        } finally {
            remove_filter('pre_as_enqueue_async_action', $rejectEnqueue);
        }

        self::assertSame(202, $response->get_status());
        $rowId = $this->store->recentEvents()[0]['id'];
        $args = [$rowId, 'crm.repair'];
        self::assertFalse(as_has_scheduled_action(Runner::RUN, $args, Runner::GROUP));
        self::assertSame(['crm.repair'], array_column($this->store->dueJobs($rowId), 'listener'));

        $this->runner->repair();

        self::assertTrue(as_has_scheduled_action(Runner::RUN, $args, Runner::GROUP));
    }

    private function renderWebhooksAdmin(): string
    {
        $admin = new Admin(new Config(new Settings()), $this->registry, $this->store, $this->runner);
        ob_start();
        try {
            $admin->render();
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    private function deleteScheduledWebhookActions(): void
    {
        foreach (as_get_scheduled_actions(['group' => Runner::GROUP, 'per_page' => -1], 'ids') as $id) {
            \ActionScheduler::store()->delete_action((int) $id);
        }
        self::commit_transaction();
    }

    private function loadScheduler(): void
    {
        // The global plugin defaults to disabled when the test process starts.
        // Load the real scheduler here to exercise its production API.
        remove_filter('query', [$this, '_create_temporary_tables']);
        try {
            Runner::loadScheduler();
        } finally {
            add_filter('query', [$this, '_create_temporary_tables']);
        }
        self::assertTrue(Runner::schedulerReady());
    }

    /** @return list<list<int|string>> */
    private function deferredResults(): array
    {
        $actions = as_get_scheduled_actions([
            'hook' => Runner::RECORD,
            'group' => Runner::GROUP,
            'status' => \ActionScheduler_Store::STATUS_PENDING,
            'per_page' => -1,
        ]);
        return array_values(array_map(static fn (\ActionScheduler_Action $action): array => $action->get_args(), $actions));
    }

    /** @return array{int, string} */
    private function reviewableEvent(string $eventId): array
    {
        $this->receiver->register();
        $this->loadScheduler();
        $this->registry->listen('*', 'crm.sync', static function (): void {});
        self::assertSame(202, $this->deliver($this->body($eventId))->get_status());

        $rowId = $this->store->recentEvents()[0]['id'];
        $claim = $this->store->claimJob($rowId, 'crm.sync');
        self::assertNotNull($claim);
        self::assertTrue($this->store->startJob($rowId, 'crm.sync', $claim['token']));
        $this->expireLease($rowId, 'crm.sync');
        $this->runner->repair();
        self::assertSame('needs_review', $this->store->recentEvents()[0]['status']);
        $this->endReviewHold($rowId, 'crm.sync');

        return [$rowId, $claim['token']];
    }

    private function endReviewHold(int $rowId, string $listener): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update(
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_jobs',
            ['available_at' => gmdate('Y-m-d H:i:s', time() - MINUTE_IN_SECONDS)],
            ['event_row_id' => $rowId, 'listener' => $listener, 'status' => 'needs_review'],
        ));
        self::commit_transaction();
    }

    private function expireLease(int $rowId, string $listener): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update(
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_jobs',
            ['lease_until' => gmdate('Y-m-d H:i:s', time() - MINUTE_IN_SECONDS)],
            ['event_row_id' => $rowId, 'listener' => $listener],
        ));
        self::commit_transaction();
    }

    private function setOldReceiptTime(int $rowId, int $age = 8 * DAY_IN_SECONDS): void
    {
        global $wpdb;
        self::assertSame(1, $wpdb->update(
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_events',
            ['received_at' => gmdate('Y-m-d H:i:s', time() - $age)],
            ['id' => $rowId],
        ));
        self::commit_transaction();
    }

    private function storedPayload(int $rowId): ?string
    {
        global $wpdb;
        return $wpdb->get_var($wpdb->prepare(
            'SELECT payload FROM %i WHERE id = %d',
            $wpdb->prefix . 'fame_lahjoitukset_webhooks_events',
            $rowId,
        ));
    }

    private static function isDoneWrite(string $sql): bool
    {
        return str_starts_with($sql, 'UPDATE') && str_contains($sql, 'fame_lahjoitukset_webhooks_jobs')
            && preg_match("/\bSET\s+`?status`?\s*=\s*'done'/i", $sql) === 1;
    }

    private static function isFailureNoticeInsert(string $sql): bool
    {
        return str_starts_with($sql, 'INSERT INTO ')
            && str_contains($sql, 'fame_lahjoitukset_webhooks_notices');
    }

    /**
     * Simulate a SQL error without interrupting the WordPress database connection.
     *
     * @template T
     * @param callable(string): bool $matches
     * @param callable(): T $operation
     * @return T
     */
    private function withQueryFailure(callable $matches, callable $operation, ?int $limit = 1): mixed
    {
        $failures = 0;
        $errorsBefore = $GLOBALS['EZSQL_ERROR'] ?? [];
        $failQuery = static function (string $sql) use ($matches, $limit, &$failures): string {
            if (($limit === null || $failures < $limit) && $matches($sql)) {
                ++$failures;
                return 'SELECT FROM';
            }
            return $sql;
        };
        add_filter('query', $failQuery);
        try {
            $result = $operation();
        } finally {
            remove_filter('query', $failQuery);
            $GLOBALS['EZSQL_ERROR'] = $errorsBefore;
        }
        self::assertGreaterThan(0, $failures, 'The intended database operation should have failed.');

        return $result;
    }

    /** @param list<list<mixed>> $notifications */
    private function captureFailureNotifications(array &$notifications): void
    {
        add_action('fame_lahjoitukset_webhooks/failed', static function (mixed ...$arguments) use (&$notifications): void {
            $notifications[] = $arguments;
        }, 10, PHP_INT_MAX);
    }

    /** @param array<string, mixed> $data */
    private function body(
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

    private function signature(string $body, ?int $timestamp = null): string
    {
        $timestamp ??= time();
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, self::SECRET);
    }

    private function deliver(string $body, ?string $signature = null): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', self::ROUTE);
        $request->set_body($body);
        $request->set_header('Content-Type', 'application/json');
        $request->set_header('X-Lahjoitin-Signature', $signature ?? $this->signature($body));
        return $this->server->dispatch($request);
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

/** Test double for the WP-CLI output methods used by Cli::retry(). */
final class WebhooksTestCli
{
    public static function error(string $message): never
    {
        throw new WebhooksTestCliError($message);
    }

    public static function line(string $message): void
    {
    }
}

final class WebhooksTestCliError extends \RuntimeException
{
}

final class WebhooksTestRedirect extends \RuntimeException
{
}

/** Use a read-only default connection and return a separate writer for SQL routing. */
class WebhooksTestDatabaseRouter extends \wpdb
{
    public ?bool $srtm = null;
    public ?\mysqli $writer = null;

    /** @var list<string> */
    public array $writeTables = [];

    public function db_connect($allow_bail = true)
    {
        if (!is_string($allow_bail)) {
            return parent::db_connect($allow_bail);
        }

        if (!preg_match('/^UPDATE\s+`?([a-z0-9_]+)/i', $allow_bail, $matches)) {
            return $this->__get('dbh');
        }

        $this->writeTables[] = $matches[1];
        return $this->writer;
    }
}

/** Use LudicrousDB's explicit non-bailing flag for routing a query. */
final class WebhooksTestLudicrousDatabaseRouter extends WebhooksTestDatabaseRouter
{
    public function db_connect($allow_bail = true, $query = null)
    {
        if ($query === null) {
            return is_string($allow_bail) ? false : parent::db_connect($allow_bail);
        }

        return $allow_bail === false && is_string($query) ? parent::db_connect($query) : false;
    }
}
