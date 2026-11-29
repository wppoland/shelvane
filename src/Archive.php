<?php
/**
 * The Archived order statuses (one per archivable status): registration, the status lists WooCommerce reads, silent
 * status writes, what reports and the customer see, the batched jobs, the 0.1.0 migration and the deactivation restore.
 *
 * existing-checked: woocommerce ListTable::set_status_args and WC_Admin_List_Table_Orders::query_filters - both
 * already leave out statuses registered with show_in_admin_all_list false, so the "All" view needs no code here.
 *
 * @package Shelvane
 */

declare(strict_types=1);

namespace Shelvane;

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Caches\OrderCountCache;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

defined('ABSPATH') || exit;

final class Archive
{
    public const DAILY_HOOK = 'shelvane_daily';
    public const BATCH_HOOK = 'shelvane_batch';
    public const GROUP      = 'shelvane';

    /** Data version: 0.1.1 split the one 0.1.0 status by the status the order came from. */
    private const DB        = '0.1.1';
    private const DB_OPTION = 'shelvane_db';

    public static function register(): void
    {
        if (get_option(self::DB_OPTION) !== self::DB) {
            self::migrate();
        }

        add_action('init', [self::class, 'registerStatus']);
        add_filter('wc_order_statuses', [self::class, 'addStatus']);
        add_action('woocommerce_order_status_changed', [self::class, 'rememberFrom'], 5, 4);

        // Wherever WooCommerce lists a status, the archive status of that status counts the same.
        add_filter('woocommerce_order_is_paid_statuses', [self::class, 'withTwins']);
        add_filter('woocommerce_reports_order_statuses', [self::class, 'withTwins']);
        add_filter('woocommerce_reports_get_order_report_data_args', [self::class, 'reportArgs']);
        // Personal data retention trashes or anonymises by one status; the archived orders of that status go too.
        foreach (['woocommerce_trash_cancelled_orders_query_args', 'woocommerce_anonymize_refunded_orders_query_args', 'woocommerce_anonymize_completed_orders_query_args'] as $hook) {
            add_filter($hook, [self::class, 'retentionArgs']);
        }

        // Analytics stores the status the order had before it was archived.
        add_filter('woocommerce_analytics_update_order_stats_data', [self::class, 'statsData'], 10, 2);
        add_action('woocommerce_analytics_update_order_stats', [self::class, 'refundStats']);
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
        foreach (Selection::TWINS as $twin) {
            register_post_status(
                'wc-' . $twin,
                [
                    'label'                     => _x('Archived', 'Order status', 'shelvane'),
                    'public'                    => false,
                    'exclude_from_search'       => false,
                    'show_in_admin_all_list'    => false,
                    // One "Archived" view lists all three; Admin sums the count and widens the query.
                    'show_in_admin_status_list' => $twin === Selection::STATUS,
                    /* translators: %s: number of orders */
                    'label_count'               => _n_noop('Archived <span class="count">(%s)</span>', 'Archived <span class="count">(%s)</span>', 'shelvane'),
                ]
            );
        }
    }

    /**
     * @param array<string, string> $statuses Order statuses.
     * @return array<string, string>
     */
    public static function addStatus(array $statuses): array
    {
        foreach (Selection::TWINS as $twin) {
            $statuses['wc-' . $twin] = _x('Archived', 'Order status', 'shelvane');
        }
        return $statuses;
    }

    /**
     * @param mixed $statuses Status list; legacy Reports pass false for "any status", which must stay false.
     * @return mixed
     */
    public static function withTwins(mixed $statuses): mixed
    {
        return is_array($statuses) ? Selection::withTwins($statuses) : $statuses;
    }

    /**
     * Legacy Reports: refunds are selected by their parent's status, which only this filter reaches.
     *
     * @param mixed $args Report query arguments.
     * @return mixed
     */
    public static function reportArgs(mixed $args): mixed
    {
        if (is_array($args)) {
            foreach (['order_status', 'parent_order_status'] as $key) {
                if (! empty($args[$key]) && is_array($args[$key])) {
                    $args[$key] = Selection::withTwins($args[$key]);
                }
            }
        }
        return $args;
    }

    /**
     * @param mixed $args wc_get_orders() arguments of a retention job.
     * @return mixed
     */
    public static function retentionArgs(mixed $args): mixed
    {
        if (is_array($args) && ! empty($args['status'])) {
            $args['status'] = Selection::withTwins((array) $args['status']);
        }
        return $args;
    }

    /**
     * Status changes Shelvane did not make (the order screen, REST, the opt-in hook path): an archive status that
     * does not match the order's status is corrected, a move in from a status with no archive status of its own
     * keeps that status in meta, and a move out drops it.
     */
    public static function rememberFrom(mixed $id, mixed $from, mixed $to, mixed $order): void
    {
        if (! $order instanceof WC_Order || $from === $to) {
            return;
        }
        $from = (string) $from;
        $to   = (string) $to;
        if (Selection::isTwin($to)) {
            $right = Selection::isTwin($from) ? $from : Selection::twinFor($from);
            if ($right === null) {
                $order->update_meta_data(Selection::FROM_META, $from);
                $order->save_meta_data();
            } elseif ($right !== $to) {
                self::write([$order->get_id() => $right], '', false, false);
            }
        } elseif (Selection::isTwin($from)) {
            $order->delete_meta_data(Selection::FROM_META);
            $order->save_meta_data();
        }
    }

    /** The status an archived order counts as; the real status for any other order. */
    public static function effectiveStatus(WC_Order $order): string
    {
        $status = $order->get_status();
        if (! Selection::isTwin($status)) {
            return $status;
        }
        return Selection::restoreTo((string) $order->get_meta(Selection::FROM_META), array_keys(wc_get_order_statuses()), $status);
    }

    /** Archives one order. The order object passed in is stale afterwards: load it again to read the new status. */
    public static function archive(WC_Order $order, bool $manual): bool
    {
        $twin = Selection::twinFor($order->get_status());
        if ($twin === null) {
            return false;
        }
        $note = __('Archived by Shelvane.', 'shelvane');
        if (self::fireHooks($order)) {
            self::quietly($order, $twin, $note, $manual);
        } else {
            self::write([$order->get_id() => $twin], $note, $manual, false);
        }
        return true;
    }

    /** Restores one order. The order object passed in is stale afterwards: load it again to read the new status. */
    public static function restore(WC_Order $order, bool $manual): bool
    {
        if (! Selection::isTwin($order->get_status())) {
            return false;
        }
        $to   = self::effectiveStatus($order);
        $note = __('Restored from the archive by Shelvane.', 'shelvane');
        if (! self::fireHooks($order)) {
            self::write([$order->get_id() => $to], $note, $manual, true);
            return true;
        }
        $completed = $order->get_date_completed();
        self::quietly($order, $to, $note, $manual);
        if ($completed !== null && $order->get_date_completed()?->getTimestamp() !== $completed->getTimestamp()) {
            // WooCommerce stamps "now" on every move into completed; the order was completed back then.
            $order->set_date_completed($completed->getTimestamp());
            $order->save();
        }
        return true;
    }

    /**
     * By default archive and restore are not status changes for other code: no status hooks, no order save, so no
     * webhook, ERP sync, stock or mail reacts. Return true to make them ordinary (mail-free) status changes.
     */
    private static function fireHooks(WC_Order $order): bool
    {
        return (bool) apply_filters('shelvane/fire_status_hooks', false, $order);
    }

    /**
     * The opt-in path: a real status change with no email. WooCommerce's own transactional mail is unhooked for the
     * two status actions this change fires (sent or deferred alike), and any wp_mail() during the save is refused.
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
     * Writes new statuses straight to the order tables (HPOS and posts, so the sync copy stays equal), adds the order
     * note and clears the caches that hold order objects and status counts. Nothing else changes: no modified date,
     * no hooks, and the wc_order_stats row keeps the status the order had.
     *
     * @param array<int, string> $targets Order id to new status, without wc-.
     */
    public static function write(array $targets, string $note, bool $manual, bool $dropFrom): void
    {
        global $wpdb;
        if ($targets === []) {
            return;
        }
        $orders = self::ordersTable();
        $byTo   = [];
        foreach ($targets as $id => $to) {
            $byTo['wc-' . Selection::unprefix($to)][] = (int) $id;
        }
        // phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared -- $in is a list of ints, $rows are prepared rows; caches are cleared below.
        foreach ($byTo as $status => $ids) {
            $in = implode(',', $ids);
            if ($orders !== null) {
                $wpdb->query($wpdb->prepare("UPDATE %i SET status = %s WHERE type = 'shop_order' AND id IN ($in)", $orders, $status));
            }
            $wpdb->query($wpdb->prepare("UPDATE %i SET post_status = %s WHERE post_type = 'shop_order' AND ID IN ($in)", $wpdb->posts, $status));
        }
        $ids = array_map('intval', array_keys($targets));
        $in  = implode(',', $ids);
        if ($dropFrom) {
            if ($orders !== null) {
                $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE meta_key = %s AND order_id IN ($in)", $orders . '_meta', Selection::FROM_META));
            }
            $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE meta_key = %s AND post_id IN ($in)", $wpdb->postmeta, Selection::FROM_META));
        }
        if ($note !== '') {
            $user   = $manual ? wp_get_current_user() : null;
            $author = $user !== null && $user->exists() ? $user->display_name : 'WooCommerce';
            $email  = $user !== null && $user->exists() ? $user->user_email : 'woocommerce@' . (string) wp_parse_url(home_url(), PHP_URL_HOST);
            $rows   = [];
            foreach ($ids as $id) {
                $rows[] = $wpdb->prepare('(%d, %s, %s, %s, %s, %s, %s, %s, %s)', $id, $author, $email, current_time('mysql'), current_time('mysql', true), $note, '1', 'WooCommerce', 'order_note');
            }
            $wpdb->query("INSERT INTO {$wpdb->comments} (comment_post_ID, comment_author, comment_author_email, comment_date, comment_date_gmt, comment_content, comment_approved, comment_agent, comment_type) VALUES " . implode(',', $rows));
            wp_cache_set_comments_last_changed();
            delete_transient('wc_count_comments');
        }
        // phpcs:enable
        self::flush($ids);
    }

    /** @param array<int> $ids Order ids. */
    private static function flush(array $ids): void
    {
        foreach ($ids as $id) {
            clean_post_cache($id);
        }
        if (function_exists('wc_get_container')) {
            $container = wc_get_container();
            if (class_exists(OrderCache::class)) {
                $cache = $container->get(OrderCache::class);
                foreach ($ids as $id) {
                    $cache->remove($id);
                }
            }
            if (class_exists(OrdersTableDataStore::class)) {
                $container->get(OrdersTableDataStore::class)->clear_cached_data($ids);
            }
        }
        if (class_exists(OrderCountCache::class)) {
            (new OrderCountCache())->flush('shop_order');
        }
        wp_cache_delete(_count_posts_cache_key('shop_order'), 'counts');
        wp_cache_delete(_count_posts_cache_key('shop_order', 'readable'), 'counts');
    }

    /** The HPOS orders table when it exists (written whenever it does, so a synced copy keeps up), else null. */
    private static function ordersTable(): ?string
    {
        global $wpdb;
        static $tables = [];
        $name = $wpdb->prefix . 'wc_orders';
        if (! array_key_exists($name, $tables)) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- one schema lookup per site and request.
            $tables[$name] = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($name))) === $name ? $name : null;
        }
        return $tables[$name];
    }

    /** Whether HPOS holds the orders; read from the option so it also works while WooCommerce is inactive. */
    private static function hpos(): bool
    {
        return class_exists(OrderUtil::class)
            ? OrderUtil::custom_orders_table_usage_is_enabled()
            : get_option('woocommerce_custom_orders_table_enabled') === 'yes' && self::ordersTable() !== null;
    }

    /**
     * Up to SQL_LIMIT orders in the given statuses from the table that holds the orders, with the stored previous
     * status, oldest first.
     *
     * @param array<string> $statuses Statuses with wc-.
     * @param array<string> $from     Only orders whose stored previous status is one of these; empty for any.
     * @return array<int, array{status: string, from: string}>
     */
    private static function page(array $statuses, array $from = []): array
    {
        global $wpdb;
        $hpos  = self::hpos();
        $sIn   = implode(',', array_fill(0, count($statuses), '%s'));
        $join  = $from === [] ? 'LEFT JOIN' : 'INNER JOIN';
        $fIn   = $from === [] ? '' : ' AND m.meta_value IN (' . implode(',', array_fill(0, count($from), '%s')) . ')';
        $sql   = $hpos
            ? "SELECT o.id AS id, o.status AS status, m.meta_value AS from_status FROM %i o $join %i m ON m.order_id = o.id AND m.meta_key = %s$fIn WHERE o.type = 'shop_order' AND o.status IN ($sIn) ORDER BY o.id LIMIT %d"
            : "SELECT o.ID AS id, o.post_status AS status, m.meta_value AS from_status FROM %i o $join %i m ON m.post_id = o.ID AND m.meta_key = %s$fIn WHERE o.post_type = 'shop_order' AND o.post_status IN ($sIn) ORDER BY o.ID LIMIT %d";
        $args  = $hpos ? [$wpdb->prefix . 'wc_orders', $wpdb->prefix . 'wc_orders_meta'] : [$wpdb->posts, $wpdb->postmeta];
        $args  = [...$args, Selection::FROM_META, ...$from, ...$statuses, Selection::SQL_LIMIT];
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- only placeholders and fixed SQL keywords are interpolated.
        $rows  = (array) $wpdb->get_results($wpdb->prepare($sql, $args), ARRAY_A);
        $page  = [];
        foreach ($rows as $row) {
            $page[(int) $row['id']] = ['status' => (string) $row['status'], 'from' => (string) ($row['from_status'] ?? '')];
        }
        return $page;
    }

    /**
     * Restores every archived order of this site in SQL batches of SQL_LIMIT, with no hooks: used on deactivation,
     * when WooCommerce would otherwise stop listing them. Returns the number of orders restored.
     */
    public static function restoreEverything(): int
    {
        $registered = array_keys(function_exists('wc_get_order_statuses') ? wc_get_order_statuses() : []);
        $registered = array_merge($registered, ['wc-pending', 'wc-processing', 'wc-on-hold', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-failed']);
        $statuses   = array_map(static fn(string $t): string => 'wc-' . $t, array_values(Selection::TWINS));
        $note       = __('Restored from the archive by Shelvane when the plugin was deactivated.', 'shelvane');
        $done       = 0;
        $last       = null;
        while (($page = self::page($statuses)) !== []) {
            if (array_key_first($page) === $last) {
                break; // A batch that changed nothing would repeat forever.
            }
            $last    = array_key_first($page);
            $targets = [];
            foreach ($page as $id => $row) {
                $targets[$id] = Selection::restoreTo($row['from'], $registered, $row['status']);
            }
            self::write($targets, $note, false, true);
            $done += count($targets);
        }
        return $done;
    }

    /** How many orders are archived now, from WooCommerce's cached status counts. */
    public static function count(): int
    {
        $counts = class_exists(OrderUtil::class) ? OrderUtil::get_count_for_type('shop_order') : [];
        $total  = 0;
        foreach (Selection::TWINS as $twin) {
            $total += (int) ($counts['wc-' . $twin] ?? 0);
        }
        return $total;
    }

    /**
     * 0.1.0 kept cancelled and refunded orders under wc-shelved, now the archive status of completed orders only.
     * Moves them to their own archive status in SQL batches, then drops the cached totals that read paid statuses.
     */
    private static function migrate(): void
    {
        $last = null;
        while (($page = self::page(['wc-' . Selection::STATUS], ['cancelled', 'refunded', 'wc-cancelled', 'wc-refunded'])) !== []) {
            if (array_key_first($page) === $last) {
                break;
            }
            $last    = array_key_first($page);
            $targets = [];
            foreach ($page as $id => $row) {
                $targets[$id] = (string) Selection::twinFor($row['from']);
            }
            self::write($targets, '', false, false);
        }
        global $wpdb;
        delete_metadata('user', 0, 'wc_money_spent_' . rtrim($wpdb->get_blog_prefix(), '_'), '', true);
        if (class_exists(\WC_Cache_Helper::class)) {
            \WC_Cache_Helper::get_transient_version('orders', true);
        }
        update_option(self::DB_OPTION, self::DB, false);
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
        if ($order instanceof WC_Order && Selection::isTwin($order->get_status())) {
            $data['status'] = 'wc-' . self::effectiveStatus($order);
        }
        return $data;
    }

    /**
     * A refund row takes its parent's status after the data filter has run, so a refund imported while the parent
     * is archived would read the archive status. Rewrite it to the parent's previous status (one row, by key).
     */
    public static function refundStats(mixed $id): void
    {
        global $wpdb;
        $refund = wc_get_order((int) $id);
        $parent = $refund instanceof \WC_Order_Refund ? wc_get_order($refund->get_parent_id()) : null;
        if (! $parent instanceof WC_Order || ! Selection::isTwin($parent->get_status())) {
            return;
        }
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- WooCommerce writes this lookup table the same way.
        $wpdb->update($wpdb->prefix . 'wc_order_stats', ['status' => 'wc-' . self::effectiveStatus($parent)], ['order_id' => (int) $id], ['%s'], ['%d']);
    }

    public static function downloadPermitted(mixed $permitted, mixed $order): bool
    {
        if ($order instanceof WC_Order && Selection::isTwin($order->get_status())) {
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
        if (! $order instanceof WC_Order || ! Selection::isTwin($order->get_status())) {
            return $text;
        }
        return str_replace(
            '<mark class="order-status">' . wc_get_order_status_name($order->get_status()) . '</mark>',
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
