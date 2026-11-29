<?php
/**
 * Plugin Name:       Shelvane - Order Archive for WooCommerce
 * Plugin URI:        https://plogins.com/shelvane/
 * Description:       Archive old orders without deleting them: an Archived status kept out of the "All" orders view, bulk archive and restore, and an optional daily auto-archive.
 * Version:           0.1.1
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Requires Plugins:  woocommerce
 * Author:            WPPoland
 * Author URI:        https://plogins.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       shelvane
 * Domain Path:       /languages
 * WC requires at least: 10.1
 *
 * existing-checked: plogins-plugins/seekvane/seekvane.php - new plugin with its own repo, nothing to extend.
 *
 * @package Shelvane
 */

declare(strict_types=1);

namespace Shelvane;

defined('ABSPATH') || exit;

const VERSION = '0.1.1';

require_once __DIR__ . '/src/Selection.php';
require_once __DIR__ . '/src/Archive.php';
require_once __DIR__ . '/src/Admin.php';

add_action('before_woocommerce_init', static function (): void {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action('plugins_loaded', static function (): void {
    if (! class_exists('WooCommerce')) {
        return;
    }
    Archive::register();
    if (is_admin()) {
        Admin::register(plugin_basename(__FILE__));
    }
});

// WooCommerce does not list orders in a status it does not know, so deactivation puts every archived order back to
// its previous status (SQL batches, no hooks) and turns auto-archive off. Reactivating archives nothing again.
register_deactivation_hook(__FILE__, static function (bool $network_wide = false): void {
    $run = static function (): void {
        if (function_exists('wc_set_time_limit')) {
            wc_set_time_limit(0);
        }
        Archive::restoreEverything();
        update_option('shelvane_auto', 'no');
        if (function_exists('as_unschedule_all_actions')) {
            as_unschedule_all_actions(Archive::DAILY_HOOK, [], Archive::GROUP);
            as_unschedule_all_actions(Archive::BATCH_HOOK, ['archive'], Archive::GROUP);
            as_unschedule_all_actions(Archive::BATCH_HOOK, ['restore'], Archive::GROUP);
        }
    };
    if (! is_multisite() || ! $network_wide) {
        $run();
        return;
    }
    for ($offset = 0; ($sites = get_sites(['fields' => 'ids', 'number' => 100, 'offset' => $offset])) !== []; $offset += 100) {
        foreach ($sites as $site) {
            switch_to_blog((int) $site);
            $run();
            restore_current_blog();
        }
    }
});
