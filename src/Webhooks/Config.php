<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Fame\WordPress\Lahjoitukset\Settings;

/**
 * Resolves webhook settings from server configuration and WordPress.
 */
final class Config
{
    public const ENABLED = 'fame_lahjoitukset_webhooks_enabled';
    public const SECRET = 'fame_lahjoitukset_webhooks_secret';

    public function __construct(private Settings $settings)
    {
    }

    public function enabled(): bool
    {
        return filter_var($this->value(self::ENABLED, false), FILTER_VALIDATE_BOOLEAN);
    }

    public function secret(): string
    {
        $value = $this->value(self::SECRET, '');
        return is_string($value) ? $value : '';
    }

    public function slug(): string
    {
        return $this->settings->getSlug();
    }

    public function source(string $option): string
    {
        $key = strtoupper($option);
        if (defined($key)) {
            return 'constant';
        }
        return getenv($key) === false ? 'option' : 'environment';
    }

    public static function validSecret(string $secret): bool
    {
        return preg_match('/\Awhsec_[A-Za-z0-9_-]{40,}\z/', $secret) === 1;
    }

    private function value(string $option, mixed $default): mixed
    {
        return match ($this->source($option)) {
            'constant' => constant(strtoupper($option)),
            'environment' => getenv(strtoupper($option)),
            default => get_option($option, $default),
        };
    }
}
