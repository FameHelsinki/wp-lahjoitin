<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Fame\WordPress\Lahjoitukset\Settings;

/**
 * Resolves webhook settings and filters events by campaign.
 */
final class Config
{
    public const ENABLED = 'fame_lahjoitukset_webhooks_enabled';
    public const SECRET = 'fame_lahjoitukset_webhooks_secret';
    public const CAMPAIGNS = 'fame_lahjoitukset_webhooks_campaigns';
    public const INCLUDE_UNCAMPAIGNED = 'fame_lahjoitukset_webhooks_include_uncampaigned';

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

    /** @return list<string> */
    public function campaigns(): array
    {
        return self::parseCampaigns($this->value(self::CAMPAIGNS, []));
    }

    public function includeUncampaigned(): bool
    {
        return filter_var($this->value(self::INCLUDE_UNCAMPAIGNED, false), FILTER_VALIDATE_BOOLEAN);
    }

    public function accepts(Event $event): bool
    {
        $campaigns = $this->campaigns();
        $includeUncampaigned = $this->includeUncampaigned();
        if ($campaigns === [] && !$includeUncampaigned) {
            return true;
        }

        $campaign = $event->data()['campaign'] ?? null;
        if ($campaign === null) {
            return $includeUncampaigned && $event->hasCampaign();
        }

        return is_string($campaign) && in_array(self::normalizeCampaign($campaign), $campaigns, true);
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

    /** @return list<string> */
    public static function parseCampaigns(mixed $value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[,\r\n]+/', $value) ?: [];
        }
        if (!is_array($value)) {
            return [];
        }

        $tokens = [];
        foreach ($value as $item) {
            $campaign = is_string($item) ? self::normalizeCampaign($item) : '';
            if ($campaign !== '') {
                $tokens[] = $campaign;
            }
        }
        return array_values(array_unique($tokens));
    }

    private static function normalizeCampaign(string $value): string
    {
        // Match JavaScript trim() in the form and backend, including non-breaking spaces and BOM.
        $value = preg_replace('/\A[\p{Z}\x09-\x0D\x{FEFF}]+|[\p{Z}\x09-\x0D\x{FEFF}]+\z/u', '', $value) ?? $value;
        if (class_exists(\Normalizer::class)) {
            return \Normalizer::normalize($value, \Normalizer::FORM_C) ?: $value;
        }

        // Compose canonical equivalents of supported campaign letters when intl is unavailable.
        return strtr($value, [
            "a\u{0308}" => 'ä', "o\u{0308}" => 'ö', "a\u{030A}" => 'å',
            "A\u{0308}" => 'Ä', "O\u{0308}" => 'Ö', "A\u{030A}" => 'Å',
            "\u{212A}" => 'K', "\u{212B}" => 'Å',
        ]);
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
