<?php
/**
 * Load test seed: N completed orders (default 5000), archived through Shelvane's silent write, for timing the
 * deactivation restore. Mail is refused while it runs.
 *   npx @wordpress/env run cli wp eval-file wp-content/plugins/shelvane/tests/integration/bulk-seed.php 5000
 *
 * existing-checked: tests/integration/demo-seed.php - that seed fills the screens with nine named orders; this one
 * only needs volume.
 *
 * @package Shelvane
 */

use Shelvane\Archive;

defined('ABSPATH') || exit;

add_filter('pre_wp_mail', '__return_false');
$shelvane_n     = max(1, (int) ($args[0] ?? 5000));
$shelvane_start = microtime(true);
$shelvane_ids   = [];
for ($i = 0; $i < $shelvane_n; $i++) {
    $o = new WC_Order();
    $o->set_customer_id(0);
    $o->set_billing_email('load' . $i . '@example.com');
    $o->set_total('10.00');
    $o->set_status($i % 5 === 0 ? 'cancelled' : 'completed');
    $o->set_date_created(time() - 800 * DAY_IN_SECONDS);
    $o->save();
    $shelvane_ids[$o->get_id()] = $i % 5 === 0 ? 'shelved-cancel' : 'shelved';
    if (count($shelvane_ids) === 500) {
        Archive::write($shelvane_ids, '', false, false);
        $shelvane_ids = [];
    }
}
Archive::write($shelvane_ids, '', false, false);
printf("Seeded and archived %d orders in %.1fs; archived now: %d\n", $shelvane_n, microtime(true) - $shelvane_start, Archive::count());
