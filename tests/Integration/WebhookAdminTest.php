<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Tests\Integration;

use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use RuntimeException;
use WP_UnitTestCase;
use WPDieException;

/** Exercise the real admin-post handler and WordPress options without receiver fixtures. */
final class WebhookAdminTest extends WP_UnitTestCase
{
    private const ACTION = 'fame_lahjoitukset_webhooks_save';
    private const SECRET = 'whsec_ABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789abcdefghijk';

    public function testCampaignWriteFailurePreventsActivation(): void
    {
        add_filter('pre_update_option_' . Config::CAMPAIGNS, static fn ($value, $old) => $old, 10, 2);

        self::assertSame('save-failed', $this->submit([Config::CAMPAIGNS => 'spring', Config::ENABLED => '1']));
        self::assertFalse(get_option(Config::ENABLED));
    }

    public function testFailedSwitchToCampaignlessOnlyDoesNotOpenAnActiveReceiverToAllCampaigns(): void
    {
        update_option(Config::ENABLED, '1');
        update_option(Config::CAMPAIGNS, ['spring']);
        add_filter('pre_update_option_' . Config::INCLUDE_UNCAMPAIGNED, static fn ($value, $old) => $old, 10, 2);

        self::assertSame('save-failed', $this->submit([Config::INCLUDE_UNCAMPAIGNED => '1', Config::ENABLED => '1']));
        self::assertSame(['spring'], get_option(Config::CAMPAIGNS));
    }

    public function testUnchangedSettingsAndBlankSecretAreAccepted(): void
    {
        $settings = [Config::CAMPAIGNS => 'spring', Config::ENABLED => '1'];
        self::assertSame('saved', $this->submit($settings + [Config::SECRET => self::SECRET]));
        self::assertSame(['spring'], get_option(Config::CAMPAIGNS));
        self::assertSame('1', get_option(Config::ENABLED));

        self::assertSame('saved', $this->submit($settings + [Config::SECRET => '']));
        self::assertSame(self::SECRET, get_option(Config::SECRET));
    }

    /** @dataProvider unauthorizedRequests */
    public function testUnauthorizedRequestsCannotChangeTheSecret(string $role, string $method, bool $validNonce): void
    {
        $fields = [Config::SECRET => self::SECRET];
        if (!$validNonce) {
            $fields['_wpnonce'] = 'invalid';
        }
        try {
            $this->submit($fields, $role, $method);
            self::fail('Expected WordPress to reject the request.');
        } catch (WPDieException $e) {
            self::assertSame(403, $e->getCode());
        }
        self::assertFalse(get_option(Config::SECRET));
    }

    public static function unauthorizedRequests(): array
    {
        return [
            'insufficient capability' => ['subscriber', 'POST', true],
            'invalid nonce' => ['administrator', 'POST', false],
            'wrong method' => ['administrator', 'GET', true],
        ];
    }

    /** @param array<string,string> $fields */
    private function submit(array $fields, string $role = 'administrator', string $method = 'POST'): string
    {
        wp_set_current_user(static::factory()->user->create(['role' => $role]));
        // Stop before the handler sends headers and exits.
        add_filter('wp_redirect', static function (string $url): never {
            throw new RuntimeException($url);
        });
        $previous = [$_SERVER, $_POST, $_REQUEST];
        try {
            $_SERVER['REQUEST_METHOD'] = $method;
            $_POST = $_REQUEST = $fields + ['_wpnonce' => wp_create_nonce(self::ACTION)];
            do_action('admin_post_' . self::ACTION);
            self::fail('Expected the settings handler to redirect.');
        } catch (RuntimeException $e) {
            parse_str((string) wp_parse_url($e->getMessage(), PHP_URL_QUERY), $query);
            return $query['webhooks_notice'];
        } finally {
            [$_SERVER, $_POST, $_REQUEST] = $previous;
        }
    }
}
