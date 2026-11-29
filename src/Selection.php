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
    /** The order status, stored with the wc- prefix in a varchar(20) column. */
    public const STATUS = 'shelved';

    /** Order meta holding the status the order had before it was archived. */
    public const FROM_META = '_shelvane_from';

    /** Statuses an order may be archived from. */
    public const ARCHIVABLE = ['completed', 'cancelled', 'refunded'];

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
            'status'  => [self::STATUS],
            'limit'   => self::LIMIT,
            'orderby' => 'ID',
            'order'   => 'ASC',
            'return'  => 'ids',
        ];
    }

    /**
     * The status an archived order goes back to: the stored one when it is still registered, else completed.
     *
     * @param array<string> $registered Registered status keys, as wc_get_order_statuses() returns them.
     */
    public static function restoreTo(string $stored, array $registered): string
    {
        $stored = self::unprefix($stored);
        return $stored !== '' && $stored !== self::STATUS && in_array('wc-' . $stored, $registered, true) ? $stored : 'completed';
    }

    public static function unprefix(string $status): string
    {
        return str_starts_with($status, 'wc-') ? substr($status, 3) : $status;
    }
}
