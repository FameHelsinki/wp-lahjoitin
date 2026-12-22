<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use stdClass;

/**
 * Parses the version 1 webhook envelope and exposes its metadata and data to listeners.
 */
final readonly class Event
{
    /** @param array<string, mixed> $data */
    private function __construct(
        private string $id,
        private string $type,
        private string $organizationSlug,
        private array $data,
        private DateTimeImmutable $receivedAt,
    ) {
    }

    public static function fromBody(string $body, DateTimeImmutable $receivedAt): self
    {
        try {
            $value = json_decode($body, false, 128, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidArgumentException('invalid_event');
        }

        if (!$value instanceof stdClass
            || ($value->version ?? null) !== 1
            || !is_string($value->id ?? null)
            // Keep receipt keys within the ASCII column and exclude space-padded aliases.
            || preg_match('/\A[\x21-\x7e]{1,36}\z/', $value->id) !== 1
            || !is_string($value->type ?? null)
            || !self::validType($value->type)
            || !(($value->organization ?? null) instanceof stdClass)
            || !is_string($value->organization->slug ?? null)
            || trim($value->organization->slug) === ''
            || !(($value->data ?? null) instanceof stdClass)
        ) {
            throw new InvalidArgumentException('invalid_event');
        }

        /** @var array<string, mixed> $data */
        $data = self::toArray($value->data);
        return new self($value->id, $value->type, $value->organization->slug, $data, $receivedAt);
    }

    public static function validType(string $type): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,63}\z/', $type) === 1;
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getOrganizationSlug(): string
    {
        return $this->organizationSlug;
    }

    public function hasCampaign(): bool
    {
        return array_key_exists('campaign', $this->data);
    }

    public function getCampaign(): ?string
    {
        $campaign = $this->data['campaign'] ?? null;
        return is_string($campaign) ? $campaign : null;
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        return $this->data;
    }

    public function get(string $path): mixed
    {
        $value = $this->data;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return $value;
    }

    public function getReceivedAt(): DateTimeImmutable
    {
        return $this->receivedAt;
    }

    private static function toArray(mixed $value): mixed
    {
        return is_array($value) || $value instanceof stdClass
            ? array_map(self::toArray(...), (array) $value)
            : $value;
    }
}
