<?php
/**
 * Removes the plugin's options. The room on Hibira is left alone; rooms
 * nobody uses for 30 days are removed by Hibira.
 *
 * @package Hibira_Waiting_Room
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'app_id', 'key', 'secret', 'host', 'enabled', 'room', 'scope', 'products', 'categories', 'skip_staff', 'skip_bots', 'once_per_pass', 'fail_open' ) as $hibira_wr_name ) {
	delete_option( 'hibira_wr_' . $hibira_wr_name );
}
