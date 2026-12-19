=== Shelvane - Order Archive for WooCommerce ===
Contributors: motylanogha
Tags: woocommerce, orders, archive, order status, order management
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 0.1.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Archive old orders without deleting them: an Archived status kept out of the "All" orders view, bulk archive and restore, optional auto-archive.

== Description ==

After a few years a shop has thousands of completed orders, and the "All" view of the orders screen is mostly history. Shelvane moves finished orders to an Archived status. Nothing is deleted and nothing leaves the order tables: an archived order keeps its items, addresses, notes and totals, and opens like any other order.

= What it adds =

* **Archived order status.** Archived orders are left out of the "All" view and get their own "Archived" link with a count above the orders list, on the HPOS orders screen and on the classic one.
* **Archive and Restore in Bulk actions.** Select orders and pick "Archive". Only completed, cancelled and refunded orders are archived; the rest are skipped and the notice says how many. "Restore from the archive" puts back the status each order had before, which Shelvane keeps in the order's meta.
* **Auto-archive, off by default.** Once a day, orders placed more than N days ago (365 by default, at least 30) with the statuses you pick (completed by default, optionally cancelled and refunded) are archived. The job runs in Action Scheduler, 200 orders per run, and queues the next run while there are more.
* **Not a status change for other code.** Archiving and restoring write the status straight to the order tables (HPOS and the classic posts table alike). No status hook fires, the order is not saved, so no email, webhook, stock change, ERP sync or other plugin reacts, and the completed date, modified date and Analytics row stay as they were. A developer filter turns the hooks back on (see the FAQ).
* **The customer sees the status the order had.** In My account an archived order still appears, labelled "Completed" (or "Cancelled", "Refunded"), and downloads of an archived completed order keep working.
* **An order note** records each archive and restore.
* **Deactivating restores every order.** Before you deactivate, the Plugins screen says how many archived orders will be restored. Deactivation then puts each one back to its previous status in SQL batches of 500 (no hooks, no emails; 5 000 orders took about 2 seconds in a test) and turns auto-archive off. Reactivating Shelvane archives nothing again: turn auto-archive back on or archive by hand.

= What WooCommerce already does (checked in WooCommerce 11.3.1) =

* Filtering the orders list by status, date, sales channel and customer, and searching it. Shelvane does not change these; to search archived orders, open the Archived view and search there.
* Personal data retention (WooCommerce, Settings, Accounts and Privacy): after a set time it trashes pending, failed and cancelled orders and anonymises refunded and completed ones. That removes data; Shelvane only changes the status.
* Moving orders to the Trash, which hides them from the customer as well and leads to deletion.

WooCommerce has no status that is kept out of the "All" view by default and no way to archive orders by age, which is what Shelvane adds.

= Reports and Analytics =

An archived order counts everywhere exactly as the status it was archived from. Shelvane has one archive status per archivable status (completed, cancelled, refunded), all shown as "Archived" in one view, and adds each one wherever WooCommerce lists the status it stands for:

* **WooCommerce Analytics** stores an archived order with the status it had before. Totals and the status filters do not change when you archive or restore, refunds of an archived order included.
* **The legacy Reports screen**, the dashboard widget, the customer's total spent and order count, "has the customer bought this product" checks, paid checks and downloads: an archived completed order counts as completed, an archived cancelled or refunded order counts as cancelled or refunded.
* **Personal data retention** (Settings, Accounts and Privacy) trashes archived cancelled orders and anonymises archived completed and refunded orders on the same schedule as the others.

= What still differs =

* Code that asks for orders of one exact status (the REST API with `status=completed`, another plugin's `wc_get_orders()` by status) does not get archived orders, and reads `shelved`, `shelved-cancel` or `shelved-refund` as their status. WooCommerce's own lists above are covered; a plugin's own query is not.
* Moving an order into or out of Archived from the order screen's status field or through the REST API is an ordinary WooCommerce status change: hooks fire, and Archived to Completed sends the "Completed order" email and stamps a new completed date. Use the bulk actions to stay silent.
* The Analytics Orders report's advanced status filter lists "Archived" three times; no Analytics row ever has that status, so picking it matches nothing.

= Where it works =

* HPOS (High-Performance Order Storage) on and off.
* WooCommerce 10.1 or newer.

= Before you remove the plugin =

Nothing to do: deactivating restores every archived order, as above. Settings, Order archive also has a "Restore every archived order" button that restores them in the background, 200 at a time, without deactivating. Deleting the plugin removes its settings only.

Reporting a security issue: email security@wppoland.com, and under our [coordinated disclosure policy](https://plogins.com/security/) we acknowledge reports within 72 hours, assess within 5 working days, and aim to patch or withdraw a confirmed critical issue within 7 days. Security updates are provided for 5 years from the release of each major version.

== Installation ==

1. Upload the plugin to `/wp-content/plugins/shelvane`, or install it from Plugins, Add New.
2. Activate it. WooCommerce must be active.
3. Archive orders from WooCommerce, Orders, Bulk actions. For auto-archive go to WooCommerce, Settings, Advanced, Order archive.

== Frequently Asked Questions ==

= Are archived orders deleted or moved to another table? =

No. Only the status changes. The order stays in the same table with all its data.

= Can I archive a processing or on-hold order? =

No: open orders are skipped, so nothing waiting for work disappears from view. The order screen's status field offers "Archived" only on completed, cancelled and refunded orders. Code that sets an archive status through the REST API on another status is kept: Shelvane stores that status and restores to it.

= Which date does auto-archive use? =

The date the order was placed. Cancelled and refunded orders have no completed date, so the order date is the one all statuses share.

= Does the customer get an email? =

No, neither on archive nor on restore, and no other plugin sees a status change either. To let other code react, return true from the `shelvane/fire_status_hooks` filter (it receives the order): archive and restore then run as ordinary WooCommerce status changes, still without WooCommerce emails, and webhooks on order.updated fire.

= Where are the settings? =

WooCommerce, Settings, Advanced, Order archive. The Plugins screen links there and to the Archived orders view.

== Screenshots ==

1. The "All" view without archived orders, after a bulk archive.
2. The Archived view lists every archived order with its own count.
3. Settings: auto-archive by age and status, and restoring every archived order.
4. In My account an archived order keeps its normal status.

== Privacy ==

Shelvane stores its settings in your WordPress database and changes the status of old orders to an archive status without moving or copying order data; it sets no cookies and sends nothing off-site. Each archive or restore adds an order note, and a note written by an admin action is stored in the comments table with that admin's display name and email address as its author (automatic runs use "WooCommerce"). Notes stay on the order when you delete the plugin.

Full details: [plogins.com/shelvane/privacy/](https://plogins.com/shelvane/privacy/)

== Changelog ==

= 0.1.4 =
* Docs: the readme now says archive and restore order notes carry the acting admin's display name and email address.


= 0.1.3 =
* Packaging: local session notes and agent config are excluded from the plugin zip.

= 0.1.2 =
* Personal data retention trashes and anonymises archived orders like the status they came from.
* Analytics settings no longer list the archive statuses among excluded and actionable statuses.
* Readme: what still differs.

= 0.1.1 =
* One archive status per status an order is archived from (completed, cancelled, refunded), shown as one "Archived" view, so the legacy Reports screen, total spent, order count and bought-product checks count an archived order like the status it came from. 0.1.0 archives are moved over on update.
* Archive and restore no longer fire status hooks or save the order: no webhooks, ERP syncs or emails. Filter `shelvane/fire_status_hooks` opts back in.
* Deactivation restores every archived order in SQL batches and turns auto-archive off; the Plugins screen shows how many orders it will restore.

= 0.1.0 =
* Archived order status kept out of the "All" view, bulk archive and restore, optional daily auto-archive in batches of 200, previous status kept for Analytics and the customer.
