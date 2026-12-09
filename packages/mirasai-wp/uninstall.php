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

if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
        switch_to_blog((int) $siteId);
        \Mirasai\WordPress\Tool\LayoutSnapshotStore::uninstallSite();
        restore_current_blog();
    }
} else {
    \Mirasai\WordPress\Tool\LayoutSnapshotStore::uninstallSite();
}
