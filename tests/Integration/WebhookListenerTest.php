<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Tests\Integration;

use Fame\WordPress\Lahjoitukset\Settings;
use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use Fame\WordPress\Lahjoitukset\Webhooks\Event;
use Fame\WordPress\Lahjoitukset\Webhooks\Receiver;
use Fame\WordPress\Lahjoitukset\Webhooks\Registry;
use Fame\WordPress\Lahjoitukset\Webhooks\Store;
use Spy_REST_Server;
use WP_Error;
use WP_REST_Response;

/** Exercises listener outcomes across successive or overlapping backend deliveries. */
final class WebhookListenerTest extends WebhookTestCase
{
    /** @dataProvider failureModes */
    public function testRedeliveryRunsOnlyUnfinishedListenersAndKeepsDonorDataPrivate(bool $throws): void
    {
        $runs = [];
        $this->registry->listen('*', 'mail', static function () use (&$runs): void {
            $runs[] = 'mail';
        });
        $this->registry->listen('*', 'crm', static function (Event $event) use (&$runs, $throws): ?WP_Error {
            $retry = in_array('crm', $runs, true);
            $runs[] = 'crm';
            if ($retry) {
                return null;
            }
            // Integrations can put donor details in exceptions or WP_Error objects.
            if ($throws) {
                throw new \RuntimeException($event->get('donor.email'));
            }
            return new WP_Error('crm_error', $event->get('donor.email'));
        });
        $this->registry->listen('*', 'form', static function () use (&$runs): void {
            $runs[] = 'form';
        });
        $this->receiver->register();
        $body = $this->body('partial', ['donor' => ['email' => self::DONOR_EMAIL]]);
        $queriesWithDonor = [];
        $watchQueries = static function (string $sql) use (&$queriesWithDonor): string {
            if (str_contains($sql, self::DONOR_EMAIL)) {
                $queriesWithDonor[] = $sql;
            }
            return $sql;
        };
        $logFile = tempnam(sys_get_temp_dir(), 'lahjoitin-listener-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        add_filter('query', $watchQueries);
        try {
            ini_set('error_log', $logFile);
            // The database committed the first receipt, but the writer lost the acknowledgement.
            $committed = false;
            $first = $this->rejectReceiptQueries(
                static function (string $sql) use (&$committed): bool {
                    if ($committed || !str_starts_with(ltrim($sql), 'INSERT')) {
                        return false;
                    }
                    global $wpdb;
                    $committed = true;
                    self::assertNotFalse($wpdb->query($sql));
                    return true;
                },
                fn () => $this->deliver($body),
            );
            self::assertSame(503, $first->get_status());
            self::assertEqualsCanonicalizing(['mail', 'crm', 'form'], $runs);
            self::assertStringNotContainsString(self::DONOR_EMAIL, wp_json_encode($first->get_data()));
            $log = file_get_contents($logFile);
            self::assertIsString($log);
            self::assertStringNotContainsString(self::DONOR_EMAIL, $log);

            self::assertStringNotContainsString('receipt_storage_failed', $log);
            $retry = $this->deliver($body);
            self::assertSame($log, file_get_contents($logFile), 'A confirmed receipt should not log a storage failure.');
            self::assertSame(200, $retry->get_status());
            self::assertSame(['status' => 'processed'], $retry->get_data());
            self::assertSame(['status' => 'duplicate'], $this->deliver($body)->get_data());
        } finally {
            remove_filter('query', $watchQueries);
            ini_set('error_log', (string) $previousLog);
            unlink($logFile);
        }
        self::assertEqualsCanonicalizing(['mail', 'crm', 'form', 'crm'], $runs);
        self::assertSame([], $queriesWithDonor);
        self::assertSame(['partial'], array_column($this->store->recentEvents('test-org'), 'event_id'));
    }

    /** @return array<string, array{bool}> */
    public static function failureModes(): array
    {
        return ['WP_Error' => [false], 'exception' => [true]];
    }

    public function testEmptyRegistryCanRecoverButUnsubscribedEventIsIgnored(): void
    {
        $this->receiver->register();
        $body = $this->body('no-listeners');

        $missing = $this->deliver($body);
        self::assertSame(503, $missing->get_status());
        self::assertSame('listeners_unavailable', $missing->get_data()['code']);
        self::assertSame([], $this->store->recentEvents('test-org'));
        $this->registry->listen('donation.completed', 'receipt', static function (): void {});
        self::assertSame(['status' => 'processed'], $this->deliver($body)->get_data());

        $duplicate = $this->deliverWith($body, new Registry(), $this->store);
        self::assertSame(200, $duplicate->get_status());
        self::assertSame(['status' => 'duplicate'], $duplicate->get_data());

        $otherType = $this->deliver($this->body('unrelated', type: 'recurring_donation.updated'));
        self::assertSame(200, $otherType->get_status());
        self::assertSame(['status' => 'ignored'], $otherType->get_data());
    }

    public function testListenersCanSelectCampaignsIndependently(): void
    {
        $mail = [];
        $received = [];
        $this->registry->listen('donation.completed', 'campaign.mail', static function (Event $event) use (&$mail): void {
            if ($event->getCampaign() !== 'testikampanja') {
                return;
            }
            $mail[] = $event->getId();
        });
        $this->registry->listen('*', 'crm', static function (Event $event) use (&$received): void {
            $received[$event->getId()] = [$event->hasCampaign(), $event->getCampaign()];
        });
        $this->receiver->register();

        $other = $this->body('other', ['campaign' => 'testikampanja-tele']);
        foreach ([
            $this->body('match', ['campaign' => 'testikampanja']),
            $other,
            $this->body('none', ['campaign' => null]),
            $this->body('missing', type: 'recurring_donation.updated'),
        ] as $body) {
            self::assertSame(['status' => 'processed'], $this->deliver($body)->get_data());
        }

        self::assertSame(['status' => 'duplicate'], $this->deliver($other)->get_data());
        self::assertSame(['match'], $mail);
        self::assertSame([
            'match' => [true, 'testikampanja'],
            'other' => [true, 'testikampanja-tele'],
            'none' => [true, null],
            'missing' => [false, null],
        ], $received);
    }

    public function testRedeliveryRequiresOriginalListenersEvenWhenRegistrationsChange(): void
    {
        $this->receiver->register();
        $this->registry->listen('*', 'original', static fn (): WP_Error => new WP_Error('offline'));
        $body = $this->body('extension-disabled');
        self::assertSame(503, $this->deliver($body)->get_status());

        $secondRequest = new Registry();
        $ran = [];
        $secondRequest->listen('*', 'new', static function () use (&$ran): void {
            $ran[] = 'new';
        });
        self::assertSame(503, $this->deliverWith($body, $secondRequest, $this->store)->get_status());
        self::assertSame([], $ran);

        $secondRequest->listen('*', 'original', static function () use (&$ran): void {
            $ran[] = 'original';
        });
        self::assertSame('processed', $this->deliverWith($body, $secondRequest, $this->store)->get_data()['status']);
        self::assertSame(['original'], $ran);
    }

    public function testConcurrentDeliveriesKeepTheFirstListenerListAndAllowOnlyOneClaim(): void
    {
        $this->withSecondStore(function (Store $otherStore): void {
            $event = Event::fromBody($this->body('claim-race'), new \DateTimeImmutable());
            $firstToken = wp_generate_uuid4();
            $secondToken = wp_generate_uuid4();

            // Simulate another request committing a different listener list before our INSERT.
            $compete = static function (string $sql) use ($event, $otherStore): string {
                static $started = false;
                if (!$started && str_starts_with($sql, 'INSERT') && str_contains($sql, 'webhooks_receipts')) {
                    $started = true;
                    self::assertSame(['mail' => 'pending'], $otherStore->begin($event, ['mail']));
                }
                return $sql;
            };
            $errors = $GLOBALS['EZSQL_ERROR'] ?? [];
            add_filter('query', $compete);
            try {
                self::assertSame(['mail' => 'pending'], $this->store->begin($event, ['mail', 'crm']));
            } finally {
                remove_filter('query', $compete);
                $GLOBALS['EZSQL_ERROR'] = $errors;
            }
            self::assertTrue($this->store->claim($event, 'mail', $firstToken));
            self::assertFalse($otherStore->claim($event, 'mail', $secondToken));

            self::assertFalse($otherStore->finish($event, 'mail', $secondToken, true));
            self::assertTrue($this->store->finish($event, 'mail', $firstToken, true));
            self::assertSame(['mail' => 'done'], $otherStore->begin($event, null));
        });
    }

    public function testOverlappingDeliveryCannotStartTheSameListener(): void
    {
        $this->withSecondStore(function (Store $otherStore): void {
            $this->receiver->register();
            $body = $this->body('overlap');
            $calls = 0;
            $concurrentResponse = null;
            $this->registry->listen('*', 'mail', function () use ($body, $otherStore, &$calls, &$concurrentResponse): void {
                if (++$calls === 1) {
                    $concurrentResponse = $this->deliverWith($body, $this->registry, $otherStore);
                }
            });

            $response = $this->deliver($body);
            self::assertSame(200, $response->get_status());
            self::assertInstanceOf(WP_REST_Response::class, $concurrentResponse);
            self::assertSame(503, $concurrentResponse->get_status());
            self::assertSame('listener_incomplete', $concurrentResponse->get_data()['code']);
            self::assertSame(1, $calls);
        });
    }

    /** @param callable(Store): void $test */
    private function withSecondStore(callable $test): void
    {
        global $wpdb;
        $client = new \wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
        $client->set_prefix($wpdb->prefix);
        try {
            $client->query('SET SESSION innodb_lock_wait_timeout = 1');
            // WordPress test cases run in a transaction; production HTTP requests autocommit.
            self::assertNotFalse($wpdb->query('SET autocommit = 1'));
            $test(new Store($client));
        } finally {
            $client->close();
            $wpdb->query('SET autocommit = 0');
        }
    }

    /** @dataProvider receiptFailures */
    public function testUnconfirmedReceiptLogsOnlyAFixedErrorBeforeAnyListenerRuns(string $statement, bool $versionWrite = false): void
    {
        global $wpdb;
        $calls = 0;
        $this->registry->listen('*', 'mail', static function () use (&$calls): void {
            ++$calls;
        });
        $this->receiver->register();
        $body = $this->body('unrecorded');
        $logFile = tempnam(sys_get_temp_dir(), 'lahjoitin-db-');
        self::assertIsString($logFile);
        $previousLog = ini_get('error_log');
        $previousDisplay = $wpdb->show_errors(true);
        $previousSuppression = $wpdb->suppress_errors(false);
        $schemaOption = 'pre_option_' . Store::SCHEMA_OPTION;
        $needsInstall = static fn (): string => '0';
        if ($statement === 'CREATE') {
            add_filter($schemaOption, $needsInstall);
        }
        if ($versionWrite) {
            // Retry installation against the real table without creating a temporary table over it.
            remove_filter('query', [$this, '_create_temporary_tables']);
            self::assertTrue(update_option(Store::SCHEMA_OPTION, '0', false));
        }
        ob_start();
        try {
            self::assertNotFalse(ini_set('error_log', $logFile));
            $failure = $this->rejectReceiptQueries(
                static fn (string $sql): bool => str_starts_with(ltrim($sql), $statement)
                    && (!$versionWrite || str_contains($sql, Store::SCHEMA_OPTION)),
                fn () => $this->deliver($body),
            );
            self::assertFalse($wpdb->suppress_errors);
            self::assertStringNotContainsString('SELECT FROM', (string) ob_get_contents());
            $log = file_get_contents($logFile);
            self::assertIsString($log);
            self::assertMatchesRegularExpression('/\A(?:\[[^\]\r\n]+\] )?Lahjoitin Webhooks: receipt_storage_failed\R?\z/', $log);
        } finally {
            ob_end_clean();
            remove_filter($schemaOption, $needsInstall);
            $wpdb->show_errors($previousDisplay);
            $wpdb->suppress_errors($previousSuppression);
            ini_set('error_log', (string) $previousLog);
            unlink($logFile);
        }
        self::assertSame(503, $failure->get_status());
        self::assertSame(0, $calls);
        self::assertSame('processed', $this->deliver($body)->get_data()['status']);
        self::assertTrue($this->store->hasStorage());
        self::assertSame(1, $calls);
    }

    /** @return array<string, array{string, bool?}> */
    public static function receiptFailures(): array
    {
        return [
            'schema unavailable' => ['CREATE'],
            'schema version write failed' => ['UPDATE', true],
            'insert failed without an existing receipt' => ['INSERT'],
            'receipt lookup failed' => ['SELECT'],
        ];
    }

    public function testFailedCompletionWriteDoesNotRepeatAnExternalEffect(): void
    {
        $calls = 0;
        $this->registry->listen('*', 'mail', static function () use (&$calls): void {
            ++$calls;
        });
        $this->receiver->register();
        $body = $this->body('uncertain');
        $failure = $this->rejectReceiptQueries(
            static function (string $sql) use (&$calls): bool {
                return $calls > 0 && str_starts_with(ltrim($sql), 'UPDATE');
            },
            fn () => $this->deliver($body),
        );
        self::assertSame(503, $failure->get_status());
        self::assertSame(503, $this->deliver($body)->get_status());
        self::assertSame(1, $calls);
    }

    /** @param callable(string): bool $reject */
    private function rejectReceiptQueries(callable $reject, callable $deliver): WP_REST_Response
    {
        $rejected = 0;
        $filter = static function (string $sql) use ($reject, &$rejected): string {
            if (str_contains($sql, 'webhooks_receipts') && $reject($sql)) {
                ++$rejected;
                return 'SELECT FROM';
            }
            return $sql;
        };
        $previousErrors = $GLOBALS['EZSQL_ERROR'] ?? [];
        add_filter('query', $filter);
        try {
            $response = $deliver();
        } finally {
            remove_filter('query', $filter);
            $GLOBALS['EZSQL_ERROR'] = $previousErrors;
        }
        self::assertGreaterThan(0, $rejected);
        return $response;
    }

    public function testSameEventIdIsIndependentAcrossOrganizations(): void
    {
        $organizations = [];
        $this->registry->listen('*', 'mail', static function (Event $event) use (&$organizations): void {
            $organizations[] = $event->getOrganizationSlug();
        });
        foreach (['test-org', 'new-org'] as $organization) {
            $this->options['slug'] = $organization;
            // Each delivery boots WordPress with the site's current organization setting.
            $body = $this->body('shared-id', organization: $organization);
            $response = $this->deliverWith($body, $this->registry, $this->store);
            self::assertSame(200, $response->get_status());
            self::assertSame(['status' => 'processed'], $response->get_data());
        }
        self::assertSame(['test-org', 'new-org'], $organizations);
        self::assertSame([], $this->store->recentEvents('unrelated-org'));
        self::assertSame(['shared-id'], array_column($this->store->recentEvents('test-org'), 'event_id'));
    }

    /** Dispatch a new request with a separate set of registered plugins or database connection. */
    private function deliverWith(string $body, Registry $registry, Store $store): WP_REST_Response
    {
        $server = $this->server;
        $this->server = new Spy_REST_Server();
        $GLOBALS['wp_rest_server'] = $this->server;
        $receiver = new Receiver(new Config(new Settings()), $registry, $store);
        try {
            $receiver->register();
            return $this->deliver($body);
        } finally {
            remove_filter('rest_pre_dispatch', [$receiver, 'authorizeBeforeParsing'], -10);
            remove_filter('rest_post_dispatch', [$receiver, 'preventCaching'], PHP_INT_MAX);
            $GLOBALS['wp_rest_server'] = $server;
            $this->server = $server;
        }
    }
}
