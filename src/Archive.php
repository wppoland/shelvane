<?php
/**
 * The Archived order status: registration, the stored previous status, silent status changes, what reports and
 * the customer see, and the batched auto-archive and restore-all jobs.
 *
 * existing-checked: woocommerce ListTable::set_status_args and WC_Admin_List_Table_Orders::query_filters - both
 * already leave out statuses registered with show_in_admin_all_list false, so the "All" view needs no code here.
 *
 * @package Shelvane
 */

declare(strict_types=1);

namespace Shelvane;

use WC_Order;

defined('ABSPATH') || exit;

final class Archive
{
    public const DAILY_HOOK = 'shelvane_daily';
    public const BATCH_HOOK = 'shelvane_batch';
    public const GROUP      = 'shelvane';

    public static function register(): void
    {
        add_action('init', [self::class, 'registerStatus']);
        add_filter('wc_order_statuses', [self::class, 'addStatus']);
        add_action('woocommerce_order_status_changed', [self::class, 'rememberFrom'], 5, 4);

        // Reports and payment checks read the status the order had before it was archived.
        add_filter('woocommerce_analytics_update_order_stats_data', [self::class, 'statsData'], 10, 2);
        add_action('woocommerce_analytics_update_order_stats', [self::class, 'refundStats']);
        add_filter('woocommerce_order_is_paid', [self::class, 'isPaid'], 10, 2);
        add_filter('woocommerce_order_is_download_permitted', [self::class, 'downloadPermitted'], 10, 2);

        // The customer sees the status the order had, not "Archived".
        add_action('woocommerce_my_account_my_orders_column_order-status', [self::class, 'accountColumn']);
        add_filter('woocommerce_order_details_status', [self::class, 'detailsStatus'], 10, 2);

        add_action(self::DAILY_HOOK, [self::class, 'daily']);
        add_action(self::BATCH_HOOK, [self::class, 'batch']);
        add_action('add_option_shelvane_auto', [self::class, 'syncSchedule']);
        add_action('update_option_shelvane_auto', [self::class, 'syncSchedule']);
    }

    public static function registerStatus(): void
    {
        register_post_status(
            'wc-' . Selection::STATUS,
            [
                'label'                     => _x('Archived', 'Order status', 'shelvane'),
                'public'                    => false,
                'exclude_from_search'       => false,
                'show_in_admin_all_list'    => false,
                'show_in_admin_status_list' => true,
                /* translators: %s: number of orders */
                'label_count'               => _n_noop('Archived <span class="count">(%s)</span>', 'Archived <span class="count">(%s)</span>', 'shelvane'),
            ]
        );
    }

    /**
     * @param array<string, string> $statuses Order statuses.
     * @return array<string, string>
     */
    public static function addStatus(array $statuses): array
    {
        $statuses['wc-' . Selection::STATUS] = _x('Archived', 'Order status', 'shelvane');
        return $statuses;
    }

    /**
     * Keeps the previous status on any way into Archived (bulk action, order screen, REST, auto-archive) and drops
     * it on the way out.
     */
    public static function rememberFrom(mixed $id, mixed $from, mixed $to, mixed $order): void
    {
        if (! $order instanceof WC_Order || $from === $to) {
            return;
        }
        if ($to === Selection::STATUS) {
            $order->update_meta_data(Selection::FROM_META, (string) $from);
            $order->save_meta_data();
        } elseif ($from === Selection::STATUS) {
            $order->delete_meta_data(Selection::FROM_META);
            $order->save_meta_data();
        }
    }

    /** The status an archived order counts as; the real status for any other order. */
    public static function effectiveStatus(WC_Order $order): string
    {
        if (! $order->has_status(Selection::STATUS)) {
            return $order->get_status();
        }
        return Selection::restoreTo((string) $order->get_meta(Selection::FROM_META), array_keys(wc_get_order_statuses()));
    }

    public static function archive(WC_Order $order, bool $manual): bool
    {
        if (! in_array($order->get_status(), Selection::ARCHIVABLE, true)) {
            return false;
        }
        // Stored before the save, so a stats sync running inside the save already reads it.
        $order->update_meta_data(Selection::FROM_META, $order->get_status());
        self::quietly($order, Selection::STATUS, __('Archived by Shelvane.', 'shelvane'), $manual);
        return true;
    }

    public static function restore(WC_Order $order, bool $manual): bool
    {
        if (! $order->has_status(Selection::STATUS)) {
            return false;
        }
        $completed = $order->get_date_completed();
        self::quietly($order, self::effectiveStatus($order), __('Restored from the archive by Shelvane.', 'shelvane'), $manual);
        if ($completed !== null && $order->get_date_completed()?->getTimestamp() !== $completed->getTimestamp()) {
            // WooCommerce stamps "now" on every move into completed; the order was completed back then.
            $order->set_date_completed($completed->getTimestamp());
            $order->save();
        }
        return true;
    }

    /**
     * Changes the status with no email: WooCommerce's own transactional mail is unhooked for the two status actions
     * this change fires (sent or deferred alike), and any wp_mail() during the save is refused.
     */
    private static function quietly(WC_Order $order, string $to, string $note, bool $manual): void
    {
        $from    = $order->get_status();
        $hooks   = ['woocommerce_order_status_' . $to, 'woocommerce_order_status_' . $from . '_to_' . $to];
        $senders = [['WC_Emails', 'send_transactional_email'], ['WC_Emails', 'queue_transactional_email']];
        $removed = [];
        foreach ($hooks as $hook) {
            foreach ($senders as $sender) {
                $priority = has_action($hook, $sender);
                if ($priority !== false) {
                    remove_action($hook, $sender, $priority);
                    $removed[] = [$hook, $sender, $priority];
                }
            }
        }
        add_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
        try {
            $order->update_status($to, $note, $manual);
        } finally {
            remove_filter('pre_wp_mail', '__return_false', PHP_INT_MAX);
            foreach ($removed as [$hook, $sender, $priority]) {
                add_action($hook, $sender, $priority, 10);
            }
        }
    }

    /**
     * Analytics stores the previous status for an archived order, so totals and status filters do not change.
     *
     * @param array<string, mixed> $data  Row for wc_order_stats.
     * @param mixed                $order Order or refund.
     * @return array<string, mixed>
     */
    public static function statsData(array $data, mixed $order): array
    {
        if ($order instanceof WC_Order && $order->has_status(Selection::STATUS)) {
            $data['status'] = 'wc-' . self::effectiveStatus($order);
        }
        return $data;
    }

    /**
     * A refund row takes its parent's status after the data filter has run, so a refund imported while the parent
     * is archived would read wc-shelved. Rewrite it to the parent's previous status (one row, by primary key).
     */
    public static function refundStats(mixed $id): void
    {
        global $wpdb;
        $refund = wc_get_order((int) $id);
        $parent = $refund instanceof \WC_Order_Refund ? wc_get_order($refund->get_parent_id()) : null;
        if (! $parent instanceof WC_Order || ! $parent->has_status(Selection::STATUS)) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce writes this lookup table the same way.
        $wpdb->update($wpdb->prefix . 'wc_order_stats', ['status' => 'wc-' . self::effectiveStatus($parent)], ['order_id' => (int) $id], ['%s'], ['%d']);
    }

    public static function isPaid(mixed $paid, mixed $order): bool
    {
        if ($order instanceof WC_Order && $order->has_status(Selection::STATUS)) {
            return in_array(self::effectiveStatus($order), wc_get_is_paid_statuses(), true);
        }
        return (bool) $paid;
    }

    public static function downloadPermitted(mixed $permitted, mixed $order): bool
    {
        if ($order instanceof WC_Order && $order->has_status(Selection::STATUS)) {
            return self::effectiveStatus($order) === 'completed';
        }
        return (bool) $permitted;
    }

    /** My account, Orders: core prints the status itself unless this column has an action, so print it for every row. */
    public static function accountColumn(mixed $order): void
    {
        if ($order instanceof WC_Order) {
            echo esc_html(wc_get_order_status_name(self::effectiveStatus($order)));
        }
    }

    /** My account, single order: "... and is currently Archived." reads the previous status instead. */
    public static function detailsStatus(mixed $text, mixed $order): string
    {
        $text = (string) $text;
        if (! $order instanceof WC_Order || ! $order->has_status(Selection::STATUS)) {
            return $text;
        }
        return str_replace(
            '<mark class="order-status">' . wc_get_order_status_name(Selection::STATUS) . '</mark>',
            '<mark class="order-status">' . esc_html(wc_get_order_status_name(self::effectiveStatus($order))) . '</mark>',
            $text
        );
    }

    /** Schedules or removes the daily auto-archive when the setting changes. */
    public static function syncSchedule(): void
    {
        if (! function_exists('as_schedule_recurring_action')) {
            return;
        }
        $on = get_option('shelvane_auto', 'no') === 'yes';
        if ($on && ! as_has_scheduled_action(self::DAILY_HOOK, [], self::GROUP)) {
            as_schedule_recurring_action(time() + 300, DAY_IN_SECONDS, self::DAILY_HOOK, [], self::GROUP);
        } elseif (! $on) {
            as_unschedule_all_actions(self::DAILY_HOOK, [], self::GROUP);
            as_unschedule_all_actions(self::BATCH_HOOK, ['archive'], self::GROUP);
        }
    }

    public static function daily(): void
    {
        self::batch('archive');
    }

    /** One batch of at most 200 orders; queues the next one while full batches keep changing orders. */
    public static function batch(mixed $mode = 'archive'): void
    {
        $mode = $mode === 'restore' ? 'restore' : 'archive';
        $args = $mode === 'restore'
            ? Selection::restoreArgs()
            : Selection::archiveArgs(
                get_option('shelvane_auto', 'no') === 'yes',
                (int) get_option('shelvane_days', 365),
                (array) get_option('shelvane_statuses', ['completed']),
                time()
            );
        if ($args === null) {
            self::syncSchedule();
            return;
        }

        $changed = 0;
        foreach ((array) wc_get_orders($args) as $id) {
            $order = wc_get_order($id);
            if ($order instanceof WC_Order && ($mode === 'restore' ? self::restore($order, false) : self::archive($order, false))) {
                ++$changed;
            }
        }

        // Pending only: as_has_scheduled_action() also counts the batch that is running right now.
        $queued = as_get_scheduled_actions(['hook' => self::BATCH_HOOK, 'args' => [$mode], 'group' => self::GROUP, 'status' => \ActionScheduler_Store::STATUS_PENDING, 'per_page' => 1], 'ids');
        if ($changed === Selection::LIMIT && $queued === []) {
            as_enqueue_async_action(self::BATCH_HOOK, [$mode], self::GROUP);
        }
    }
}
