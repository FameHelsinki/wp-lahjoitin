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
    private bool $registrationFailed = false;

    /** @param callable(Event): mixed $listener */
    public function listen(string $type, string $name, callable $listener): void
    {
        if ($this->registrationFailed) {
            return;
        }
        if (($type !== '*' && !Event::validType($type))
            || preg_match('/\A[a-z][a-z0-9_.]{0,63}\z/', $name) !== 1
            || isset($this->listeners[$type][$name])
        ) {
            // Registration runs on every WordPress request. Never run a partial set of listeners.
            $this->listeners = [];
            $this->registrationFailed = true;
            return;
        }
        $this->listeners[$type][$name] = $listener;
    }

    public function registrationFailed(): bool
    {
        return $this->registrationFailed;
    }

    /** @return array<string, callable(Event): mixed> */
    public function listenersFor(string $type): array
    {
        return array_replace($this->listeners['*'] ?? [], $this->listeners[$type] ?? []);
    }

    /** @return array<string, list<string>> */
    public function registered(): array
    {
        return array_map(array_keys(...), $this->listeners);
    }
}
