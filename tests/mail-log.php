<?php
/**
 * wp-env helper, mapped as a mu-plugin by .wp-env.override.json: appends every wp_mail() attempt to
 * wp-content/mail.log, so a test can show that archive and restore send nothing.
 *
 * existing-checked: plogins-plugins/seekvane/tests - no mail helper there; wp-env has no mail catcher.
 *
 * @package Shelvane
 */

add_filter(
    'wp_mail',
    static function ($a) {
        $to = is_array($a['to']) ? implode(',', $a['to']) : $a['to'];
        file_put_contents(WP_CONTENT_DIR . '/mail.log', gmdate('c') . ' ' . $to . ' | ' . $a['subject'] . "\n", FILE_APPEND); // phpcs:ignore
        return $a;
    },
    1
);
