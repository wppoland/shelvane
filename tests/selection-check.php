<?php
/**
 * Runnable check for the auto-archive batch selection: php tests/selection-check.php (exit 1 on a failure).
 *
 * existing-checked: plogins-plugins/seekvane/tests/matcher-check.php - same shape, other plugin.
 *
 * @package Shelvane
 */

declare(strict_types=1);

define('ABSPATH', __DIR__ . '/');
require dirname(__DIR__) . '/src/Selection.php';

use Shelvane\Selection;

$now    = 1_800_000_000;
$failed = 0;
$check  = static function (string $label, bool $ok) use (&$failed): void {
    $failed += $ok ? 0 : 1;
    printf("%s  %s\n", $ok ? 'PASS' : 'FAIL', $label);
};

$check('status slug with wc- prefix fits varchar(20)', strlen('wc-' . Selection::STATUS) <= 20);
$check('off by default returns no batch', Selection::archiveArgs(false, 365, ['completed'], $now) === null);
$check('no status picked returns no batch', Selection::archiveArgs(true, 365, [], $now) === null);
$check('only unknown statuses return no batch', Selection::archiveArgs(true, 365, ['processing', 'on-hold'], $now) === null);

$args = Selection::archiveArgs(true, 365, ['completed'], $now);
$check('completed, 365 days: status', ($args['status'] ?? null) === ['completed']);
$check('completed, 365 days: cutoff', ($args['date_created'] ?? null) === '<' . ($now - 365 * 86400));
$check('batch capped at 200', ($args['limit'] ?? null) === 200 && Selection::LIMIT === 200);
$check('first page only, oldest first, ids', ! isset($args['offset']) && ! isset($args['paged']) && $args['order'] === 'ASC' && $args['return'] === 'ids');
$check('no meta_query (dropped on the posts datastore)', ! isset($args['meta_query']));

$args = Selection::archiveArgs(true, 90, ['wc-cancelled', 'refunded', 'processing', 'completed'], $now);
$check('prefixed and mixed statuses keep only archivable ones', $args['status'] === ['completed', 'cancelled', 'refunded']);

$args = Selection::archiveArgs(true, 5, ['completed'], $now);
$check('fewer than 30 days is raised to 30', $args['date_created'] === '<' . ($now - 30 * 86400));

$check('restore batch takes archived orders, 200 at a time', Selection::restoreArgs()['status'] === ['shelved'] && Selection::restoreArgs()['limit'] === 200);

$registered = ['wc-pending', 'wc-processing', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-shelved'];
$check('restore to stored status', Selection::restoreTo('cancelled', $registered) === 'cancelled');
$check('restore to stored prefixed status', Selection::restoreTo('wc-refunded', $registered) === 'refunded');
$check('restore with no stored status goes to completed', Selection::restoreTo('', $registered) === 'completed');
$check('restore to an unregistered status goes to completed', Selection::restoreTo('gone-status', $registered) === 'completed');
$check('restore never targets the archive itself', Selection::restoreTo('shelved', $registered) === 'completed');

exit($failed > 0 ? 1 : 0);
