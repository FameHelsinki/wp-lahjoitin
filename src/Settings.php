<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset;

use Fame\WordPress\Lahjoitukset\Attributes\Action;
use Fame\WordPress\Lahjoitukset\Attributes\Filter;
use Fame\WordPress\Lahjoitukset\Settings\CheckboxField;
use Fame\WordPress\Lahjoitukset\Settings\TextField;
use Fame\WordPress\Lahjoitukset\Settings\Section;
use Fame\WordPress\Lahjoitukset\Webhooks\Admin as WebhookAdmin;

/**
 * Settings component.
 */
class Settings implements ComponentInterface
{
    public const string MENU_SLUG = 'lahjoitukset';

    /**
     * Shared production backend host.
     */
    public const string PRODUCTION_URL = 'https://api.lahjoitin.fi';

    /**
     * Shared staging backend host for testing.
     */
    public const string STAGING_URL = 'https://api.staging.lahjoitin.fi';

    private Section $settings;
    private ?WebhookAdmin $webhookAdmin = null;

    /**
     * Constructs a new instance.
     */
    public function __construct() {
        $this->settings = new Section('fame_lahjoitukset_settings', 'Lahjoitukset settings');
        $this->settings
            ->addField(new TextField('slug'))
            ->addField(new CheckboxField('use_staging', ''));
    }

    public function setWebhookAdmin(WebhookAdmin $admin): void
    {
        $this->webhookAdmin = $admin;
    }

    /**
     * Run admin_menu action.
     */
    #[Action('admin_menu')]
    public function registerSettings(): void
    {
    	$this->settings
			->getField('slug')
			->setLabel(__('Slug', 'fame_lahjoitukset'))
			->setDescription(__('Your organization slug provided by lahjoitin.fi', 'fame_lahjoitukset'));

    	$this->settings
			->getField('use_staging')
			->setLabel(__('Use staging environment', 'fame_lahjoitukset'))
			->setDescription(__('Send donations to the staging/test environment for testing.', 'fame_lahjoitukset'));

        $this->settings->register(self::MENU_SLUG);

        \add_options_page(
            __('Lahjoitin.fi settings', 'fame_lahjoitukset'),
            __('Lahjoitukset', 'fame_lahjoitukset'),
            'manage_options',
            self::MENU_SLUG,
            [$this, 'renderSettings']
        );
    }

    public function renderSettings(): void
    {
        $webhooks = $this->webhookAdmin !== null && ($_GET['tab'] ?? '') === 'webhooks';
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Lahjoitukset', 'fame_lahjoitukset'); ?></h1>
            <?php if ($this->webhookAdmin !== null) : ?>
                <nav class="nav-tab-wrapper" aria-label="<?php esc_attr_e('Lahjoitin settings', 'fame_lahjoitukset'); ?>">
                    <a class="nav-tab<?php echo $webhooks ? '' : ' nav-tab-active'; ?>"
                        <?php if (!$webhooks) : ?>aria-current="page"<?php endif; ?>
                        href="<?php echo esc_url(admin_url('options-general.php?page=' . self::MENU_SLUG)); ?>">
                        <?php esc_html_e('General', 'fame_lahjoitukset'); ?>
                    </a>
                    <a class="nav-tab<?php echo $webhooks ? ' nav-tab-active' : ''; ?>"
                        <?php if ($webhooks) : ?>aria-current="page"<?php endif; ?>
                        href="<?php echo esc_url(WebhookAdmin::url()); ?>">
                        <?php esc_html_e('Webhooks', 'fame_lahjoitukset'); ?>
                    </a>
                </nav>
            <?php endif; ?>
            <?php if ($webhooks) : ?>
                <?php $this->webhookAdmin->render(); ?>
            <?php else : ?>
                <form method="post" action="options.php">
                    <?php
                    settings_fields($this->settings->sectionId);
                    do_settings_sections(self::MENU_SLUG);
                    submit_button();
                    ?>
                </form>
            <?php endif; ?>
        </div>
        <?php
    }

    /**
     * Warn in the admin while the staging environment is enabled.
     *
     * Staging routes donations to the test backend and never reaches the live
     * payment providers, so make the active test mode obvious on every admin page.
     */
    #[Action('admin_notices')]
    public function stagingNotice(): void
    {
        if (!$this->settings->getField('use_staging')->getValue('')) {
            return;
        }

        printf(
            '<div class="notice notice-warning"><p>%s</p></div>',
            esc_html__(
                'Lahjoitukset: the staging environment is enabled, donations are not sent to the live payment providers.',
                'fame_lahjoitukset'
            )
        );
    }

    /**
     * Resolves the backend host all clients share.
     *
     * Order of precedence:
     *   1. FAME_BACKEND_URL environment variable.
     *   2. Staging host when the "use_staging" option is enabled.
     *   3. Production host.
     */
    public function getBackendUrl(): string
    {
        if ($override = getenv('FAME_BACKEND_URL')) {
            return $override;
        }

        if ($this->settings->getField('use_staging')->getValue('')) {
            return self::STAGING_URL;
        }

        return self::PRODUCTION_URL;
    }

    /**
     * Returns the customer's organization slug.
     */
    public function getSlug(): string
    {
        return $this->settings->getField('slug')->getValue('');
    }

    /**
     * Resolves the payment providers currently enabled for this organization.
     *
     * Queries the lahjoitin API `/providers/{slug}` endpoint and normalizes the
     * response into a map of provider machine name to its supported donation
     * types, e.g. `['checkout' => ['single', 'recurring']]`. The result is cached
     * in a transient (keyed by backend host + slug).
     *
     * Fails open: a missing slug, request error or non-200 response returns
     * `null` so callers can fall back to their saved/default behaviour. An
     * empty map (`[]`) is a valid "nothing enabled" answer and is cached; only
     * failures return `null` and are not cached.
     *
     * @return array<string, Provider>|null
     *   Map of provider name to its DTO, or null when undetermined.
     */
    public function getEnabledProviders(): ?array
    {
        $url = $this->getProvidersUrl();
        if ($url === null) {
            return null;
        }

        $cacheKey = self::getProvidersCacheKey($url);

        $cached = get_transient($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $response = wp_remote_get($url, ['timeout' => 5]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($decoded)) {
            return null;
        }

        try {
            $raw = [];
            foreach ($decoded as $entry) {
                $provider = Provider::fromApi($entry);
                $raw[$provider->name] = $provider;
            }

            set_transient($cacheKey, $raw, DAY_IN_SECONDS);

            return $raw;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Returns the public campaigns of this organization for the block editor.
     *
     * The entries keep the shape of the lahjoitin API `/campaigns/{slug}`
     * endpoint. The result is not cached: only the editor uses it, and a new
     * campaign must be available immediately. The website gets its numbers
     * directly from the API in the browser.
     *
     * @return list<array<string, mixed>>|null
     *   The campaigns, or null when the slug is missing or the request fails.
     */
    public function getPublicCampaigns(): ?array
    {
        $slug = $this->getSlug();
        if ($slug === '') {
            return null;
        }

        $response = wp_remote_get($this->getBackendUrl() . '/campaigns/' . rawurlencode($slug), ['timeout' => 5]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return null;
        }

        $decoded = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($decoded)) {
            return null;
        }

        return array_values(array_filter(
            $decoded,
            static fn(mixed $entry): bool => is_array($entry) && isset($entry['machine_name'], $entry['name']),
        ));
    }

    /**
     * Clears the cached provider list when the settings form is saved.
     *
     * @param mixed $value
     *   The new option value, passed through untouched.
     */
    #[Filter('pre_update_option_slug')]
    public function clearProvidersCacheOnSave(mixed $value): mixed
    {
		$url = $this->getProvidersUrl();
		if ($url !== null) {
			delete_transient(self::getProvidersCacheKey($url));
		}

        return $value;
    }

    /**
     * Builds the `/providers/{slug}` endpoint URL, or null when no slug is set.
     */
    private function getProvidersUrl(): ?string
    {
        $slug = $this->getSlug();
        if ($slug === '') {
            return null;
        }

        return $this->getBackendUrl() . '/providers/' . rawurlencode($slug);
    }

    /**
     * Transient key for the provider list fetched from the given URL.
     */
    private static function getProvidersCacheKey(string $url): string
    {
        return 'fame_lahjoitukset_providers_' . md5($url);
    }
}
