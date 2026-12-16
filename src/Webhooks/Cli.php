<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use WP_CLI;

/**
 * Shows receiver diagnostics and sends signed sample events through WP-CLI.
 */
final class Cli
{
    public function __construct(
        private readonly Config $config,
        private readonly Registry $registry,
        private readonly Store $store,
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
            'send-test' => 'sendTest',
        ] as $command => $method) {
            // WP-CLI supplies this class when it loads WordPress.
            WP_CLI::add_command('fame-lahjoitukset webhooks ' . $command, [$this, $method]);
        }
    }

    /**
     * Show webhook receiver settings and registered listeners.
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
        if ($this->registry->registrationFailed()) {
            $this->line('Listener registration failed. Check listener names and event types.');
        }
        foreach ($this->registry->registered() as $type => $names) {
            $this->line($type . ': ' . implode(', ', $names));
        }
    }

    /** List recent deliveries for the configured organization. */
    public function events(): void
    {
        \WP_CLI\Utils\format_items( // @phpstan-ignore function.notFound
            'table',
            $this->store->recentEvents($this->config->slug()),
            ['received_at', 'event_id', 'type', 'status'],
        );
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
            if (in_array($type, ['recurring_donation.updated', 'recurring_donation.cancelled'], true)) {
                $this->error('Lahjoitin omits the campaign field for this event type. Omit --campaign to test it.');
            }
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
        $response = wp_remote_post(Receiver::endpointUrl(), [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Lahjoitin-Event' => $type,
                'X-Lahjoitin-Event-Id' => $id,
                'X-Lahjoitin-Delivery-Id' => wp_generate_uuid4(),
                'X-Lahjoitin-Signature' => Signature::header($body, $secret, time()),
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

        $reply = json_decode(wp_remote_retrieve_body($response), true);
        $outcome = is_array($reply) ? ($reply['status'] ?? null) : null;
        if (!in_array($outcome, ['processed', 'duplicate', 'ignored'], true)) {
            $this->error('The endpoint returned an unexpected webhook response.');
        }

        $this->line(sprintf('HTTP %d %s (event %s)', $status, $outcome, $id));
    }

    /** @return array<string, mixed> */
    private static function sampleData(string $type, ?string $campaign, string $id): array
    {
        $data = match ($type) {
            'donation.completed' => ['donation_type' => 'single', 'session_id' => 'test-' . $id],
            'recurring_donation.started' => ['recurring_donation_id' => 0, 'due_date' => 5],
            'recurring_donation.charged' => ['recurring_donation_id' => 0, 'payment_id' => 0, 'due_date' => null],
            'recurring_donation.updated' => ['recurring_donation_id' => 0, 'amount' => '1.00', 'due_date' => 5],
            'recurring_donation.cancelled' => ['recurring_donation_id' => 0],
            default => [],
        };
        if (in_array($type, ['donation.completed', 'recurring_donation.started', 'recurring_donation.charged'], true)) {
            $data += [
                'provider' => 'checkout',
                'currency' => 'EUR',
                'amount' => '1.00',
                'lang' => 'fi',
                'campaign' => $campaign,
                'donor' => null,
            ];
        } elseif ($campaign !== null) {
            $data['campaign'] = $campaign;
        }

        return $data + ['_lahjoitin_test' => true];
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
