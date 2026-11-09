<?php
/**
 * Plugin Name:          Hibira Waiting Room
 * Plugin URI:           https://hibira.io/guides/woocommerce
 * Description:          A fair virtual queue for product drops and flash sales. Shoppers wait their turn on a Hibira waiting room, come back with a signed pass, and the pass is checked again at checkout.
 * Version:              0.1.0
 * Requires at least:    6.5
 * Requires PHP:         7.4
 * Requires Plugins:     woocommerce
 * WC requires at least: 8.0
 * WC tested up to:      10.3
 * Author:               Hibira
 * Author URI:           https://hibira.io/?utm_source=woocommerce&utm_medium=plugin&utm_campaign=waiting-room
 * License:              GPL-2.0-or-later
 * License URI:          https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:          hibira-waiting-room
 *
 * @package Hibira_Waiting_Room
 */

defined( 'ABSPATH' ) || exit;

define( 'HIBIRA_WR_VERSION', '0.1.0' );
define( 'HIBIRA_WR_FILE', __FILE__ );
define( 'HIBIRA_WR_DIR', plugin_dir_path( __FILE__ ) );
define( 'HIBIRA_WR_URL', plugin_dir_url( __FILE__ ) );

require_once HIBIRA_WR_DIR . 'includes/class-hibira-wr-pass.php';
require_once HIBIRA_WR_DIR . 'includes/class-hibira-wr-client.php';
require_once HIBIRA_WR_DIR . 'includes/class-hibira-wr.php';
require_once HIBIRA_WR_DIR . 'includes/class-hibira-wr-gate.php';
require_once HIBIRA_WR_DIR . 'includes/class-hibira-wr-checkout.php';

add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HIBIRA_WR_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', HIBIRA_WR_FILE, true );
		}
	}
);

add_action(
	'plugins_loaded',
	function () {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}
		Hibira_WR_Gate::init();
		Hibira_WR_Checkout::init();
		if ( is_admin() ) {
			require_once HIBIRA_WR_DIR . 'includes/class-hibira-wr-admin.php';
			Hibira_WR_Admin::init();
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( HIBIRA_WR_FILE ),
	function ( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=hibira-waiting-room' ) ) . '">' . esc_html__( 'Settings', 'hibira-waiting-room' ) . '</a>' );
		return $links;
	}
);
