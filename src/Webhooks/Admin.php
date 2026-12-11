<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Fame\WordPress\Lahjoitukset\Settings;

/**
 * Renders the Webhooks settings tab and handles settings changes and manual retries.
 */
final class Admin
{
    private const SAVE = 'fame_lahjoitukset_webhooks_save';
    private const RETRY = 'fame_lahjoitukset_webhooks_retry';

    public function __construct(
        private readonly Config $config,
        private readonly Registry $registry,
        private readonly Store $store,
        private readonly Runner $runner,
    ) {
        add_action('admin_post_' . self::SAVE, [$this, 'save']);
        add_action('admin_post_' . self::RETRY, [$this, 'retry']);
    }

    public static function url(): string
    {
        return admin_url('options-general.php?page=' . Settings::MENU_SLUG . '&tab=webhooks');
    }

    public function render(): void
    {
        $events = $this->store->recentEvents();
        $this->renderNotice($events);
        $this->renderStatus();
        $this->renderForm();
        $this->renderEvents($events);
    }

    public function save(): void
    {
        self::authorize(self::SAVE);

        $secret = self::postedText(Config::SECRET);
        if (!$this->locked(Config::SECRET) && $secret !== '' && !Config::validSecret($secret)) {
            $this->redirect('invalid-secret');
        }

        $campaigns = self::postedText(Config::CAMPAIGNS);
        $eventTypes = self::postedText(Config::EVENT_TYPES);
        $days = self::postedText(Config::LOG_DAYS);

        if ((!$this->locked(Config::EVENT_TYPES) && !self::validEventTypes($eventTypes))
            || (!$this->locked(Config::LOG_DAYS) && (string) Config::parseDays($days) !== $days)
        ) {
            $this->redirect('invalid-settings');
        }

        if (!$this->locked(Config::SECRET) && $secret !== '') {
            $this->saveSecret($secret);
        }

        $options = [
            Config::CAMPAIGNS => Config::parseCampaigns($campaigns),
            Config::INCLUDE_UNCAMPAIGNED => self::postedText(Config::INCLUDE_UNCAMPAIGNED) === '1' ? '1' : '',
            Config::EVENT_TYPES => Config::parseEventTypes($eventTypes),
            Config::LOG_DAYS => Config::parseDays($days),
            Config::ENABLED => self::postedText(Config::ENABLED) === '1' ? '1' : '',
        ];
        foreach ($options as $option => $value) {
            if (!$this->locked($option)) {
                update_option($option, $value, false);
            }
        }

        $this->redirect('saved');
    }

    public function retry(): void
    {
        $eventId = self::postedText('event_id');
        $status = self::postedText('expected_status');
        self::authorize(self::retryNonceAction($eventId, $status));

        $queued = in_array($status, ['waiting_listener', 'failed', 'needs_review'], true)
            && $this->runner->retry($eventId, $status);
        $this->redirect($queued ? 'retried' : 'retry-unavailable');
    }

    private static function retryNonceAction(string $eventId, string $status): string
    {
        return self::RETRY . ':' . $status . ':' . $eventId;
    }

    private function renderStatus(): void
    {
        $endpoint = Receiver::endpointUrl();
        $slug = $this->config->slug();
        $secret = $this->config->secret();
        $listeners = $this->registry->registered();
        ?>
        <h2><?php esc_html_e('Webhook status', 'fame_lahjoitukset'); ?></h2>
        <p>
            <label for="lahjoitin-webhook-url"><?php esc_html_e('Endpoint URL', 'fame_lahjoitukset'); ?></label><br>
            <input id="lahjoitin-webhook-url" class="regular-text code" type="url" readonly
                value="<?php echo esc_attr($endpoint); ?>">
            <button type="button" class="button" id="lahjoitin-copy-webhook-url"
                data-copied="<?php esc_attr_e('Copied', 'fame_lahjoitukset'); ?>">
                <?php esc_html_e('Copy URL', 'fame_lahjoitukset'); ?>
            </button>
            <span id="lahjoitin-copy-webhook-status" role="status"></span>
        </p>
        <dl>
            <dt><strong><?php esc_html_e('Organization slug', 'fame_lahjoitukset'); ?></strong></dt>
            <dd><?php echo $slug === '' ? esc_html__('Not configured', 'fame_lahjoitukset') : esc_html($slug); ?>
                (<?php esc_html_e('General settings', 'fame_lahjoitukset'); ?>)
            </dd>
            <dt><strong><?php esc_html_e('Signing secret', 'fame_lahjoitukset'); ?></strong></dt>
            <dd>
                <?php
                echo Config::validSecret($secret)
                    ? esc_html__('Configured', 'fame_lahjoitukset')
                    : esc_html__('Missing or invalid', 'fame_lahjoitukset');
                ?>
                (<?php echo esc_html($this->sourceLabel(Config::SECRET)); ?>)
            </dd>
            <dt><strong><?php esc_html_e('Registered listeners', 'fame_lahjoitukset'); ?></strong></dt>
            <dd>
                <?php if ($listeners === []) : ?>
                    <?php esc_html_e('No listeners registered.', 'fame_lahjoitukset'); ?>
                <?php else : ?>
                    <ul>
                        <?php foreach ($listeners as $type => $names) : ?>
                            <li><code><?php echo esc_html((string) $type); ?></code>
                                <?php echo esc_html(implode(', ', $names)); ?>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </dd>
        </dl>
        <?php
        wp_print_inline_script_tag(<<<'JS'
            document.getElementById('lahjoitin-copy-webhook-url').addEventListener('click', async (event) => {
                const button = event.currentTarget;
                const input = document.getElementById('lahjoitin-webhook-url');
                try {
                    if (navigator.clipboard) {
                        await navigator.clipboard.writeText(input.value);
                    } else {
                        input.select();
                        if (!document.execCommand('copy')) {
                            return;
                        }
                    }
                    document.getElementById('lahjoitin-copy-webhook-status').textContent = button.dataset.copied;
                } catch {
                    input.select();
                }
            });
            JS);
    }

    private function renderForm(): void
    {
        ?>
        <h2><?php esc_html_e('Webhook settings', 'fame_lahjoitukset'); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::SAVE); ?>">
            <?php wp_nonce_field(self::SAVE); ?>
            <table class="form-table" role="presentation">
                <?php
                $this->field(
                    Config::ENABLED,
                    __('Enable webhook receiver', 'fame_lahjoitukset'),
                    'checkbox',
                    $this->config->enabled()
                );
                $this->field(
                    Config::SECRET,
                    __('New signing secret', 'fame_lahjoitukset'),
                    'password',
                    '',
                    __('Leave blank to keep the current secret.', 'fame_lahjoitukset')
                );
                $this->field(
                    Config::CAMPAIGNS,
                    __('Campaigns', 'fame_lahjoitukset'),
                    'text',
                    implode(', ', $this->config->campaigns()),
                    __('Enter campaign identifiers separated by commas. With no campaigns selected and the next setting off, all campaigns are accepted.', 'fame_lahjoitukset')
                );
                $this->field(
                    Config::INCLUDE_UNCAMPAIGNED,
                    __('Include donations without a campaign', 'fame_lahjoitukset'),
                    'checkbox',
                    $this->config->includeUncampaigned(),
                    __('Leave the campaign list empty and select this option to accept only events explicitly marked as having no campaign.', 'fame_lahjoitukset')
                );
                $this->field(
                    Config::EVENT_TYPES,
                    __('Event types', 'fame_lahjoitukset'),
                    'text',
                    implode(', ', $this->config->eventTypes()),
                    __('Enter types separated by commas. Leave blank to accept all types.', 'fame_lahjoitukset')
                );
                $this->field(
                    Config::LOG_DAYS,
                    __('Event log retention (days)', 'fame_lahjoitukset'),
                    'number',
                    (string) $this->config->logDays(),
                    sprintf(
                        /* translators: %d: minimum number of days to retain event metadata. */
                        __('Keep event metadata for at least %d days to recognize webhook redeliveries.', 'fame_lahjoitukset'),
                        Config::MIN_LOG_DAYS,
                    ),
                );
                ?>
            </table>
            <?php submit_button(); ?>
        </form>
        <?php
    }

    private function field(string $id, string $label, string $type, string|bool $value, string $description = ''): void
    {
        $locked = $this->locked($id);
        ?>
        <tr>
            <th scope="row"><label for="<?php echo esc_attr($id); ?>"><?php echo esc_html($label); ?></label></th>
            <td>
                <input id="<?php echo esc_attr($id); ?>" name="<?php echo esc_attr($id); ?>"
                    type="<?php echo esc_attr($type); ?>" <?php disabled($locked); ?>
                    <?php if ($type === 'checkbox') : ?>
                        value="1" <?php checked($value === true); ?>
                    <?php else : ?>
                        class="regular-text" value="<?php echo esc_attr((string) $value); ?>"
                        <?php if ($type === 'password') : ?>autocomplete="new-password"<?php endif; ?>
                        <?php if ($id === Config::LOG_DAYS) : ?>min="<?php echo esc_attr((string) Config::MIN_LOG_DAYS); ?>" step="1"<?php endif; ?>
                    <?php endif; ?>
                >
                <?php if ($locked) : ?>
                    <p class="description">
                        <?php
                        /* translators: %s: source of the webhook setting. */
                        printf(esc_html__('Managed by %s.', 'fame_lahjoitukset'), esc_html($this->sourceLabel($id)));
                        ?>
                    </p>
                <?php elseif ($description !== '') : ?>
                    <p class="description"><?php echo esc_html($description); ?></p>
                <?php endif; ?>
            </td>
        </tr>
        <?php
    }

    /**
     * @param list<array{id: int, event_id: string, type: string, campaign: ?string, status: string, received_at: string, processed_at: ?string, payload_available: bool, review_until: ?string}> $events
     */
    private function renderEvents(array $events): void
    {
        ?>
        <h2><?php esc_html_e('Recent webhook events', 'fame_lahjoitukset'); ?></h2>
        <?php if ($events === []) : ?>
            <p><?php esc_html_e('No webhook events recorded.', 'fame_lahjoitukset'); ?></p>
        <?php else : ?>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th scope="col"><?php esc_html_e('Received (UTC)', 'fame_lahjoitukset'); ?></th>
                        <th scope="col"><?php esc_html_e('Event ID', 'fame_lahjoitukset'); ?></th>
                        <th scope="col"><?php esc_html_e('Type', 'fame_lahjoitukset'); ?></th>
                        <th scope="col"><?php esc_html_e('Campaign', 'fame_lahjoitukset'); ?></th>
                        <th scope="col"><?php esc_html_e('Status', 'fame_lahjoitukset'); ?></th>
                        <th scope="col"><?php esc_html_e('Actions', 'fame_lahjoitukset'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($events as $event) : ?>
                        <?php $status = $event['status']; ?>
                        <tr>
                            <td><?php echo esc_html($event['received_at']); ?></td>
                            <td><code><?php echo esc_html($event['event_id']); ?></code></td>
                            <td><?php echo esc_html($event['type']); ?></td>
                            <td><?php echo esc_html($event['campaign'] ?? '—'); ?></td>
                            <td><?php echo esc_html(self::statusLabel($status)); ?></td>
                            <td>
                                <?php if (Runner::schedulerReady() && !in_array($status, ['ignored', 'waiting_listener'], true)) : ?>
                                    <a href="<?php echo esc_url(self::jobsUrl($event['id'])); ?>">
                                        <?php esc_html_e('View jobs', 'fame_lahjoitukset'); ?>
                                    </a>
                                <?php endif; ?>
                                <?php $this->renderQueueAction($status, $event['event_id'], $event['payload_available'], $event['review_until']); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif;
    }

    private function renderQueueAction(string $status, string $eventId, bool $payloadAvailable, ?string $reviewUntil): void
    {
        $actionLabel = match ($status) {
            'waiting_listener' => __('Queue listeners', 'fame_lahjoitukset'),
            'needs_review' => __('Retry after verifying outcome', 'fame_lahjoitukset'),
            'failed' => __('Retry failed listeners', 'fame_lahjoitukset'),
            default => '',
        };
        if ($actionLabel === '') {
            return;
        }
        if (!$payloadAvailable) {
            ?>
            <p class="description">
                <?php if ($status === 'needs_review') : ?>
                    <?php esc_html_e('Verify the listener’s outcome in the connected system. The retry window has expired.', 'fame_lahjoitukset'); ?>
                <?php else : ?>
                    <?php esc_html_e('The event body is no longer available.', 'fame_lahjoitukset'); ?>
                <?php endif; ?>
            </p>
            <?php
            return;
        }
        if ($status === 'needs_review') {
            ?>
            <p class="description">
                <?php esc_html_e('Verify what the listener did in the connected system before retrying.', 'fame_lahjoitukset'); ?>
            </p>
            <?php
        }
        if (!$this->config->enabled()) {
            return;
        }
        if ($status === 'needs_review' && $reviewUntil !== null && $reviewUntil > gmdate('Y-m-d H:i:s')) {
            ?>
            <p class="description">
                <?php
                printf(
                    /* translators: %s: UTC date and time. */
                    esc_html__('The stopped attempt may still finish. Retry is available no earlier than %s UTC.', 'fame_lahjoitukset'),
                    esc_html($reviewUntil)
                );
                ?>
            </p>
            <?php
            return;
        }
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="<?php echo esc_attr(self::RETRY); ?>">
            <input type="hidden" name="event_id" value="<?php echo esc_attr($eventId); ?>">
            <input type="hidden" name="expected_status" value="<?php echo esc_attr($status); ?>">
            <?php wp_nonce_field(self::retryNonceAction($eventId, $status)); ?>
            <button type="submit" class="button button-small"><?php echo esc_html($actionLabel); ?></button>
        </form>
        <?php
    }

    /** @param list<array{status: string}> $events */
    private function renderNotice(array $events): void
    {
        $notice = $_GET['webhooks_notice'] ?? '';
        $message = match ($notice) {
            'saved' => __('Webhook settings saved.', 'fame_lahjoitukset'),
            'save-failed' => __('Could not save the webhook settings.', 'fame_lahjoitukset'),
            'invalid-secret' => __('Enter a valid Lahjoitin signing secret.', 'fame_lahjoitukset'),
            'invalid-settings' => __('Check the campaign list, event types and retention days.', 'fame_lahjoitukset'),
            'retried' => __('Webhook listeners queued.', 'fame_lahjoitukset'),
            'retry-unavailable' => __('No listener work could be queued. Check whether the event status has changed, the review hold is still active, or an earlier result is waiting to be saved.', 'fame_lahjoitukset'),
            default => '',
        };
        if ($message !== '') {
            $type = in_array($notice, ['saved', 'retried'], true) ? 'success' : 'error';
            $this->notice($type, $message);
        }
        if ($this->config->enabled() && !$this->store->databaseReady()) {
            $this->notice('error', __('Webhook storage could not open a writable MySQL or MariaDB connection for its tables. Check the WordPress database configuration.', 'fame_lahjoitukset'));
        }
        if ($this->config->enabled() && !Runner::schedulerReady()) {
            $this->notice('error', __('Action Scheduler is unavailable. Webhook jobs will wait until it is active.', 'fame_lahjoitukset'));
        } elseif ($this->config->enabled() && $this->store->hasOverdueJobs()) {
            $this->notice('warning', __('Webhook jobs are overdue. Check the site scheduler.', 'fame_lahjoitukset'));
        }
        if ($this->store->hasStorage() && $this->store->hasPayloadsDueForCleanup()) {
            $this->notice('warning', __('Some webhook event bodies are past their retention limit and still await cleanup.', 'fame_lahjoitukset'));
        }
        $statuses = array_column($events, 'status');
        if (in_array('failed', $statuses, true)) {
            $this->notice('warning', __('Some recent webhook events have failed listeners.', 'fame_lahjoitukset'));
        }
        if (in_array('waiting_listener', $statuses, true)) {
            $this->notice('warning', __('Some recent webhook events are waiting for listeners.', 'fame_lahjoitukset'));
        }
        if (in_array('needs_review', $statuses, true)) {
            $this->notice('warning', __('Some webhook listeners stopped without a confirmed outcome. Verify the outcome before retrying.', 'fame_lahjoitukset'));
        }
    }

    private function notice(string $type, string $message): void
    {
        printf('<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr($type), esc_html($message));
    }

    private function locked(string $option): bool
    {
        return $this->config->source($option) !== 'option';
    }

    private function sourceLabel(string $option): string
    {
        return match ($this->config->source($option)) {
            'constant' => __('PHP constant', 'fame_lahjoitukset'),
            'environment' => __('environment variable', 'fame_lahjoitukset'),
            default => __('WordPress settings', 'fame_lahjoitukset'),
        };
    }

    private static function statusLabel(string $status): string
    {
        return match ($status) {
            'queued' => __('Queued', 'fame_lahjoitukset'),
            'done' => __('Done', 'fame_lahjoitukset'),
            'failed' => __('Failed', 'fame_lahjoitukset'),
            'waiting_listener' => __('Waiting for listeners', 'fame_lahjoitukset'),
            'needs_review' => __('Needs review', 'fame_lahjoitukset'),
            'ignored' => __('Ignored', 'fame_lahjoitukset'),
            default => $status,
        };
    }

    private static function jobsUrl(int $id): string
    {
        // Action Scheduler searches the JSON arguments [row id, listener].
        return add_query_arg(['page' => 'action-scheduler', 's' => '[' . $id . ','], admin_url('tools.php'));
    }

    private static function validEventTypes(string $input): bool
    {
        foreach (Config::parseEventTypes($input) as $type) {
            if (!Event::validType($type)) {
                return false;
            }
        }
        return true;
    }

    private function saveSecret(string $secret): void
    {
        global $wpdb;

        $previous = $wpdb->suppress_errors(true);
        try {
            update_option(Config::SECRET, $secret, false);
            wp_set_option_autoload(Config::SECRET, false);
        } finally {
            $wpdb->suppress_errors($previous);
        }

        if (get_option(Config::SECRET) !== $secret) {
            $this->redirect('save-failed');
        }
    }

    private static function postedText(string $key): string
    {
        $value = $_POST[$key] ?? '';

        return is_string($value) ? wp_unslash($value) : '';
    }

    private static function authorize(string $action): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !current_user_can('manage_options')) {
            wp_die(esc_html__('You cannot manage webhook settings.', 'fame_lahjoitukset'), '', ['response' => 403]);
        }
        check_admin_referer($action);
    }

    private function redirect(string $notice): never
    {
        wp_safe_redirect(add_query_arg('webhooks_notice', $notice, self::url()));
        exit;
    }
}
