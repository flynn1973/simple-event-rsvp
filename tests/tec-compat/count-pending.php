<?php
/**
 * Prints the number of pending (unconfirmed) registrations. Run with wp eval-file.
 *
 * @package SimpleEventRSVP
 */

// phpcs:disable -- test script run with wp eval-file, not part of the plugin.
global $wpdb;
echo (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '\\_transient\\_serv\\_p\\_%'" );
