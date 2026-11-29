<?php
/**
 * Integration check in the active order datastore: archive, restore, the "All" view, auto-archive, Analytics rows,
 * paid and download checks, and that no mail is attempted. Prints PASS/FAIL, exits 1 on a failure.
 *
 * Run in a throwaway wp-env with WooCommerce and the mail-log mu-plugin, once with HPOS on and once off:
 *   npx @wordpress/env run cli wp eval-file wp-content/plugins/shelvane/tests/integration/archive-check.php
 *
 * existing-checked: plogins-plugins/seekvane/tests/integration/search-check.php - same shape, other plugin.
 *
 * @package Shelvane
 */

use Automattic\WooCommerce\Admin\API\Reports\Cache as ReportsCache;
use Automattic\WooCommerce\Admin\API\Reports\Orders\Stats\DataStore as StatsStore;
use Automattic\WooCommerce\Utilities\OrderUtil;
use Shelvane\Archive;
use Shelvane\Selection;

defined('ABSPATH') || exit;

global $wpdb;
wp_set_current_user(1);
WC()->mailer();

$shelvane_hpos   = OrderUtil::custom_orders_table_usage_is_enabled();
$shelvane_failed = 0;
$check           = static function (string $label, bool $ok) use (&$shelvane_failed): void {
    $shelvane_failed += $ok ? 0 : 1;
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $label);
};
$mailLog   = WP_CONTENT_DIR . '/mail.log';
$mailCount = static fn(): int => is_file($mailLog) ? count(file($mailLog)) : 0;
$rawStatus = static function (int $id) use ($wpdb, $shelvane_hpos): string {
    return $shelvane_hpos
        ? (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}wc_orders WHERE id = %d", $id))
        : (string) $wpdb->get_var($wpdb->prepare("SELECT post_status FROM {$wpdb->posts} WHERE ID = %d", $id));
};
$statsStatus = static function (int $id) use ($wpdb): string {
    StatsStore::sync_order($id);
    return (string) $wpdb->get_var($wpdb->prepare("SELECT status FROM {$wpdb->prefix}wc_order_stats WHERE order_id = %d", $id));
};
$revenue = static function (): array {
    ReportsCache::invalidate();
    $req = new WP_REST_Request('GET', '/wc-analytics/reports/revenue/stats');
    $req->set_query_params(['after' => '2015-01-01T00:00:00', 'before' => '2035-01-01T00:00:00', 'interval' => 'year', 'force_cache_refresh' => true]);
    $totals = rest_do_request($req)->get_data()['totals'] ?? [];
    return ['gross' => round((float) ($totals['gross_sales'] ?? 0), 2), 'orders' => (int) ($totals['orders_count'] ?? 0)];
};

$product = new WC_Product_Simple();
$product->set_name('Shelvane test mug ' . wp_rand());
$product->set_regular_price('40.00');
$product->set_downloadable(false);
$product->save();

$make = static function (string $status, int $daysAgo) use ($product): WC_Order {
    $o = wc_create_order(['customer_id' => 1]);
    $o->add_product($product, 1);
    $o->set_billing_email('buyer@example.com');
    $o->calculate_totals();
    $o->set_date_created(time() - $daysAgo * DAY_IN_SECONDS);
    $o->save();
    $o->update_status($status);
    return wc_get_order($o->get_id());
};

// Status changes in setup send WooCommerce mail; the logger must see it, or "no mail" below proves nothing.
$before = $mailCount();
$oldDone = $make('completed', 800);
$check('control: completing an order is logged as mail', $mailCount() > $before);

$oldCancelled  = $make('cancelled', 800);
$oldProcessing = $make('processing', 800);
$newDone       = $make('completed', 3);
$refunded      = $make('completed', 800);
$refund        = wc_create_refund(['order_id' => $refunded->get_id(), 'amount' => '10.00', 'reason' => 'check']);
$ids           = [$oldDone->get_id(), $oldCancelled->get_id(), $oldProcessing->get_id(), $newDone->get_id(), $refunded->get_id(), $refund->get_id()];
foreach ($ids as $id) {
    $statsStatus($id);
}
$revBefore = $revenue();
$doneDate  = $oldDone->get_date_completed();

// Manual archive, the bulk action's path.
$mail = $mailCount();
$check('completed order archives', Archive::archive($oldDone, true));
$check('cancelled order archives', Archive::archive($oldCancelled, true));
$check('processing order is refused', ! Archive::archive(wc_get_order($oldProcessing->get_id()), true));
$check('no mail on archive', $mailCount() === $mail);
$check('raw status column is wc-shelved', $rawStatus($oldDone->get_id()) === 'wc-shelved');
$check('previous status stored', wc_get_order($oldDone->get_id())->get_meta(Selection::FROM_META) === 'completed'
    && wc_get_order($oldCancelled->get_id())->get_meta(Selection::FROM_META) === 'cancelled');

// The "All" view: the status list both order screens query by default.
$all = array_intersect(array_keys(wc_get_order_statuses()), get_post_stati(['show_in_admin_all_list' => true], 'names'));
$check('Archived is a registered order status', isset(wc_get_order_statuses()['wc-shelved']));
$check('All view leaves Archived out', ! in_array('wc-shelved', $all, true));
$listed = wc_get_orders(['status' => array_values($all), 'limit' => -1, 'return' => 'ids', 'post__in' => $ids]);
$check('All view query skips the archived orders', ! in_array($oldDone->get_id(), $listed, true) && in_array($oldProcessing->get_id(), $listed, true));
$archived = wc_get_orders(['status' => ['wc-shelved'], 'limit' => -1, 'return' => 'ids']);
$check('Archived view lists them', in_array($oldDone->get_id(), $archived, true) && in_array($oldCancelled->get_id(), $archived, true));
$check('Archived count', (int) (OrderUtil::get_count_for_type('shop_order')['wc-shelved'] ?? 0) >= 2);
$mine = wc_get_orders(['customer' => 1, 'limit' => -1, 'return' => 'ids']);
$check('My account query still returns archived orders', in_array($oldDone->get_id(), $mine, true));

// Reports and the customer see the previous status.
$check('Analytics row of archived completed reads wc-completed', $statsStatus($oldDone->get_id()) === 'wc-completed');
$check('Analytics row of archived cancelled reads wc-cancelled', $statsStatus($oldCancelled->get_id()) === 'wc-cancelled');
Archive::archive(wc_get_order($refunded->get_id()), true);
$check('refund row of an archived order keeps the parent status', $statsStatus($refund->get_id()) === 'wc-completed');
$statsStatus($refunded->get_id());
$revAfter = $revenue();
$check(sprintf('Analytics revenue unchanged (%s / %d orders before, %s / %d after, incl. a partial refund)', $revBefore['gross'], $revBefore['orders'], $revAfter['gross'], $revAfter['orders']), $revBefore === $revAfter);
Archive::restore(wc_get_order($refunded->get_id()), true);
$check('archived completed is paid, archived cancelled is not', wc_get_order($oldDone->get_id())->is_paid() && ! wc_get_order($oldCancelled->get_id())->is_paid());
$check('archived completed keeps downloads', wc_get_order($oldDone->get_id())->is_download_permitted());
ob_start();
Archive::accountColumn(wc_get_order($oldDone->get_id()));
$check('My account column says Completed', trim((string) ob_get_clean()) === wc_get_order_status_name('completed'));

// Restore.
$mail = $mailCount();
$check('restore archived completed', Archive::restore(wc_get_order($oldDone->get_id()), true));
$check('restore archived cancelled', Archive::restore(wc_get_order($oldCancelled->get_id()), true));
$check('no mail on restore (completed email unhooked)', $mailCount() === $mail);
$back = wc_get_order($oldDone->get_id());
$check('restored to completed', $back->get_status() === 'completed' && wc_get_order($oldCancelled->get_id())->get_status() === 'cancelled');
$check('date completed unchanged', $doneDate !== null && $back->get_date_completed() !== null && $back->get_date_completed()->getTimestamp() === $doneDate->getTimestamp());
$check('stored status removed', $back->get_meta(Selection::FROM_META) === '');
$check('restore refuses a not archived order', ! Archive::restore($back, true));

// Auto-archive: old completed only, by default.
update_option('shelvane_days', '365');
update_option('shelvane_statuses', ['completed']);
update_option('shelvane_auto', 'yes');
$check('daily job scheduled when switched on', (bool) as_has_scheduled_action(Archive::DAILY_HOOK, [], Archive::GROUP));
$mail = $mailCount();
Archive::batch('archive');
$check('auto-archive took the old completed order', wc_get_order($oldDone->get_id())->get_status() === Selection::STATUS);
$check('auto-archive left the recent completed order', wc_get_order($newDone->get_id())->get_status() === 'completed');
$check('auto-archive left cancelled and processing', wc_get_order($oldCancelled->get_id())->get_status() === 'cancelled'
    && wc_get_order($oldProcessing->get_id())->get_status() === 'processing');
$check('no mail on auto-archive', $mailCount() === $mail);
$note = wc_get_order_notes(['order_id' => $oldDone->get_id(), 'limit' => 1]);
$check('order note records the archive', $note !== [] && str_contains($note[0]->content, 'Archived'));

update_option('shelvane_auto', 'no');
$check('daily job removed when switched off', ! as_has_scheduled_action(Archive::DAILY_HOOK, [], Archive::GROUP));
Archive::batch('restore');
$check('restore-all batch brings it back', wc_get_order($oldDone->get_id())->get_status() === 'completed');

printf("Mode: %s, %d failure(s)\n", $shelvane_hpos ? 'HPOS' : 'posts', $shelvane_failed);
if ($shelvane_failed > 0) {
    exit(1);
}
