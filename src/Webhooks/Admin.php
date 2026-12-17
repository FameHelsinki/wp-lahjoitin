<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Fame\WordPress\Lahjoitukset\Settings;

/**
 * Displays webhook settings and recent deliveries in WordPress admin.
 */
final class Admin
{
    private const SAVE = 'fame_lahjoitukset_webhooks_save';

    public function __construct(
        private readonly Config $config,
        private readonly Registry $registry,
        private readonly Store $store,
    ) {
        add_action('admin_post_' . self::SAVE, [$this, 'save']);
    }

    public static function url(): string
    {
        return admin_url('options-general.php?page=' . Settings::MENU_SLUG . '&tab=webhooks');
    }

    public function render(): void
    {
        $events = $this->store->recentEvents($this->config->slug());
        $this->renderNotice();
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

        if (!$this->locked(Config::SECRET) && $secret !== '') {
            $this->saveSecret($secret);
        }

        $options = [
            Config::CAMPAIGNS => Config::parseCampaigns(self::postedText(Config::CAMPAIGNS)),
            Config::INCLUDE_UNCAMPAIGNED => self::postedText(Config::INCLUDE_UNCAMPAIGNED) === '1' ? '1' : '',
        ];
        // When switching to campaignless only, set the checkbox before clearing
        // the list. An empty list with the checkbox off accepts all campaigns.
        if ($options[Config::CAMPAIGNS] === []) {
            $options = array_reverse($options);
        }
        // Disable before changing the scope, or enable only after verifying it.
        $options = self::postedText(Config::ENABLED) === '1'
            ? $options + [Config::ENABLED => '1']
            : [Config::ENABLED => ''] + $options;
        foreach ($options as $option => $value) {
            if ($this->locked($option)) {
                continue;
            }
            // update_option() also returns false for an unchanged setting.
            update_option($option, $value, false);
            if (get_option($option) !== $value) {
                $this->redirect('save-failed');
            }
        }

        $this->redirect('saved');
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
                <?php if (!$this->config->enabled()) : ?>
                    <?php esc_html_e('Listeners are loaded when the webhook receiver is enabled.', 'fame_lahjoitukset'); ?>
                <?php elseif ($this->registry->registrationFailed()) : ?>
                    <strong><?php esc_html_e('Listener registration failed. Check for duplicate or invalid listener names and invalid event types.', 'fame_lahjoitukset'); ?></strong>
                <?php elseif ($listeners === []) : ?>
                    <?php esc_html_e('No listeners registered. Listeners are provided by other plugins or custom code on this site.', 'fame_lahjoitukset'); ?>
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
     * @param list<array{event_id: string, type: string, status: string, received_at: string}> $events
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
                        <th scope="col"><?php esc_html_e('Status', 'fame_lahjoitukset'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($events as $event) : ?>
                        <tr>
                            <td><?php echo esc_html($event['received_at']); ?></td>
                            <td><code><?php echo esc_html($event['event_id']); ?></code></td>
                            <td><?php echo esc_html($event['type']); ?></td>
                            <td><?php echo esc_html(self::statusLabel($event['status'])); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif;
    }

    private function renderNotice(): void
    {
        $notice = $_GET['webhooks_notice'] ?? '';
        $message = match ($notice) {
            'saved' => __('Webhook settings saved.', 'fame_lahjoitukset'),
            'save-failed' => __('Could not save the webhook settings.', 'fame_lahjoitukset'),
            'invalid-secret' => __('Enter a valid Lahjoitin signing secret.', 'fame_lahjoitukset'),
            default => '',
        };
        if ($message !== '') {
            $type = $notice === 'saved' ? 'success' : 'error';
            printf('<div class="notice notice-%s inline"><p>%s</p></div>', esc_attr($type), esc_html($message));
        }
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
            'done' => __('Done', 'fame_lahjoitukset'),
            'failed' => __('Failed', 'fame_lahjoitukset'),
            'ignored' => __('Ignored', 'fame_lahjoitukset'),
            'pending' => __('Pending', 'fame_lahjoitukset'),
            'running' => __('Started (outcome unconfirmed)', 'fame_lahjoitukset'),
            default => $status,
        };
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
