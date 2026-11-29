<?php
/**
 * Removes the settings. Orders are not touched here: deactivation, which always runs first, already restored them.
 *
 * existing-checked: shelvane.php register_deactivation_hook - deactivation must keep the settings, uninstall drops them.
 *
 * @package Shelvane
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

foreach (['shelvane_auto', 'shelvane_days', 'shelvane_statuses', 'shelvane_db'] as $shelvane_option) {
    delete_option($shelvane_option);
}
