<?php

declare(strict_types=1);

use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use Fame\WordPress\Lahjoitukset\Webhooks\DatabaseConnection;
use Fame\WordPress\Lahjoitukset\Webhooks\Runner;
use Fame\WordPress\Lahjoitukset\Webhooks\Store;

defined('WP_UNINSTALL_PLUGIN') || exit;

if (is_file(__DIR__ . '/vendor/autoload.php')) {
    require_once __DIR__ . '/vendor/autoload.php';
} else {
    foreach (['Config', 'DatabaseConnection', 'Runner', 'Store'] as $class) {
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

/** @return list<int>|null Group IDs, or null if the scheduler could not list them. */
$readActionPage = static function (int $offset): ?array {
    global $wpdb;
    for ($attempt = 0; $attempt < 3; ++$attempt) {
        // HybridStore can query two stores. A later successful query clears last_error.
        $errorsBefore = count($GLOBALS['EZSQL_ERROR'] ?? []);
        try {
            $ids = as_get_scheduled_actions([
                'group' => Runner::GROUP,
                'per_page' => 100,
                'offset' => $offset,
                'orderby' => 'action_id',
                'order' => 'ASC',
            ], 'ids');
        } catch (Exception) {
            continue;
        }
        if (is_array($ids) && $wpdb->last_error === '' && count($GLOBALS['EZSQL_ERROR'] ?? []) === $errorsBefore) {
            return array_map('intval', $ids);
        }
    }
    return null;
};

$deleteScheduledActions = static function (bool $checkSchedulerTable) use ($readActionPage): bool {
    global $wpdb;
    $store = ActionScheduler::store();
    // On multisite, loading the scheduler on one site does not install its tables on every site.
    if ($checkSchedulerTable
        && ($store instanceof ActionScheduler_DBStore || $store instanceof ActionScheduler_HybridStore)
    ) {
        $table = $wpdb->prefix . ActionScheduler_StoreSchema::ACTIONS_TABLE;
        $existing = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        if ($existing === null && $wpdb->last_error === '') {
            return true;
        }
    }

    for ($pass = 0; $pass < 3; ++$pass) {
        $offset = 0;
        $ids = $readActionPage($offset);
        while ($ids !== null && $ids !== []) {
            foreach ($ids as $id) {
                try {
                    $store->delete_action($id);
                } catch (Exception) {
                    // A concurrent deletion can also throw. The next group read verifies the result.
                }
            }

            // HybridStore can return normally without deleting an action. Verify even a short final page.
            $next = $readActionPage($offset);
            if ($next === null) {
                return false;
            }
            $survivors = count(array_intersect($ids, $next));
            if ($survivors > 0) {
                // Leave these actions for the next pass and keep removing the rest of the group.
                $offset += $survivors;
                $next = $readActionPage($offset);
            }
            $ids = $next;
        }
        if ($ids === null) {
            return false;
        }
        if ($offset === 0) {
            return true;
        }
    }

    return $readActionPage(0) === [];
};

$deleteWebhookData = static function () use ($deleteScheduledActions): void {
    global $wpdb;
    // Delete stored events and the signing secret before the scheduler history,
    // so a scheduler error cannot leave them behind.
    $store = new Store();
    $checkSchedulerTable = is_multisite() && !$store->hasStorage();
    $store->drop();
    foreach ([
        Config::ENABLED, Config::SECRET, Config::CAMPAIGNS, Config::INCLUDE_UNCAMPAIGNED,
        Config::EVENT_TYPES, Config::LOG_DAYS,
    ] as $option) {
        delete_option($option);
    }

    if (!Runner::schedulerReady()) {
        return;
    }
    $clean = DatabaseConnection::withPrimaryReads($wpdb, static fn (): bool => $deleteScheduledActions($checkSchedulerTable));
    if (!$clean) {
        error_log('Lahjoitin Webhooks: scheduled_action_delete_failed');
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
