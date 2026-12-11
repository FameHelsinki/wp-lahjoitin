<?php

declare(strict_types=1);

use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use Fame\WordPress\Lahjoitukset\Webhooks\Runner;
use Fame\WordPress\Lahjoitukset\Webhooks\Store;

defined('WP_UNINSTALL_PLUGIN') || exit;

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    foreach (['Config', 'Runner', 'Store'] as $class) {
        require_once __DIR__ . '/src/Webhooks/' . $class . '.php';
    }
}

$schedulerWasLoaded = class_exists(ActionScheduler::class, false);
Runner::loadScheduler();
if (!$schedulerWasLoaded
    && class_exists(ActionScheduler::class, false)
    && !(function_exists('as_supports') && as_supports('uninstall_bootstrap'))
) {
    // Older versions bootstrap a loopback dispatcher that cannot run after WP deletes this library.
    $runner = ActionScheduler::runner();
    if (method_exists($runner, 'unhook_dispatch_async_request')) {
        $runner->unhook_dispatch_async_request();
    }
}

$deleteWebhookData = static function (): void {
    if (Runner::schedulerReady()) {
        as_unschedule_all_actions('', [], Runner::GROUP);
        do {
            $ids = as_get_scheduled_actions(['group' => Runner::GROUP, 'per_page' => 100], 'ids');
            foreach ($ids as $id) {
                ActionScheduler::store()->delete_action($id);
            }
        } while (count($ids) === 100);
    }

    (new Store())->drop();
    foreach ([
        Config::ENABLED, Config::SECRET, Config::CAMPAIGNS, Config::INCLUDE_UNCAMPAIGNED,
        Config::EVENT_TYPES, Config::LOG_DAYS,
    ] as $option) {
        delete_option($option);
    }
};

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $id) {
        switch_to_blog((int) $id);
        try {
            $deleteWebhookData();
        } finally {
            restore_current_blog();
        }
    }
} else {
    $deleteWebhookData();
}
