<?php

declare(strict_types=1);

use Fame\WordPress\Lahjoitukset\Webhooks\Config;
use Fame\WordPress\Lahjoitukset\Webhooks\Store;

defined('WP_UNINSTALL_PLUGIN') || exit;

require_once __DIR__ . '/src/Webhooks/Config.php';
require_once __DIR__ . '/src/Webhooks/Store.php';

$deleteWebhookData = static function (): void {
    wp_clear_scheduled_hook(Store::CLEANUP_HOOK);
    (new Store())->drop();
    foreach ([Config::ENABLED, Config::SECRET, Config::CAMPAIGNS, Config::INCLUDE_UNCAMPAIGNED] as $option) {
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
