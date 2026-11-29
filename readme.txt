=== Shelvane - Order Archive for WooCommerce ===
Contributors: motylanogha
Tags: woocommerce, orders, archive, order status, order management
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.1
Stable tag: 0.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Archive old orders without deleting them: an Archived status kept out of the "All" orders view, bulk archive and restore, optional auto-archive.

== Description ==

After a few years a shop has thousands of completed orders, and the "All" view of the orders screen is mostly history. Shelvane moves finished orders to an Archived status. Nothing is deleted and nothing leaves the order tables: an archived order keeps its items, addresses, notes and totals, and opens like any other order.

= What it adds =

* **Archived order status.** Archived orders are left out of the "All" view and get their own "Archived" link with a count above the orders list, on the HPOS orders screen and on the classic one.
* **Archive and Restore in Bulk actions.** Select orders and pick "Archive". Only completed, cancelled and refunded orders are archived; the rest are skipped and the notice says how many. "Restore from the archive" puts back the status each order had before, which Shelvane keeps in the order's meta.
* **Auto-archive, off by default.** Once a day, orders placed more than N days ago (365 by default, at least 30) with the statuses you pick (completed by default, optionally cancelled and refunded) are archived. The job runs in Action Scheduler, 200 orders per run, and queues the next run while there are more.
* **No emails.** Archiving and restoring send nothing to the customer or the shop. Restoring to completed does not send "Completed order" again and keeps the original completed date.
* **The customer sees the status the order had.** In My account an archived order still appears, labelled "Completed" (or "Cancelled", "Refunded"), and downloads of an archived completed order keep working.
* **An order note** records each archive and restore.

= What WooCommerce already does (checked in WooCommerce 11.3.1) =

* Filtering the orders list by status, date, sales channel and customer, and searching it. Shelvane does not change these; to search archived orders, open the Archived view and search there.
* Personal data retention (WooCommerce, Settings, Accounts and Privacy): after a set time it trashes pending, failed and cancelled orders and anonymises refunded and completed ones. That removes data; Shelvane only changes the status.
* Moving orders to the Trash, which hides them from the customer as well and leads to deletion.

WooCommerce has no status that is kept out of the "All" view by default and no way to archive orders by age, which is what Shelvane adds.

= Reports and Analytics =

* **WooCommerce Analytics** stores an archived order with the status it had before. An archived completed order counts as completed revenue, an archived cancelled order stays excluded as cancelled, so totals and the status filters do not change when you archive or restore. Refunds of an archived order keep the parent's previous status too.
* **The legacy Reports screen** and other code that lists "paid" statuses directly (for example the customer's total spent) does not include Archived, because one list cannot tell an archived completed order from an archived cancelled one. Single order checks (is the order paid, may the customer download) use the previous status.

= Where it works =

* HPOS (High-Performance Order Storage) on and off.
* WooCommerce 10.1 or newer.

= Before you remove the plugin =

WooCommerce does not list orders with a status it does not know. While Shelvane is inactive, archived orders are hidden from the orders screens, though still in the database and still opening from their own link. Settings, Order archive has a "Restore every archived order" button that restores them in the background, 200 at a time, and turns auto-archive off. Deactivating and deleting the plugin never changes any order.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/shelvane`, or install it from Plugins, Add New.
2. Activate it. WooCommerce must be active.
3. Archive orders from WooCommerce, Orders, Bulk actions. For auto-archive go to WooCommerce, Settings, Advanced, Order archive.

== Frequently Asked Questions ==

= Are archived orders deleted or moved to another table? =

No. Only the status changes. The order stays in the same table with all its data.

= Can I archive a processing or on-hold order? =

Not with the bulk action or auto-archive: open orders are skipped, so nothing waiting for work disappears from view. The Archived status is also listed in the order screen's status field, and an order archived from there is restored to the status it had.

= Which date does auto-archive use? =

The date the order was placed. Cancelled and refunded orders have no completed date, so the order date is the one all statuses share.

= Does the customer get an email? =

No, neither on archive nor on restore. Other plugins that act on a status change still see it, as with any status change made in WooCommerce.

= Where are the settings? =

WooCommerce, Settings, Advanced, Order archive. The Plugins screen links there and to the Archived orders view.

== Screenshots ==

1. The "All" view without archived orders, after a bulk archive.
2. The Archived view lists every archived order with its own count.
3. Settings: auto-archive by age and status, and restoring every archived order.
4. In My account an archived order keeps its normal status.

== Changelog ==

= 0.1.0 =
* Archived order status kept out of the "All" view, bulk archive and restore, optional daily auto-archive in batches of 200, previous status kept for Analytics and the customer.
