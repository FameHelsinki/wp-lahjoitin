<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

/**
 * Maps event types and stable listener names to callbacks registered by extensions.
 */
final class Registry
{
    /** @var array<string, array<string, callable(Event): mixed>> */
    private array $listeners = [];

    /** @param callable(Event): mixed $listener */
    public function listen(string $type, string $name, callable $listener): void
    {
        if (($type !== '*' && !Event::validType($type))
            || preg_match('/\A[a-z][a-z0-9_.]{0,63}\z/', $name) !== 1
        ) {
            throw new \InvalidArgumentException('Invalid Lahjoitin webhook listener name or event type.');
        }
        if (isset($this->listeners[$type][$name])) {
            throw new \InvalidArgumentException('This Lahjoitin webhook listener is already registered.');
        }
        $this->listeners[$type][$name] = $listener;
    }

    /** @return array<string, callable(Event): mixed> */
    public function listenersFor(string $type): array
    {
        return array_replace($this->listeners['*'] ?? [], $this->listeners[$type] ?? []);
    }

    /** @return list<string> */
    public function jobNamesFor(string $type): array
    {
        $names = array_keys($this->listenersFor($type));
        if (has_action('fame_lahjoitukset_webhooks/received') !== false
            || has_action('fame_lahjoitukset_webhooks/received/' . $type) !== false
        ) {
            $names[] = Runner::OBSERVER;
        }
        return $names;
    }

    /** @return array<string, list<string>> */
    public function registered(): array
    {
        return array_map(array_keys(...), $this->listeners);
    }
}
