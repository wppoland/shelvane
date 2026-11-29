# Shelvane

- **Plugin page:** https://plogins.com/shelvane/
- **Documentation:** https://plogins.com/shelvane/docs/

WooCommerce order archive: three archive statuses, one per archivable status (`wc-shelved` for completed,
`wc-shelved-cancel`, `wc-shelved-refund`), all labelled "Archived", left out of the "All" orders view and listed
under one "Archived" view; bulk Archive / Restore; an optional daily auto-archive. Nothing is deleted.

- Status lists: `Selection::withTwins()` adds the archive status of each listed status to
  `woocommerce_order_is_paid_statuses`, `woocommerce_reports_order_statuses` and the `order_status` /
  `parent_order_status` of `woocommerce_reports_get_order_report_data_args`, so paid checks, total spent,
  `wc_customer_bought_product`, legacy Reports (refunds by parent status included) count an archived order like
  its source status. Order count already reads every registered status.
- One view: only `wc-shelved` has `show_in_admin_status_list`; `Admin` sums the count and widens the query to all
  three (HPOS list filters; classic screen `wp_count_posts` + `request`). The order screen status field keeps only
  the archive option that fits the order's status (inline script).
- Silent write (`Archive::write`): SQL on `wc_orders` (when the table exists) and `wp_posts`, order note as one
  multi-row comment insert, then order, meta and count caches cleared. No status hook, no `save()`, so no
  `woocommerce_update_order` and no order.updated webhook; `wc_order_stats` keeps its row. Filter
  `shelvane/fire_status_hooks` (bool, order) switches to `update_status()` with WooCommerce mail unhooked.
- Order screen / REST into an archive status: `rememberFrom` corrects a mismatched archive status and keeps an
  open source status in `_shelvane_from`, which restore prefers.
- Deactivation: `Archive::restoreEverything()` restores in SQL pages of 500 (no-progress guard), network-wide per
  site; sets `shelvane_auto` to `no`. The Plugins row shows the count first.
- Migration 0.1.0 to 0.1.1: cancelled/refunded orders under `wc-shelved` move to their own archive status
  (option `shelvane_db`).
- Analytics: `woocommerce_analytics_update_order_stats_data` writes the source status on any resync; refund rows
  are corrected after the write (`woocommerce_analytics_update_order_stats`).
- Auto-archive (`src/Selection.php`): `wc_get_orders` by status and `date_created`, 200 ids, first page only, no
  `meta_query`. Daily recurring action `shelvane_daily`, follow-up batches `shelvane_batch`.

## Develop

```
composer install
composer cs        # PHPCS
composer analyse   # PHPStan
composer test      # php tests/selection-check.php, batch selection
```

Integration check inside wp-env (run with HPOS on and off). `.wp-env.override.json` maps `tests/mail-log.php` and `tests/hook-log.php` as
mu-plugins (mail attempts, status hooks, order saves, webhook deliveries):
`npx @wordpress/env run cli wp eval-file wp-content/plugins/shelvane/tests/integration/archive-check.php`

Deactivation timing: `wp eval-file .../tests/integration/bulk-seed.php 5000`, then `time wp plugin deactivate shelvane`.
