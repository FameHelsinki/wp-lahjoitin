<?php

declare(strict_types=1);

namespace Fame\WordPress\Lahjoitukset\Webhooks;

use Fame\WordPress\Lahjoitukset\Attributes\Action;
use Fame\WordPress\Lahjoitukset\ComponentInterface;
use Fame\WordPress\Lahjoitukset\DI\ContainerInjectionInterface;
use Fame\WordPress\Lahjoitukset\Settings;
use Psr\Container\ContainerInterface;

/** Connects the receiver and its listener registry to WordPress. */
final class Component implements ComponentInterface, ContainerInjectionInterface
{
    private Config $config;
    private Registry $registry;
    private Store $store;
    private Receiver $receiver;

    public function __construct(Settings $settings)
    {
        $this->config = new Config($settings);
        $this->registry = new Registry();
        $this->store = new Store();
        $this->receiver = new Receiver($this->config, $this->registry, $this->store);
        $settings->setWebhookAdmin(new Admin($this->config, $this->registry, $this->store));
        (new Cli($this->config, $this->registry, $this->store))->register();
    }

    public static function create(ContainerInterface $container): self
    {
        return new self($container->get(Settings::class));
    }

    #[Action('init')]
    public function initialize(): void
    {
        if ($this->config->enabled()) {
            do_action('fame_lahjoitukset_webhooks/register', $this->registry);
        }

        if ($this->store->hasStorage() && !wp_next_scheduled(Store::CLEANUP_HOOK)) {
            wp_schedule_event(time() + DAY_IN_SECONDS, 'daily', Store::CLEANUP_HOOK);
        }
    }

    #[Action('rest_api_init')]
    public function registerRoute(): void
    {
        $this->receiver->register();
    }

    #[Action(Store::CLEANUP_HOOK)]
    public function cleanup(): void
    {
        if (!$this->store->cleanup()) {
            error_log('Lahjoitin Webhooks: receipt_cleanup_failed');
        }
    }
}
