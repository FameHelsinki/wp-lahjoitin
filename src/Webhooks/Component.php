<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Fame\WordPress\Lahjoitukset\Attributes\Action;
use Fame\WordPress\Lahjoitukset\ComponentInterface;
use Fame\WordPress\Lahjoitukset\DI\ContainerInjectionInterface;
use Fame\WordPress\Lahjoitukset\Settings;
use Psr\Container\ContainerInterface;

/**
 * Connects the webhook services to WordPress settings, REST routes and background hooks.
 */
final class Component implements ComponentInterface, ContainerInjectionInterface
{
    private Config $config;
    private Registry $registry;
    private Store $store;
    private Runner $runner;
    private Receiver $receiver;

    public function __construct(Settings $settings)
    {
        $this->config = new Config($settings);
        $this->registry = new Registry();
        $this->store = new Store();
        $this->runner = new Runner($this->config, $this->registry, $this->store);
        $this->receiver = new Receiver($this->config, $this->registry, $this->store, $this->runner);

        if ($this->config->enabled() || $this->store->hasStorage()) {
            Runner::loadScheduler();
        }

        $settings->setWebhookAdmin(new Admin($this->config, $this->registry, $this->store, $this->runner));
        (new Cli($this->config, $this->registry, $this->store, $this->runner))->register();
        add_action(Runner::RUN, [$this, 'runListener'], 10, 2);
        add_action(Runner::RECORD, [$this->runner, 'recordResult'], 10, 7);
        add_action(Runner::REPAIR, [$this->runner, 'repair']);
        add_action(Runner::CLEANUP, [$this->runner, 'cleanup']);
    }

    public static function create(ContainerInterface $container): self
    {
        return new self($container->get(Settings::class));
    }

    #[Action('init')]
    public function initialize(): void
    {
        $enabled = $this->config->enabled();
        if ($enabled) {
            do_action('fame_lahjoitukset_webhooks/register', $this->registry);
        }

        if (($enabled || $this->store->hasStorage()) && $this->store->install()) {
            $this->runner->ensureScheduled();
        }
    }

    #[Action('rest_api_init')]
    public function registerRoute(): void
    {
        $this->receiver->register();
    }

    public function runListener(int $rowId, string $listener): void
    {
        $code = $this->runner->run($rowId, $listener);
        if ($code !== null) {
            // Action Scheduler will record this attempt using the fixed error code.
            throw new \RuntimeException('Lahjoitin Webhooks: ' . $code);
        }
    }
}
