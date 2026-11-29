<?php
/**
 * Which orders one batch archives or restores, as wc_get_orders() arguments. No WordPress calls, so the
 * check in tests/selection-check.php runs on plain PHP.
 *
 * existing-checked: plogins-plugins/seekvane/src/Matcher.php - other plugin; Shelvane has no shared code to extend.
 *
 * @package Shelvane
 */

declare(strict_types=1);

namespace Shelvane;

defined('ABSPATH') || exit;

final class Selection
{
    /** The archive status of completed orders, and the slug of the one "Archived" view. Stored with wc- in a varchar(20) column. */
    public const STATUS = 'shelved';

    /**
     * One archive status per archivable status, so every list of statuses WooCommerce reads (paid, legacy reports,
     * refund parents) can take an archived order exactly where it took the original one.
     */
    public const TWINS = ['completed' => self::STATUS, 'cancelled' => 'shelved-cancel', 'refunded' => 'shelved-refund'];

    /** Order meta holding the status the order had before it was archived. */
    public const FROM_META = '_shelvane_from';

    /** Statuses an order may be archived from. */
    public const ARCHIVABLE = ['completed', 'cancelled', 'refunded'];

    /** Rows one SQL batch changes on deactivation and migration. */
    public const SQL_LIMIT = 500;

    /** Orders changed per batch. */
    public const LIMIT = 200;

    /** Shortest age the auto-archive accepts, in days. */
    public const MIN_DAYS = 30;

    /**
     * Arguments for the next auto-archive batch, or null when auto-archive is off or has no status to take.
     *
     * The loop changes the status it selects on, so it always reads the first page: no offset, no paging.
     *
     * @param array<mixed> $statuses Statuses picked in the settings (with or without wc- prefix).
     * @return array<string, mixed>|null
     */
    public static function archiveArgs(bool $enabled, int $days, array $statuses, int $now): ?array
    {
        $statuses = array_values(array_intersect(self::ARCHIVABLE, array_map(static fn($s): string => self::unprefix((string) $s), $statuses)));
        if (! $enabled || $statuses === []) {
            return null;
        }
        return [
            'type'         => 'shop_order',
            'status'       => $statuses,
            'date_created' => '<' . ($now - max(self::MIN_DAYS, $days) * 86400),
            'limit'        => self::LIMIT,
            'orderby'      => 'ID',
            'order'        => 'ASC',
            'return'       => 'ids',
        ];
    }

    /**
     * Arguments for the next "restore all" batch.
     *
     * @return array<string, mixed>
     */
    public static function restoreArgs(): array
    {
        return [
            'type'    => 'shop_order',
            'status'  => array_values(self::TWINS),
            'limit'   => self::LIMIT,
            'orderby' => 'ID',
            'order'   => 'ASC',
            'return'  => 'ids',
        ];
    }

    /** The archive status for an order now in $status, or null when that status is not archivable. */
    public static function twinFor(string $status): ?string
    {
        return self::TWINS[self::unprefix($status)] ?? null;
    }

    public static function isTwin(string $status): bool
    {
        return in_array(self::unprefix($status), self::TWINS, true);
    }

    /**
     * A status list with the archive status of every listed status added, keeping the list's wc- form.
     *
     * @param array<mixed> $statuses Status slugs, with or without wc- prefix.
     * @return array<mixed>
     */
    public static function withTwins(array $statuses): array
    {
        foreach ($statuses as $status) {
            $twin = is_string($status) ? self::twinFor($status) : null;
            if ($twin !== null) {
                $statuses[] = (str_starts_with($status, 'wc-') ? 'wc-' : '') . $twin;
            }
        }
        return array_values(array_unique($statuses));
    }

    /**
     * The status an archived order goes back to: the stored one when it is still registered (an order put into an
     * archive status from another status through the REST API), else the status its archive status stands for.
     *
     * @param array<string> $registered Registered status keys, as wc_get_order_statuses() returns them.
     */
    public static function restoreTo(string $stored, array $registered, string $archived = self::STATUS): string
    {
        $stored = self::unprefix($stored);
        if ($stored !== '' && ! self::isTwin($stored) && in_array('wc-' . $stored, $registered, true)) {
            return $stored;
        }
        $source = array_search(self::unprefix($archived), self::TWINS, true);
        return is_string($source) ? $source : 'completed';
    }

    public static function unprefix(string $status): string
    {
        return str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
    }
}
