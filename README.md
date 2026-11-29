# Shelvane

- **Plugin page:** https://plogins.com/shelvane/
- **Documentation:** https://plogins.com/shelvane/docs/

WooCommerce order archive: an Archived status (`wc-shelved`) that is left out of the "All" orders view, bulk
Archive / Restore, and an optional daily auto-archive. Nothing is deleted or moved out of the order tables.

- Status: `register_post_status('wc-shelved', show_in_admin_all_list false)` plus `wc_order_statuses`. Both order
  screens build "All" from statuses with `show_in_admin_all_list`, so the view and count come from core.
- Previous status: order meta `_shelvane_from`, written on every way into the status (`woocommerce_order_status_changed`)
  and before the save on our own archive path.
- No mail: `WC_Emails::send_transactional_email` / `queue_transactional_email` are unhooked from the two status
  actions of the change and `pre_wp_mail` refuses mail during the save. Restore puts `date_completed` back.
- Analytics: `woocommerce_analytics_update_order_stats_data` writes the previous status; refund rows are corrected
  after the write (`woocommerce_analytics_update_order_stats`). Per order: `woocommerce_order_is_paid`,
  `woocommerce_order_is_download_permitted`, My account column and `woocommerce_order_details_status`.
- Auto-archive (`src/Selection.php`): `wc_get_orders` by status and `date_created`, 200 ids, first page only (the
  loop changes the column it selects on), no `meta_query`. Daily recurring action `shelvane_daily`, follow-up
  batches `shelvane_batch`.

## Develop

```
composer install
composer cs        # PHPCS
composer analyse   # PHPStan
composer test      # php tests/selection-check.php, batch selection
```

Integration check inside wp-env (run with HPOS on and off). `.wp-env.override.json` with
`{"mappings":{"wp-content/mu-plugins/mail-log.php":"./tests/mail-log.php"}}` logs mail attempts:
`npx @wordpress/env run cli wp eval-file wp-content/plugins/shelvane/tests/integration/archive-check.php`
