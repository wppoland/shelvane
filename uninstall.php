<?php
/**
 * Removes the settings. Orders are not touched: archived orders keep their status and their stored previous status.
 *
 * existing-checked: shelvane.php register_deactivation_hook - deactivation must keep the settings, uninstall drops them.
 *
 * @package Shelvane
 */

defined('WP_UNINSTALL_PLUGIN') || exit;

foreach (['shelvane_auto', 'shelvane_days', 'shelvane_statuses'] as $shelvane_option) {
    delete_option($shelvane_option);
}
