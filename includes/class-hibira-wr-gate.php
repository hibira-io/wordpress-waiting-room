<?php
/**
 * Sends shoppers without a pass to the waiting room, and turns the pass they
 * bring back (?hibira_pass=) into a cookie.
 *
 * @package Hibira_Waiting_Room
 */

defined( 'ABSPATH' ) || exit;

class Hibira_WR_Gate {

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'template_redirect' ), 1 );
	}

	public static function template_redirect() {
		if ( ! Hibira_WR::active() ) {
			return;
		}
		// The pass comes back from Hibira's waiting page on a plain GET; it is
		// signed, so it is checked here instead of with a nonce.
		if ( isset( $_GET['hibira_pass'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$raw    = sanitize_text_field( wp_unslash( $_GET['hibira_pass'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			$claims = Hibira_WR::verify( $raw );
			if ( $claims ) {
				Hibira_WR::set_cookie( $raw, $claims['expires'] );
			}
			nocache_headers();
			wp_safe_redirect( remove_query_arg( 'hibira_pass', self::current_url() ), 302, 'Hibira Waiting Room' );
			exit;
		}
		if ( ! self::protected_request() ) {
			return;
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- the constant page caching plugins read.
		}
		nocache_headers();
		if ( Hibira_WR::bypass() || Hibira_WR::current_pass() ) {
			return;
		}
		if ( Hibira_WR::on( 'fail_open' ) && ! Hibira_WR::queue_reachable() ) {
			/**
			 * Fires when a shopper is let in because the waiting page could not be reached.
			 *
			 * @param string $url The page the shopper asked for.
			 */
			do_action( 'hibira_wr_fail_open', self::current_url() );
			return;
		}
		wp_redirect( Hibira_WR::waiting_page_url( self::current_url() ), 302, 'Hibira Waiting Room' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- the waiting page is on the Hibira host.
		exit;
	}

	/** True when this page needs a pass. */
	public static function protected_request() {
		if ( is_wc_endpoint_url( 'order-received' ) || is_wc_endpoint_url( 'order-pay' ) ) {
			return false;
		}
		$scope = Hibira_WR::get( 'scope' );
		if ( 'store' === $scope ) {
			$hit = is_woocommerce() || is_cart() || is_checkout();
		} elseif ( 'checkout' === $scope ) {
			$hit = is_checkout();
		} else {
			$hit = ( is_product() && Hibira_WR::product_protected( get_queried_object_id() ) )
				|| ( is_checkout() && Hibira_WR_Checkout::cart_needs_pass() );
		}
		/**
		 * Filters whether the current page sends visitors without a pass to the waiting room.
		 *
		 * @param bool $hit
		 */
		return (bool) apply_filters( 'hibira_wr_protected_request', $hit );
	}

	/** The address of this request, to come back to after the wait. */
	public static function current_url() {
		$uri  = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		$home = wp_parse_url( home_url() );
		$port = isset( $home['port'] ) ? ':' . $home['port'] : '';
		return $home['scheme'] . '://' . $home['host'] . $port . '/' . ltrim( $uri, '/' );
	}
}
