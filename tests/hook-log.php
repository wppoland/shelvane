<?php
/**
 * wp-env helper, mapped as a mu-plugin by .wp-env.override.json: counts, per request, every hook another plugin
 * would use to react to an order status change or an order save, and every webhook delivery WooCommerce queues.
 * The integration check reads $GLOBALS['shelvane_hooks'].
 *
 * existing-checked: tests/mail-log.php - that helper logs wp_mail() only; hook counts are a separate concern.
 *
 * @package Shelvane
 */

$GLOBALS['shelvane_hooks'] = [];

add_action(
    'all',
    static function ($hook): void {
        $watched = ['woocommerce_update_order', 'woocommerce_before_order_object_save', 'woocommerce_after_order_object_save', 'woocommerce_order_edit_status', 'woocommerce_webhook_process_delivery'];
        if (is_string($hook) && (str_starts_with($hook, 'woocommerce_order_status_') || in_array($hook, $watched, true))) {
            $GLOBALS['shelvane_hooks'][$hook] = ($GLOBALS['shelvane_hooks'][$hook] ?? 0) + 1;
        }
    }
);
