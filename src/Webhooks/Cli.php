<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use WP_CLI;

/**
 * Exposes webhook diagnostics, manual retries and signed test deliveries through WP-CLI.
 */
final class Cli
{
    public function __construct(
        private readonly Config $config,
        private readonly Registry $registry,
        private readonly Store $store,
        private readonly Runner $runner,
    ) {
    }

    public function register(): void
    {
        if (!defined('WP_CLI') || !WP_CLI || !class_exists(WP_CLI::class)) {
            return;
        }

        foreach ([
            'status' => 'status',
            'events' => 'events',
            'retry' => 'retry',
            'send-test' => 'sendTest',
        ] as $command => $method) {
            // WP-CLI supplies this class when it loads WordPress.
            WP_CLI::add_command('fame-lahjoitukset webhooks ' . $command, [$this, $method]);
        }
    }

    /**
     * Show webhook receiver settings, listeners and queue health.
     */
    public function status(): void
    {
        $this->line('Enabled: ' . ($this->config->enabled() ? 'yes' : 'no'));
        $this->line('Organization: ' . ($this->config->slug() ?: '(not configured)'));
        $this->line('Endpoint: ' . Receiver::endpointUrl());
        $this->line(sprintf(
            'Signing secret: %s (%s)',
            Config::validSecret($this->config->secret()) ? 'configured' : 'missing or invalid',
            $this->config->source(Config::SECRET),
        ));
        $campaigns = implode(', ', $this->config->campaigns());
        $uncampaigned = $this->config->includeUncampaigned();
        $this->line('Campaigns: ' . ($campaigns !== '' ? $campaigns : ($uncampaigned ? '(uncampaigned only)' : '(all)')));
        if ($campaigns !== '') {
            $this->line('Include uncampaigned donations: ' . ($uncampaigned ? 'yes' : 'no'));
        }
        $this->line('Event types: ' . (implode(', ', $this->config->eventTypes()) ?: '(all)'));
        $this->line('Event log retention (days): ' . $this->config->logDays());
        $this->line('Overdue jobs: ' . ($this->store->hasOverdueJobs() ? 'yes' : 'no'));
        foreach ($this->registry->registered() as $type => $names) {
            $this->line($type . ': ' . implode(', ', $names));
        }
    }

    /**
     * List the most recent webhook events.
     *
     * ## OPTIONS
     *
     * [--status=<status>]
     * : Show only events with this status.
     * ---
     * options:
     *   - queued
     *   - done
     *   - failed
     *   - waiting_listener
     *   - needs_review
     *   - ignored
     * ---
     *
     * @param list<string> $args
     * @param array<string, string> $options
     */
    public function events(array $args, array $options): void
    {
        $status = $options['status'] ?? '';
        if (!in_array($status, ['', 'queued', 'done', 'failed', 'waiting_listener', 'needs_review', 'ignored'], true)) {
            $this->error('Invalid event status.');
        }

        $events = $this->store->recentEvents($status);
        \WP_CLI\Utils\format_items('table', $events, [ // @phpstan-ignore function.notFound
            'received_at',
            'event_id',
            'type',
            'campaign',
            'status',
        ]);
    }

    /**
     * Queue listener work for one event.
     *
     * A listener under review can be retried after the one-hour hold and after
     * any queued or running result write for the original attempt finishes.
     *
     * ## OPTIONS
     *
     * <event_id>
     * : Backend event ID.
     *
     * [--confirm-review]
     * : Retry a needs_review event after verifying the outcome in the connected system.
     *
     * @param list<string> $args
     * @param array<string, bool|string> $options
     */
    public function retry(array $args, array $options = []): void
    {
        $confirmedReview = ($options['confirm-review'] ?? false) === true;
        if (!isset($args[0]) || !$this->runner->retry($args[0], $confirmedReview ? 'needs_review' : null)) {
            $this->error(
                'No listener work could be queued. For a needs_review event, verify the outcome before using --confirm-review. '
                . 'Retry must wait for the review hold to end and previous result writes to finish.'
            );
        }

        $this->line('Webhook listeners queued.');
    }

    /**
     * Send a signed sample event to this WordPress site's receiver.
     *
     * ## OPTIONS
     *
     * <type>
     * : Webhook event type.
     *
     * [--campaign=<campaign>]
     * : Optional campaign identifier.
     *
     * [--yes]
     * : Confirm that this test can run registered listeners.
     *
     * @param list<string> $args
     * @param array<string, bool|string> $options
     */
    public function sendTest(array $args, array $options): void
    {
        $type = $args[0] ?? '';
        if (!Event::validType($type)) {
            $this->error('Enter a valid sample event type.');
        }

        $campaign = null;
        if (isset($options['campaign'])) {
            $campaign = Config::parseCampaigns([$options['campaign']])[0] ?? null;
            if ($campaign === null) {
                $this->error('Enter a valid campaign identifier.');
            }
        }

        $secret = $this->config->secret();
        $slug = $this->config->slug();
        if (!$this->config->enabled() || $slug === '' || !Config::validSecret($secret)) {
            $this->error('Enable the receiver and configure the organization and signing secret first.');
        }

        $id = wp_generate_uuid4();
        $body = wp_json_encode([
            'version' => 1,
            'id' => $id,
            'type' => $type,
            'created_at' => gmdate(DATE_ATOM),
            'organization' => ['id' => wp_generate_uuid4(), 'slug' => $slug],
            'data' => self::sampleData($type, $campaign, $id),
        ]);
        if ($body === false) {
            $this->error('Could not encode the sample event.');
        }

        WP_CLI::confirm('Send this sample event and run any matching listeners?', $options); // @phpstan-ignore class.notFound
        $response = wp_remote_post(rest_url(Receiver::ROUTE), [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Lahjoitin-Event' => $type,
                'X-Lahjoitin-Event-Id' => $id,
                'X-Lahjoitin-Delivery-Id' => wp_generate_uuid4(),
                'X-Lahjoitin-Signature' => Receiver::signature($body, $secret, time()),
            ],
            'body' => $body,
            'redirection' => 0,
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            $this->error('Could not reach the webhook endpoint.');
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status < 200 || $status >= 300) {
            $this->error(sprintf('The webhook endpoint returned HTTP %d.', $status));
        }

        $this->line(sprintf('The webhook endpoint returned HTTP %d for event %s.', $status, $id));
    }

    /** @return array<string, mixed> */
    private static function sampleData(string $type, ?string $campaign, string $id): array
    {
        $data = match ($type) {
            'recurring_donation.updated' => [
                'recurring_donation_id' => 0,
                'amount' => '1.00',
                'due_date' => 5,
            ],
            'recurring_donation.cancelled' => ['recurring_donation_id' => 0],
            default => [
                'provider' => 'checkout',
                'currency' => 'EUR',
                'amount' => '1.00',
                'donation_type' => $type === 'donation.completed' ? 'single' : 'recurring',
                'session_id' => 'test-' . $id,
                'campaign' => $campaign,
                'donor' => null,
            ],
        };
        if ($type === 'recurring_donation.started' || $type === 'recurring_donation.charged') {
            $data += ['recurring_donation_id' => 0, 'due_date' => 5];
        }
        if ($type === 'recurring_donation.charged') {
            $data['payment_id'] = 0;
        }
        if ($campaign !== null) {
            $data['campaign'] = $campaign;
        }
        // A listener can identify a sample and avoid external side effects.
        $data['_lahjoitin_test'] = true;

        return $data;
    }

    private function line(string $message): void
    {
        WP_CLI::line($message); // @phpstan-ignore class.notFound
    }

    private function error(string $message): never
    {
        WP_CLI::error($message); // @phpstan-ignore class.notFound
        exit(1);
    }
}
