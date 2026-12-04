<?php
/**
 * Admin side: the Archive and Restore bulk actions on both order screens, the settings section, "restore all"
 * and the Plugins list shortcuts.
 *
 * existing-checked: woocommerce ListTable::handle_bulk_actions - core's mark_<status> action would archive orders
 * of any status and send mail; custom actions reach handle_bulk_actions-{screen}, which is where this hooks in.
 *
 * @package Shelvane
 */

declare(strict_types=1);

namespace Shelvane;

use Automattic\WooCommerce\Utilities\OrderUtil;
use WC_Order;

defined('ABSPATH') || exit;

final class Admin
{
    private const SECTION = 'shelvane';

    public static function register(string $basename): void
    {
        foreach (['edit-shop_order', 'woocommerce_page_wc-orders'] as $screen) {
            add_filter('bulk_actions-' . $screen, [self::class, 'bulkActions']);
            add_filter('handle_bulk_actions-' . $screen, [self::class, 'handleBulk'], 10, 3);
        }
        add_action('admin_notices', [self::class, 'notice']);
        add_action('admin_init', [self::class, 'privacyPolicyContent']);
        add_filter('woocommerce_get_sections_advanced', [self::class, 'section']);
        add_filter('woocommerce_get_settings_advanced', [self::class, 'settings'], 10, 2);
        add_action('admin_post_shelvane_restore_all', [self::class, 'restoreAll']);
        add_filter('plugin_action_links_' . $basename, [self::class, 'actionLinks']);
        add_filter('plugin_row_meta', [self::class, 'rowMeta'], 10, 2);
        self::$basename = $basename;

        // One "Archived" view for the three archive statuses: summed count, widened query, on both order screens.
        add_filter('woocommerce_shop_order_list_table_order_count', [self::class, 'viewCount'], 10, 2);
        add_filter('woocommerce_order_list_table_prepare_items_query_args', [self::class, 'viewQuery']);
        add_filter('wp_count_posts', [self::class, 'postCounts'], 10, 2);
        add_filter('request', [self::class, 'postRequest']);
        add_action('admin_enqueue_scripts', [self::class, 'statusField']);

        // Analytics rows never hold an archive status, so the excluded and actionable status settings leave them out.
        add_filter('woocommerce_settings-wc_admin', [self::class, 'analyticsSettings'], 20);
    }

    /**
     * @param mixed $settings Analytics settings fields.
     * @return mixed
     */
    public static function analyticsSettings(mixed $settings): mixed
    {
        if (! is_array($settings)) {
            return $settings;
        }
        foreach ($settings as $i => $field) {
            if (is_array($field) && isset($field['options']) && is_array($field['options']) && in_array($field['id'] ?? '', ['woocommerce_excluded_report_order_statuses', 'woocommerce_actionable_order_statuses'], true)) {
                $settings[$i]['options'] = array_diff_key($field['options'], array_flip(array_values(Selection::TWINS)));
            }
        }
        return $settings;
    }

    private static string $basename = '';

    /**
     * @param mixed $count  Count for the view.
     * @param mixed $status Statuses the view counts.
     */
    public static function viewCount(mixed $count, mixed $status): int
    {
        if ((array) $status !== ['wc-' . Selection::STATUS]) {
            return (int) $count;
        }
        return Archive::count();
    }

    /**
     * @param array<string, mixed> $args Order query of the HPOS list.
     * @return array<string, mixed>
     */
    public static function viewQuery(array $args): array
    {
        if (isset($args['status']) && (array) $args['status'] === ['wc-' . Selection::STATUS]) {
            $args['status'] = array_map(static fn(string $t): string => 'wc-' . $t, array_values(Selection::TWINS));
        }
        return $args;
    }

    /** Classic orders screen: the Archived link counts all three archive statuses (the All count stays the same). */
    public static function postCounts(mixed $counts, mixed $type): mixed
    {
        if ($type !== 'shop_order' || ! is_object($counts) || ! function_exists('get_current_screen') || get_current_screen()?->id !== 'edit-shop_order') {
            return $counts;
        }
        $counts = clone $counts;
        foreach (Selection::TWINS as $twin) {
            if ($twin !== Selection::STATUS && isset($counts->{'wc-' . $twin})) {
                $counts->{'wc-' . Selection::STATUS} = (int) ($counts->{'wc-' . Selection::STATUS} ?? 0) + (int) $counts->{'wc-' . $twin};
                $counts->{'wc-' . $twin}             = 0;
            }
        }
        return $counts;
    }

    /**
     * @param array<string, mixed> $vars Main query vars of the classic orders screen.
     * @return array<string, mixed>
     */
    public static function postRequest(array $vars): array
    {
        if (($vars['post_type'] ?? '') === 'shop_order' && ($vars['post_status'] ?? '') === 'wc-' . Selection::STATUS) {
            $vars['post_status'] = array_map(static fn(string $t): string => 'wc-' . $t, array_values(Selection::TWINS));
        }
        return $vars;
    }

    /**
     * Order screen status field: of the three "Archived" options keep only the one that fits the order's status, so
     * an open order is never offered one and an archived order keeps its own.
     */
    public static function statusField(): void
    {
        $screen = get_current_screen();
        if ($screen === null || ! in_array($screen->id, ['shop_order', 'woocommerce_page_wc-orders'], true)) {
            return;
        }
        $map = [];
        foreach (Selection::TWINS as $from => $twin) {
            $map['wc-' . $from] = 'wc-' . $twin;
            $map['wc-' . $twin] = 'wc-' . $twin;
        }
        wp_add_inline_script(
            'wc-enhanced-select',
            'jQuery(function(){var s=document.querySelector("select#order_status");if(!s){return;}var m=' . wp_json_encode($map) . ',t=' . wp_json_encode(array_values(array_unique($map))) . ',k=m[s.value];'
            . 'Array.prototype.slice.call(s.options).forEach(function(o){if(t.indexOf(o.value)>-1&&o.value!==k){o.remove();}});});',
            'before'
        );
    }

    /**
     * Plugins screen: says before deactivation how many orders it will restore.
     *
     * @param array<string> $meta Row meta.
     * @param mixed         $file Plugin file.
     * @return array<string>
     */
    public static function rowMeta(array $meta, mixed $file): array
    {
        if ($file !== self::$basename || ! current_user_can('manage_woocommerce')) {
            return $meta;
        }
        $count = Archive::count();
        if ($count > 0) {
            /* translators: %s: number of orders */
            $meta[] = '<strong>' . esc_html(sprintf(_n('Deactivating restores %s archived order to its previous status.', 'Deactivating restores %s archived orders to their previous status.', $count, 'shelvane'), number_format_i18n($count))) . '</strong>';
        }
        return $meta;
    }

    /**
     * @param array<string, string> $actions Bulk actions.
     * @return array<string, string>
     */
    public static function bulkActions(array $actions): array
    {
        $actions['shelvane_archive'] = __('Archive', 'shelvane');
        $actions['shelvane_restore'] = __('Restore from the archive', 'shelvane');
        return $actions;
    }

    /**
     * Core has checked the bulk nonce before this filter runs, on both screens.
     *
     * @param mixed $redirect Redirect URL.
     * @param mixed $action   Bulk action.
     * @param mixed $ids      Selected order ids.
     */
    public static function handleBulk(mixed $redirect, mixed $action, mixed $ids): mixed
    {
        if (! in_array($action, ['shelvane_archive', 'shelvane_restore'], true) || ! current_user_can('edit_shop_orders')) {
            return $redirect;
        }
        $done    = 0;
        $skipped = 0;
        foreach (array_map('absint', (array) $ids) as $id) {
            $order = wc_get_order($id);
            $ok    = $order instanceof WC_Order && current_user_can('edit_shop_order', $id)
                && ($action === 'shelvane_archive' ? Archive::archive($order, true) : Archive::restore($order, true));
            $ok ? ++$done : ++$skipped;
        }
        self::flash($action === 'shelvane_archive' ? 'archived' : 'restored', $done, $skipped);
        return $redirect;
    }

    /** The result of the last action, kept per user for one page view: no request data is read to show it. */
    private static function flash(string $kind, int $done, int $skipped): void
    {
        set_transient('shelvane_notice_' . get_current_user_id(), ['kind' => $kind, 'done' => $done, 'skipped' => $skipped], 300);
    }

    public static function notice(): void
    {
        $key  = 'shelvane_notice_' . get_current_user_id();
        $note = get_transient($key);
        if (! is_array($note)) {
            return;
        }
        delete_transient($key);
        $done    = (int) ($note['done'] ?? 0);
        $skipped = (int) ($note['skipped'] ?? 0);
        switch ($note['kind'] ?? '') {
            case 'archived':
                /* translators: %s: number of orders */
                $text = sprintf(_n('%s order archived.', '%s orders archived.', $done, 'shelvane'), number_format_i18n($done));
                if ($skipped > 0) {
                    /* translators: %s: number of orders */
                    $text .= ' ' . sprintf(_n('%s order skipped: only completed, cancelled and refunded orders can be archived.', '%s orders skipped: only completed, cancelled and refunded orders can be archived.', $skipped, 'shelvane'), number_format_i18n($skipped));
                }
                break;
            case 'restored':
                /* translators: %s: number of orders */
                $text = sprintf(_n('%s order restored to its previous status.', '%s orders restored to their previous status.', $done, 'shelvane'), number_format_i18n($done));
                if ($skipped > 0) {
                    /* translators: %s: number of orders */
                    $text .= ' ' . sprintf(_n('%s order skipped because it is not archived.', '%s orders skipped because they are not archived.', $skipped, 'shelvane'), number_format_i18n($skipped));
                }
                break;
            case 'restore_all':
                $text = __('Restoring every archived order in the background, 200 at a time. Auto-archive is now off.', 'shelvane');
                break;
            default:
                return;
        }
        printf('<div class="notice notice-success is-dismissible"><p>%s</p></div>', esc_html($text));
    }

    /**
     * @param array<string, string> $sections Sections of the Advanced tab.
     * @return array<string, string>
     */
    public static function section(array $sections): array
    {
        $sections[self::SECTION] = __('Order archive', 'shelvane');
        return $sections;
    }

    /**
     * @param array<int, array<string, mixed>> $settings Settings of the current section.
     * @param mixed                            $section  Current section id.
     * @return array<int, array<string, mixed>>
     */
    public static function settings(array $settings, mixed $section): array
    {
        if ($section !== self::SECTION) {
            return $settings;
        }
        $restore = wp_nonce_url(admin_url('admin-post.php?action=shelvane_restore_all'), 'shelvane_restore_all');
        return [
            [
                'title' => __('Order archive', 'shelvane'),
                'type'  => 'title',
                'id'    => 'shelvane_options',
                'desc'  => sprintf(
                    /* translators: %s: link to the Archived orders view */
                    __('Archived orders keep every detail and stay in Analytics with the status they had. They are left out of the "All" view and listed under %s. To archive by hand, select orders and pick "Archive" in Bulk actions.', 'shelvane'),
                    '<a href="' . esc_url(self::archivedUrl()) . '">' . esc_html__('Archived', 'shelvane') . '</a>'
                ),
            ],
            [
                'title'   => __('Auto-archive', 'shelvane'),
                'desc'    => __('Archive old orders automatically once a day', 'shelvane'),
                'id'      => 'shelvane_auto',
                'type'    => 'checkbox',
                'default' => 'no',
            ],
            [
                'title'             => __('Older than (days)', 'shelvane'),
                'desc'              => __('Counted from the date the order was placed. At least 30.', 'shelvane'),
                'desc_tip'          => true,
                'id'                => 'shelvane_days',
                'type'              => 'number',
                'default'           => '365',
                'custom_attributes' => ['min' => (string) Selection::MIN_DAYS, 'step' => '1'],
            ],
            [
                'title'    => __('Statuses to archive', 'shelvane'),
                'desc'     => __('Only these statuses are archived automatically.', 'shelvane'),
                'desc_tip' => true,
                'id'       => 'shelvane_statuses',
                'type'     => 'multiselect',
                'class'    => 'wc-enhanced-select',
                'default'  => ['completed'],
                'options'  => [
                    'completed' => _x('Completed', 'Order status', 'shelvane'),
                    'cancelled' => _x('Cancelled', 'Order status', 'shelvane'),
                    'refunded'  => _x('Refunded', 'Order status', 'shelvane'),
                ],
            ],
            ['type' => 'sectionend', 'id' => 'shelvane_options'],
            [
                'title' => __('Before you remove the plugin', 'shelvane'),
                'type'  => 'title',
                'id'    => 'shelvane_restore',
                'desc'  => __('Deactivating Shelvane restores every archived order to its previous status and turns auto-archive off; reactivating it archives nothing again. To restore them without deactivating, use this button.', 'shelvane')
                    . ' <a class="button" href="' . esc_url($restore) . '">' . esc_html__('Restore every archived order', 'shelvane') . '</a>',
            ],
            ['type' => 'sectionend', 'id' => 'shelvane_restore'],
        ];
    }

    public static function restoreAll(): void
    {
        check_admin_referer('shelvane_restore_all');
        if (! current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('You are not allowed to do this.', 'shelvane'), '', ['response' => 403]);
        }
        update_option('shelvane_auto', 'no');
        if (function_exists('as_enqueue_async_action')) {
            as_enqueue_async_action(Archive::BATCH_HOOK, ['restore'], Archive::GROUP);
        }
        self::flash('restore_all', 0, 0);
        wp_safe_redirect(self::settingsUrl());
        exit;
    }

    /**
     * @param array<string> $links Action links.
     * @return array<string>
     */
    public static function actionLinks(array $links): array
    {
        array_unshift(
            $links,
            sprintf('<a href="%s">%s</a>', esc_url(self::settingsUrl()), esc_html__('Settings', 'shelvane')),
            sprintf('<a href="%s">%s</a>', esc_url(self::archivedUrl()), esc_html__('Archived orders', 'shelvane'))
        );
        return $links;
    }

    private static function settingsUrl(): string
    {
        return admin_url('admin.php?page=wc-settings&tab=advanced&section=' . self::SECTION);
    }

    private static function archivedUrl(): string
    {
        $status = 'wc-' . Selection::STATUS;
        return OrderUtil::custom_orders_table_usage_is_enabled()
            ? admin_url('admin.php?page=wc-orders&status=' . $status)
            : admin_url('edit.php?post_status=' . $status . '&post_type=shop_order');
    }

    /** Adds a pointer to the plugin's privacy notice to the Privacy Policy guide. */
    public static function privacyPolicyContent(): void
    {
        if (! function_exists('wp_add_privacy_policy_content')) {
            return;
        }

        wp_add_privacy_policy_content(
            'Shelvane - Order Archive for WooCommerce',
            wp_kses_post(wpautop(sprintf(
                /* translators: %s: link to the privacy notice */
                __('What this plugin stores and sends is described at %s.', 'shelvane'),
                '<a href="https://plogins.com/shelvane/privacy/">plogins.com/shelvane/privacy/</a>',
            ))),
        );
    }
}
