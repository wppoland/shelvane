<?php
/**
 * Demo orders for a manual look at the screens: old completed, cancelled and refunded orders next to recent ones.
 *   npx @wordpress/env run cli wp eval-file wp-content/plugins/shelvane/tests/integration/demo-seed.php
 *
 * existing-checked: tests/integration/archive-check.php - that check creates and asserts its own orders, this one
 * only fills the screens.
 *
 * @package Shelvane
 */

defined('ABSPATH') || exit;

$shelvane_items = [['Matte Ceramic Mug', '14.00'], ['Field Canvas Backpack', '89.00'], ['Amber Soy Candle', '19.00']];
$shelvane_products = [];
foreach ($shelvane_items as [$name, $price]) {
    $p = new WC_Product_Simple();
    $p->set_name($name);
    $p->set_regular_price($price);
    $p->save();
    $shelvane_products[] = $p;
}
$shelvane_rows = [
    ['Anna', 'Nowak', 'completed', 900], ['Marek', 'Zielinski', 'completed', 820], ['Julia', 'Weber', 'cancelled', 760],
    ['Tom', 'Baker', 'refunded', 700], ['Ewa', 'Lis', 'completed', 640], ['Piotr', 'Wrobel', 'completed', 400],
    ['Lena', 'Fischer', 'processing', 2], ['Kasia', 'Mazur', 'completed', 5], ['Oskar', 'Berg', 'on-hold', 1],
];
foreach ($shelvane_rows as $i => [$first, $last, $status, $days]) {
    $o = wc_create_order(['customer_id' => $i === 0 ? 1 : 0]);
    $o->add_product($shelvane_products[$i % 3], 1 + $i % 2);
    $o->set_address(['first_name' => $first, 'last_name' => $last, 'email' => strtolower($first) . '@example.com', 'city' => 'Gdansk', 'country' => 'PL'], 'billing');
    $o->calculate_totals();
    $o->set_date_created(time() - $days * DAY_IN_SECONDS);
    $o->save();
    $o->update_status($status);
}
echo count($shelvane_rows) . " demo orders\n";
