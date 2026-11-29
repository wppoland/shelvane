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

foreach (Selection::TWINS as $twin) {
    $check("archive status wc-$twin fits varchar(20)", strlen('wc-' . $twin) <= 20);
}
$check('one archive status per archivable status', array_keys(Selection::TWINS) === Selection::ARCHIVABLE && Selection::TWINS['completed'] === Selection::STATUS);
$check('twin of completed, prefixed cancelled, none for processing', Selection::twinFor('completed') === 'shelved' && Selection::twinFor('wc-cancelled') === 'shelved-cancel' && Selection::twinFor('processing') === null);
$check('paid list gains only the completed archive', Selection::withTwins(['processing', 'completed']) === ['processing', 'completed', 'shelved']);
$check('legacy report list keeps refunded apart from cancelled', Selection::withTwins(['completed', 'processing', 'on-hold', 'refunded']) === ['completed', 'processing', 'on-hold', 'refunded', 'shelved', 'shelved-refund']);
$check('prefixed list gains prefixed twins, no duplicates', Selection::withTwins(['wc-refunded', 'wc-refunded', 'wc-shelved-refund']) === ['wc-refunded', 'wc-shelved-refund']);
$check('a list with no archivable status is unchanged', Selection::withTwins(['processing', 'on-hold']) === ['processing', 'on-hold']);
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

$check('restore batch takes all three archive statuses, 200 at a time', Selection::restoreArgs()['status'] === ['shelved', 'shelved-cancel', 'shelved-refund'] && Selection::restoreArgs()['limit'] === 200);

$registered = ['wc-pending', 'wc-processing', 'wc-completed', 'wc-cancelled', 'wc-refunded', 'wc-shelved'];
$check('restore to stored status', Selection::restoreTo('cancelled', $registered) === 'cancelled');
$check('restore to stored prefixed status', Selection::restoreTo('wc-refunded', $registered) === 'refunded');
$check('restore with no stored status goes to completed', Selection::restoreTo('', $registered) === 'completed');
$check('restore with no stored status reads the archive status', Selection::restoreTo('', $registered, 'wc-shelved-refund') === 'refunded' && Selection::restoreTo('', $registered, 'shelved-cancel') === 'cancelled');
$check('stored status wins over the archive status (REST from processing)', Selection::restoreTo('processing', [...$registered, 'wc-processing'], 'shelved') === 'processing');
$check('a stored archive status is ignored', Selection::restoreTo('shelved-cancel', $registered, 'shelved-refund') === 'refunded');
$check('restore to an unregistered status goes to completed', Selection::restoreTo('gone-status', $registered) === 'completed');
$check('restore never targets the archive itself', Selection::restoreTo('shelved', $registered) === 'completed');

exit($failed > 0 ? 1 : 0);
