<?php
/**
 * Integration check in the active order datastore: archive, restore, the "All" view, auto-archive, Analytics rows,
 * the status lists WooCommerce reads (paid, legacy reports, total spent, bought product), that no status hook,
 * order save, webhook or mail fires, the opt-in hook filter, the 0.1.0 migration and the deactivation restore.
 * Prints PASS/FAIL, exits 1 on a failure.
 *
 * Run in a throwaway wp-env with WooCommerce and the mail-log and hook-log mu-plugins (.wp-env.override.json),
 * once with HPOS on and once off:
 *   npx @wordpress/env run cli wp eval-file wp-content/plugins/shelvane/tests/integration/archive-check.php
 *
 * existing-checked: plogins-plugins/seekvane/tests/integration/search-check.php - same shape, other plugin.
 *
 * @package Shelvane
 */

use Automattic\WooCommerce\Admin\API\Reports\Cache as ReportsCache;
use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as StatsStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Shelvane\Admin;
use Shelvane\Archive;
use Shelvane\Selection;

defined('ABSPATH') || exit;

global $wpdb;
wp_set_current_user(1);
WC()->mailer();
include_once WC()->plugin_path() . '/includes/admin/reports/class-wc-admin-report.php';

$shelvane_hpos   = OrderUtil::custom_orders_table_usage_is_enabled();
$shelvane_failed = 0;
$check           = static function (string $label, bool $ok) use (&$shelvane_failed): void {
    $shelvane_failed += $ok ? 0 : 1;
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $label);
};
$check('hook-log mu-plugin loaded', isset($GLOBALS['shelvane_hooks']));
$twins     = "('wc-shelved', 'wc-shelved-cancel', 'wc-shelved-refund')";
$mailLog   = WP_CONTENT_DIR . '/mail.log';
$mailCount = static fn(): int => is_file($mailLog) ? count(file($mailLog)) : 0;
$rawStatus = static function (int $id) use ($wpdb, $shelvane_hpos): string {
    return $shelvane_hpos
        ? (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}wc_orders WHERE id = %d", $id))
        : (string) $wpdb->get_var($wpdb->prepare("SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $id));
};
$statsStatus = static function (int $id, bool $sync = true) use ($wpdb): string {
    if ($sync) {
        StatsStore::sync_order($id);
    }
    return (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id));
};
$revenue = static function (): array {
    ReportsCache::invalidate();
    $req = new WP_REST_Request('GET', '/wc-analytics/reports/revenue/stats');
    $req->set_query_params(['after' => '2015-01-01T00:00:00', 'before' => '2035-01-01T00:00:00', 'interval' => 'year', 'force_cache_refresh' => true]);
    $totals = rest_do_request($req)->get_data()['totals'] ?? [];
    return ['gross' => round((float) ($totals['gross_sales'] ?? 0), 2), 'orders' => (int) ($totals['orders_count'] ?? 0)];
};
// What the legacy Reports screen and the customer record read, with their cached values cleared.
$legacy = static function () use ($wpdb): array {
    $report             = new WC_Admin_Report();
    $report->start_date = strtotime('2015-01-01');
    $report->end_date   = strtotime('2035-01-01');
    $sales              = $report->get_order_report_data([
        'data'         => ['_order_total' => ['type' => 'meta', 'function' => 'SUM', 'name' => 'total'], 'ID' => ['type' => 'post_data', 'function' => 'COUNT', 'name' => 'count']],
        'order_status' => ['completed', 'processing', 'on-hold', 'refunded'],
        'query_type'   => 'get_row',
        'nocache'      => true,
    ]);
    $refunds            = $report->get_order_report_data([
        'data'                => ['_refund_amount' => ['type' => 'meta', 'function' => 'SUM', 'name' => 'total']],
        'order_types'         => ['shop_order_refund'],
        'order_status'        => false,
        'parent_order_status' => ['completed', 'processing', 'on-hold'],
        'query_type'          => 'get_row',
        'nocache'             => true,
    ]);
    delete_user_meta(1, 'wc_money_spent_' . rtrim($wpdb->get_blog_prefix(), '_'));
    delete_user_meta(1, 'wc_order_count_' . rtrim($wpdb->get_blog_prefix(), '_'));
    $customer = new WC_Customer(1);
    return [
        'sales'   => round((float) ($sales->total ?? 0), 2),
        'count'   => (int) ($sales->count ?? 0),
        'refunds' => round((float) ($refunds->total ?? 0), 2),
        'spent'   => round((float) $customer->get_total_spent(), 2),
        'orders'  => (int) $customer->get_order_count(),
    ];
};
$hooks = static fn(): int => array_sum($GLOBALS['shelvane_hooks'] ?? []);

$product = new WC_Product_Simple();
$product->set_name('Shelvane test mug ' . wp_rand());
$product->set_regular_price('40.00');
$product->save();
$onlyOld = new WC_Product_Simple();
$onlyOld->set_name('Shelvane old-only manual ' . wp_rand());
$onlyOld->set_regular_price('25.00');
$onlyOld->set_virtual(true);
$onlyOld->set_downloadable(true);
$download = new WC_Product_Download();
$download->set_name('Manual');
$download->set_file(home_url('/manual.pdf'));
$onlyOld->set_downloads([$download]);
$onlyOld->save();

$make = static function (string $status, int $daysAgo, ?WC_Product $item = null) use ($product): WC_Order {
    $o = wc_create_order(['customer_id' => 1]);
    $o->add_product($item ?? $product, 1);
    $o->set_billing_email('buyer@example.com');
    $o->calculate_totals();
    $o->set_date_created(time() - $daysAgo * DAY_IN_SECONDS);
    $o->save();
    $o->update_status($status);
    return wc_get_order($o->get_id());
};

// Status changes in setup send WooCommerce mail; the logger must see it, or "no mail" below proves nothing.
$before  = $mailCount();
$oldDone = $make('completed', 800, $onlyOld);
$check('control: completing an order is logged as mail', $mailCount() > $before);

$oldCancelled  = $make('cancelled', 800);
$oldProcessing = $make('processing', 800);
$newDone       = $make('completed', 3);
$refunded      = $make('completed', 800);
$refund        = wc_create_refund(['order_id' => $refunded->get_id(), 'amount' => '10.00', 'reason' => 'check']);
$fullRefunded  = $make('refunded', 800);
$control       = $make('on-hold', 800);
$ids           = [$oldDone->get_id(), $oldCancelled->get_id(), $oldProcessing->get_id(), $newDone->get_id(), $refunded->get_id(), $refund->get_id(), $fullRefunded->get_id(), $control->get_id()];
$control->update_status('processing');
foreach ($ids as $id) {
    $statsStatus($id);
}
$revBefore    = $revenue();
$legacyBefore = $legacy();
$doneDate     = $oldDone->get_date_completed();
$statsRows    = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats");
WC_Cache_Helper::get_transient_version('orders', true);
$check('control: customer bought the old-only product', wc_customer_bought_product('', 1, $onlyOld->get_id()));
$check('control: the old-only download is available', count(wc_get_customer_available_downloads(1)) >= 1);

// A webhook on order.updated, hooked after setup so the setup saves are not counted.
$webhook = new WC_Webhook();
$webhook->set_name('Shelvane check ' . wp_rand());
$webhook->set_topic('order.updated');
$webhook->set_delivery_url('https://example.com/shelvane-hook');
$webhook->set_status('active');
$webhook->set_user_id(1);
$webhook->save();
$webhook->enqueue();

// Positive control: an ordinary status change on another order fires the hooks and the webhook.
$GLOBALS['shelvane_hooks'] = [];
$control->update_status('completed');
$check('control: a plain status change fires woocommerce_order_status_changed', ($GLOBALS['shelvane_hooks']['woocommerce_order_status_changed'] ?? 0) >= 1);
$check('control: a plain status change queues the order.updated webhook', ($GLOBALS['shelvane_hooks']['woocommerce_webhook_process_delivery'] ?? 0) >= 1);
$control->update_status('processing');
$statsStatus($control->get_id());
$revBefore    = $revenue();
$legacyBefore = $legacy();

// Prime the caches a site would hold, so the reads after each write prove they were cleared.
$primed = static function () use ($oldDone): array {
    return [
        'count'  => (int) (OrderUtil::get_count_for_type('shop_order')['wc-completed'] ?? 0),
        'listed' => in_array($oldDone->get_id(), wc_get_orders(['status' => ['completed'], 'limit' => -1, 'return' => 'ids']), true),
        'status' => wc_get_order($oldDone->get_id())->get_status(),
    ];
};
$warm = $primed();
$check('control: primed caches see the completed order', $warm['listed'] && $warm['status'] === 'completed' && $warm['count'] >= 1);

// Manual archive, the bulk action's path.
$mail                      = $mailCount();
$notesBefore               = count(wc_get_order_notes(['order_id' => $oldDone->get_id()]));
$GLOBALS['shelvane_hooks'] = [];
$check('completed order archives', Archive::archive($oldDone, true));
$check('cancelled order archives', Archive::archive($oldCancelled, true));
$check('fully refunded order archives', Archive::archive($fullRefunded, true));
$check('processing order is refused', ! Archive::archive(wc_get_order($oldProcessing->get_id()), true));
$check(sprintf('archive fires no status hook, order save or webhook (%s)', wp_json_encode($GLOBALS['shelvane_hooks'])), $hooks() === 0);
$check('no mail on archive', $mailCount() === $mail);
$check('one archive status per source status', $rawStatus($oldDone->get_id()) === 'wc-shelved' && $rawStatus($oldCancelled->get_id()) === 'wc-shelved-cancel' && $rawStatus($fullRefunded->get_id()) === 'wc-shelved-refund');
if ($shelvane_hpos && get_option('woocommerce_custom_orders_table_data_sync_enabled') === 'yes') {
    $check('posts sync copy has the same status', get_post_status($oldDone->get_id()) === 'wc-shelved');
}
$check('order note written', count(wc_get_order_notes(['order_id' => $oldDone->get_id()])) === $notesBefore + 1);
$cold = $primed();
$check('after archive, primed caches are cleared (count, list, order object)', $cold['count'] === $warm['count'] - 1 && ! $cold['listed'] && $cold['status'] === Selection::STATUS);
$check('Analytics row untouched by the archive (no resync)', $statsStatus($oldDone->get_id(), false) === 'wc-completed' && (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_order_stats") === $statsRows);

// The "All" view and the one "Archived" view.
$all = array_intersect(array_keys(wc_get_order_statuses()), get_post_stati(['show_in_admin_all_list' => true], 'names'));
$check('three archive statuses are registered order statuses', count(array_intersect(['wc-shelved', 'wc-shelved-cancel', 'wc-shelved-refund'], array_keys(wc_get_order_statuses()))) === 3);
$check('All view leaves every archive status out', array_intersect(['wc-shelved', 'wc-shelved-cancel', 'wc-shelved-refund'], $all) === []);
$check('only one Archived link in the status list', array_values(array_intersect(['wc-shelved', 'wc-shelved-cancel', 'wc-shelved-refund'], get_post_stati(['show_in_admin_status_list' => true]))) === ['wc-shelved']);
$listed = wc_get_orders(['status' => array_values($all), 'limit' => -1, 'return' => 'ids', 'post__in' => $ids]);
$check('All view query skips the archived orders', ! in_array($oldDone->get_id(), $listed, true) && in_array($oldProcessing->get_id(), $listed, true));
$view     = Admin::viewQuery(['status' => ['wc-shelved']]);
$archived = wc_get_orders(['status' => $view['status'], 'limit' => -1, 'return' => 'ids']);
$check('Archived view query lists all three', in_array($oldDone->get_id(), $archived, true) && in_array($oldCancelled->get_id(), $archived, true) && in_array($fullRefunded->get_id(), $archived, true));
$check('classic screen request widens the same way', count((array) Admin::postRequest(['post_type' => 'shop_order', 'post_status' => 'wc-shelved'])['post_status']) === 3);
$check('Archived view count sums all three', Admin::viewCount(0, ['wc-shelved']) === Archive::count() && Archive::count() >= 3);
$fields = Admin::analyticsSettings([['id' => 'woocommerce_excluded_report_order_statuses', 'options' => ['completed' => 'Completed', 'shelved' => 'Archived', 'shelved-cancel' => 'Archived', 'shelved-refund' => 'Archived']]]);
$check('Analytics excluded-status setting lists no archive status', array_keys($fields[0]['options']) === ['completed']);
$mine = wc_get_orders(['customer' => 1, 'limit' => -1, 'return' => 'ids']);
$check('My account query still returns archived orders', in_array($oldDone->get_id(), $mine, true) && in_array($oldCancelled->get_id(), $mine, true));

// Reports, the customer record and the customer see the previous status.
$check('Analytics row of archived completed reads wc-completed after a resync', $statsStatus($oldDone->get_id()) === 'wc-completed');
$check('Analytics row of archived cancelled reads wc-cancelled after a resync', $statsStatus($oldCancelled->get_id()) === 'wc-cancelled');
$check('Analytics row of archived refunded reads wc-refunded after a resync', $statsStatus($fullRefunded->get_id()) === 'wc-refunded');
Archive::archive(wc_get_order($refunded->get_id()), true);
$check('refund row of an archived order keeps the parent status', $statsStatus($refund->get_id()) === 'wc-completed');
$statsStatus($refunded->get_id());
$revAfter = $revenue();
$check(sprintf('Analytics revenue unchanged (%s / %d orders before, %s / %d after, incl. a partial refund)', $revBefore['gross'], $revBefore['orders'], $revAfter['gross'], $revAfter['orders']), $revBefore === $revAfter);
$legacyAfter = $legacy();
$check(sprintf('legacy Reports sales, refunds and customer totals unchanged (%s before, %s after)', wp_json_encode($legacyBefore), wp_json_encode($legacyAfter)), $legacyBefore === $legacyAfter);
$check('control: legacy totals are not empty', $legacyBefore['sales'] > 0 && $legacyBefore['refunds'] > 0 && $legacyBefore['spent'] > 0);
// Negative control: without the paid-status filter the archived completed order drops out of total spent.
remove_filter('woocommerce_order_is_paid_statuses', [Archive::class, 'withTwins']);
$check('negative control: without the filter total spent drops', $legacy()['spent'] < $legacyAfter['spent']);
add_filter('woocommerce_order_is_paid_statuses', [Archive::class, 'withTwins']);
remove_filter('woocommerce_reports_get_order_report_data_args', [Archive::class, 'reportArgs']);
remove_filter('woocommerce_reports_order_statuses', [Archive::class, 'withTwins']);
$without = $legacy();
$check('negative control: without the report filters legacy sales and refunds drop', $without['sales'] < $legacyAfter['sales'] && $without['refunds'] < $legacyAfter['refunds']);
add_filter('woocommerce_reports_get_order_report_data_args', [Archive::class, 'reportArgs']);
add_filter('woocommerce_reports_order_statuses', [Archive::class, 'withTwins']);
WC_Cache_Helper::get_transient_version('orders', true);
$check('customer still bought the product of an archived completed order', wc_customer_bought_product('', 1, $onlyOld->get_id()));
$check('archived completed is paid, archived cancelled and refunded are not', wc_get_order($oldDone->get_id())->is_paid() && ! wc_get_order($oldCancelled->get_id())->is_paid() && ! wc_get_order($fullRefunded->get_id())->is_paid());
$check('archived completed keeps downloads', wc_get_order($oldDone->get_id())->is_download_permitted() && count(wc_get_customer_available_downloads(1)) >= 1);
ob_start();
Archive::accountColumn(wc_get_order($oldDone->get_id()));
$check('My account column says Completed', trim((string) ob_get_clean()) === wc_get_order_status_name('completed'));
Archive::restore(wc_get_order($refunded->get_id()), true);

$retention = apply_filters('woocommerce_trash_cancelled_orders_query_args', ['status' => 'wc-cancelled', 'type' => 'shop_order']);
$check('retention: trashing cancelled orders also takes archived cancelled ones', in_array('wc-shelved-cancel', (array) $retention['status'], true) && in_array('wc-cancelled', (array) $retention['status'], true));
$retention = apply_filters('woocommerce_anonymize_completed_orders_query_args', ['status' => 'wc-completed', 'type' => 'shop_order', 'anonymized' => false, 'limit' => -1, 'return' => 'ids']);
$check('retention: anonymising completed orders finds the archived completed one', in_array($oldDone->get_id(), wc_get_orders($retention), true));

// Restore.
$mail                      = $mailCount();
$GLOBALS['shelvane_hooks'] = [];
$check('restore archived completed', Archive::restore(wc_get_order($oldDone->get_id()), true));
$check('restore archived cancelled', Archive::restore(wc_get_order($oldCancelled->get_id()), true));
$check('restore archived refunded', Archive::restore(wc_get_order($fullRefunded->get_id()), true));
$check(sprintf('restore fires no status hook, order save or webhook (%s)', wp_json_encode($GLOBALS['shelvane_hooks'])), $hooks() === 0);
$check('no mail on restore', $mailCount() === $mail);
$back = wc_get_order($oldDone->get_id());
$check('restored to the previous statuses', $back->get_status() === 'completed' && wc_get_order($oldCancelled->get_id())->get_status() === 'cancelled' && wc_get_order($fullRefunded->get_id())->get_status() === 'refunded');
$check('date completed unchanged', $doneDate !== null && $back->get_date_completed() !== null && $back->get_date_completed()->getTimestamp() === $doneDate->getTimestamp());
$check('restore refuses a not archived order', ! Archive::restore($back, true));

// Opt-in: the filter turns archive and restore back into ordinary status changes, still without mail.
add_filter('shelvane/fire_status_hooks', '__return_true');
$mail                      = $mailCount();
$GLOBALS['shelvane_hooks'] = [];
Archive::archive(wc_get_order($oldDone->get_id()), true);
$check('opt-in: archive fires woocommerce_order_status_changed', ($GLOBALS['shelvane_hooks']['woocommerce_order_status_changed'] ?? 0) >= 1);
$check('opt-in: archive lands on the right archive status', $rawStatus($oldDone->get_id()) === 'wc-shelved');
Archive::restore(wc_get_order($oldDone->get_id()), true);
$check('opt-in: restore fires the completed hook, no mail, date kept', ($GLOBALS['shelvane_hooks']['woocommerce_order_status_completed'] ?? 0) >= 1 && $mailCount() === $mail
    && wc_get_order($oldDone->get_id())->get_date_completed()->getTimestamp() === $doneDate->getTimestamp());
remove_filter('shelvane/fire_status_hooks', '__return_true');

// The order screen or REST: a wrong archive status is corrected, a move in from an open status keeps it in meta.
$o = wc_get_order($oldCancelled->get_id());
$o->update_status('shelved');
$check('REST: cancelled set to the completed archive is corrected to the cancelled one', $rawStatus($o->get_id()) === 'wc-shelved-cancel' && ! wc_get_order($o->get_id())->is_paid());
$open = $make('processing', 800);
$open->update_status('shelved');
$check('REST: processing archived keeps processing in meta', wc_get_order($open->get_id())->get_meta(Selection::FROM_META) === 'processing');

// 0.1.0 data: a cancelled order stored under wc-shelved moves to the cancelled archive status.
$legacyRow = $make('cancelled', 800);
$legacyRow->update_meta_data(Selection::FROM_META, 'cancelled');
$legacyRow->save_meta_data();
Archive::write([$legacyRow->get_id() => 'shelved'], '', false, false);
delete_option('shelvane_db');
$migrate = new ReflectionMethod(Archive::class, 'migrate');
$migrate->setAccessible(true);
$migrate->invoke(null);
$check('migration moves a 0.1.0 cancelled order to wc-shelved-cancel', $rawStatus($legacyRow->get_id()) === 'wc-shelved-cancel' && get_option('shelvane_db') === '0.1.1');
$check('migration leaves the other wc-shelved orders alone', $rawStatus($open->get_id()) === 'wc-shelved');

// Auto-archive: old completed only, by default.
update_option('shelvane_days', '365');
update_option('shelvane_statuses', ['completed']);
update_option('shelvane_auto', 'yes');
$check('daily job scheduled when switched on', (bool) as_has_scheduled_action(Archive::DAILY_HOOK, [], Archive::GROUP));
$mail = $mailCount();
Archive::batch('archive');
$check('auto-archive took the old completed order', wc_get_order($oldDone->get_id())->get_status() === Selection::STATUS);
$check('auto-archive left the recent completed order', wc_get_order($newDone->get_id())->get_status() === 'completed');
$check('auto-archive left processing', wc_get_order($oldProcessing->get_id())->get_status() === 'processing');
$check('no mail on auto-archive', $mailCount() === $mail);
$note = wc_get_order_notes(['order_id' => $oldDone->get_id(), 'limit' => 1]);
$check('order note records the archive', $note !== [] && str_contains($note[0]->content, 'Archived'));

// The "Restore every archived order" button's batch: one order of each archive status.
Archive::archive(wc_get_order($fullRefunded->get_id()), true);
$cancelled = wc_get_order($oldCancelled->get_id());
if ($cancelled->get_status() !== 'shelved-cancel') {
    Archive::archive($cancelled, true);
}
$GLOBALS['shelvane_hooks'] = [];
Archive::batch('restore');
$check('restore-all batch brings back completed, cancelled and refunded', wc_get_order($oldDone->get_id())->get_status() === 'completed'
    && wc_get_order($oldCancelled->get_id())->get_status() === 'cancelled' && wc_get_order($fullRefunded->get_id())->get_status() === 'refunded');
$check(sprintf('restore-all batch fires no status hook (%s)', wp_json_encode($GLOBALS['shelvane_hooks'])), $hooks() === 0);
$check('restore-all batch keeps the completed date', wc_get_order($oldDone->get_id())->get_date_completed()->getTimestamp() === $doneDate->getTimestamp());
$warm = $primed();
Archive::archive(wc_get_order($oldDone->get_id()), true);
Archive::archive(wc_get_order($oldCancelled->get_id()), true);
wc_get_order($open->get_id())->update_status('shelved');

// Deactivation restores everything, silently, and turns auto-archive off.
Archive::archive(wc_get_order($fullRefunded->get_id()), true);
wc_get_order($oldDone->get_id());
OrderUtil::get_count_for_type('shop_order');
$GLOBALS['shelvane_hooks'] = [];
do_action('deactivate_shelvane/shelvane.php', false);
$check('after deactivation, primed caches are cleared', $primed() === $warm);
$left = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order' AND post_status IN $twins");
if ($wpdb->get_var("SHOW TABLES LIKE '{$wpdb->prefix}wc_orders'")) {
    $left += (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders WHERE status IN $twins");
}
$check('deactivation leaves no archived order in either table', $left === 0);
$check(sprintf('deactivation fires no status hook or webhook (%s)', wp_json_encode($GLOBALS['shelvane_hooks'])), $hooks() === 0);
$check('deactivation restores each to its previous status', wc_get_order($oldDone->get_id())->get_status() === 'completed' && wc_get_order($fullRefunded->get_id())->get_status() === 'refunded'
    && wc_get_order($oldCancelled->get_id())->get_status() === 'cancelled' && wc_get_order($open->get_id())->get_status() === 'processing' && wc_get_order($legacyRow->get_id())->get_status() === 'cancelled');
$check('deactivation drops the stored status', wc_get_order($open->get_id())->get_meta(Selection::FROM_META) === '');
$check('deactivation turns auto-archive off and unschedules it', get_option('shelvane_auto') === 'no' && ! as_has_scheduled_action(Archive::DAILY_HOOK, [], Archive::GROUP));
$check('deactivation adds an order note', str_contains((string) (wc_get_order_notes(['order_id' => $open->get_id(), 'limit' => 1])[0]->content ?? ''), 'deactivated'));
$check('Analytics row still completed after the deactivation restore', $statsStatus($oldDone->get_id(), false) === 'wc-completed');

$webhook->delete(true);
printf("Mode: %s, %d failure(s)\n", $shelvane_hpos ? 'HPOS' : 'posts', $shelvane_failed);
if ($shelvane_failed > 0) {
    exit(1);
}
