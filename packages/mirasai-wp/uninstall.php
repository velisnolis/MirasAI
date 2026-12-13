<?php

/**
 * Drops the layout snapshot table and its schema option, on every site of a multisite network.
 */

declare(strict_types=1);

if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

require_once __DIR__ . '/src/Tool/LayoutSnapshotMath.php';
require_once __DIR__ . '/src/Tool/LayoutSnapshotStore.php';

require_once __DIR__ . '/src/Mcp/ClientStore.php';

function mirasai_uninstall_site(): void
{
    global $wpdb;
    $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like('mirasai_change_').'%'));
    $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like('mirasai_oauth_').'%'));
    foreach (\Mirasai\WordPress\Mcp\ClientStore::ids() as $id) {
        \Mirasai\WordPress\Mcp\ClientStore::save($id, []);
    }
    \Mirasai\WordPress\Tool\LayoutSnapshotStore::uninstallSite();
}

if (is_multisite()) {
    global $wpdb;
    $wpdb->query($wpdb->prepare("DELETE FROM $wpdb->options WHERE option_name LIKE %s", $wpdb->esc_like('mirasai_change_').'%'));
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
        switch_to_blog((int) $siteId);
        mirasai_uninstall_site();
        restore_current_blog();
    }
} else {
    mirasai_uninstall_site();
}
