<?php
/**
 * Settings, the pass cookie and the API client.
 *
 * @package Hibira_Waiting_Room
 */

defined( 'ABSPATH' ) || exit;

class Hibira_WR {

	const PREFIX = 'hibira_wr_';

	/** Defaults of every option, without the prefix. */
	public static function defaults() {
		return array(
			'app_id'        => '',
			'key'           => '',
			'secret'        => '',
			'host'          => 'ws.hibira.io',
			'enabled'       => 'no',
			'room'          => 'shop',
			'scope'         => 'products',
			'products'      => array(),
			'categories'    => array(),
			'skip_staff'    => 'yes',
			'skip_bots'     => 'yes',
			'once_per_pass' => 'yes',
			'fail_open'     => 'no',
		);
	}

	/** An option; HIBIRA_APP_ID / HIBIRA_APP_KEY / HIBIRA_APP_SECRET / HIBIRA_HOST constants win. */
	public static function get( $name ) {
		$constants = array(
			'app_id' => 'HIBIRA_APP_ID',
			'key'    => 'HIBIRA_APP_KEY',
			'secret' => 'HIBIRA_APP_SECRET',
			'host'   => 'HIBIRA_HOST',
		);
		if ( isset( $constants[ $name ] ) && defined( $constants[ $name ] ) ) {
			return (string) constant( $constants[ $name ] );
		}
		$defaults = self::defaults();
		return get_option( self::PREFIX . $name, isset( $defaults[ $name ] ) ? $defaults[ $name ] : '' );
	}

	public static function on( $name ) {
		return 'yes' === self::get( $name );
	}

	public static function configured() {
		return '' !== trim( (string) self::get( 'app_id' ) ) && '' !== trim( (string) self::get( 'key' ) ) && '' !== trim( (string) self::get( 'secret' ) );
	}

	/** True when shoppers are being sent through the waiting room. */
	public static function active() {
		return self::configured() && self::on( 'enabled' );
	}

	/** The room name: 1 to 64 letters, digits, - or _. */
	public static function room() {
		$room = preg_replace( '/[^A-Za-z0-9_-]/', '', (string) self::get( 'room' ) );
		return '' === $room ? 'shop' : substr( $room, 0, 64 );
	}

	/** https://ws.hibira.io, or http://127.0.0.1:6001 for a local server. */
	public static function base_url() {
		$host = rtrim( trim( (string) self::get( 'host' ) ), '/' );
		if ( '' === $host ) {
			$host = 'ws.hibira.io';
		}
		if ( preg_match( '#^https?://#', $host ) ) {
			return $host;
		}
		return 'https://' . preg_replace( '#^wss?://#', '', $host );
	}

	/**
	 * Whether shoppers can reach the waiting page right now, for the
	 * "let shoppers in if the waiting room can't be reached" rule. One check
	 * per room is kept for 15 seconds, so a busy store sends at most one
	 * check every 15 seconds.
	 */
	public static function queue_reachable() {
		$cache = self::PREFIX . 'up_' . md5( self::base_url() . '|' . self::get( 'key' ) . '|' . self::room() );
		$known = get_transient( $cache );
		if ( 'yes' === $known || 'no' === $known ) {
			return 'yes' === $known;
		}
		/**
		 * Filters how long, in seconds, to wait for the waiting page before letting a shopper in.
		 *
		 * @param float $timeout
		 */
		$timeout = (float) apply_filters( 'hibira_wr_fail_open_timeout', 1.5 );
		$up      = self::client()->reachable( self::room(), $timeout );
		set_transient( $cache, $up ? 'yes' : 'no', 15 );
		return $up;
	}

	/** True when the fail-open rule is on and the waiting page can't be reached right now. */
	public static function failed_open() {
		return self::on( 'fail_open' ) && ! self::queue_reachable();
	}

	/** @return Hibira_WR_Client */
	public static function client() {
		$client = new Hibira_WR_Client( trim( self::get( 'app_id' ) ), trim( self::get( 'key' ) ), trim( self::get( 'secret' ) ), self::base_url() );
		/**
		 * Filters the waiting room API client (tests swap the transport).
		 *
		 * @param Hibira_WR_Client $client
		 */
		return apply_filters( 'hibira_wr_client', $client );
	}

	/** The secrets a pass may be signed with. Add the old one during a rotation with the filter. */
	public static function secrets() {
		/**
		 * Filters the app secrets accepted for passes.
		 *
		 * @param string[] $secrets
		 */
		return (array) apply_filters( 'hibira_wr_secrets', array( trim( self::get( 'secret' ) ) ) );
	}

	/** Checks a pass for this app and room. @return array|null Claims. */
	public static function verify( $pass ) {
		return Hibira_WR_Pass::verify( $pass, self::secrets(), trim( self::get( 'app_id' ) ), self::room() );
	}

	public static function cookie_name() {
		return 'hibira_wr_' . self::room();
	}

	/** The valid pass in this browser's cookie, as claims plus the pass itself under "pass". */
	public static function current_pass() {
		static $memo = array();

		$name = self::cookie_name();
		if ( array_key_exists( $name, $memo ) ) {
			return $memo[ $name ];
		}
		$raw           = isset( $_COOKIE[ $name ] ) ? sanitize_text_field( wp_unslash( $_COOKIE[ $name ] ) ) : '';
		$claims        = '' === $raw ? null : self::verify( $raw );
		$memo[ $name ] = $claims ? $claims + array( 'pass' => $raw ) : null;
		return $memo[ $name ];
	}

	/** Stores a pass in an HttpOnly cookie until it expires. */
	public static function set_cookie( $pass, $expires ) {
		$_COOKIE[ self::cookie_name() ] = $pass;
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			self::cookie_name(),
			$pass,
			array(
				'expires'  => (int) $expires,
				'path'     => COOKIEPATH ? COOKIEPATH : '/',
				'domain'   => COOKIE_DOMAIN ? COOKIE_DOMAIN : '',
				'secure'   => is_ssl(),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	/** The hosted waiting page for this room, sending the shopper back to $return_url. */
	public static function waiting_page_url( $return_url ) {
		$url = self::base_url() . '/wait/' . rawurlencode( trim( self::get( 'key' ) ) ) . '/' . rawurlencode( self::room() );
		$url = add_query_arg(
			array(
				'return' => rawurlencode( $return_url ),
				'lang'   => self::language(),
			),
			$url
		);
		/**
		 * Filters the waiting page address shoppers are sent to.
		 *
		 * @param string $url
		 * @param string $return_url
		 */
		return apply_filters( 'hibira_wr_waiting_page_url', $url, $return_url );
	}

	/** The waiting page language closest to the site's: en, zh-TW, zh-CN, ja, ko, th or vi. */
	public static function language() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$map    = array(
			'zh_TW' => 'zh-TW',
			'zh_HK' => 'zh-TW',
			'zh_CN' => 'zh-CN',
			'zh_SG' => 'zh-CN',
		);
		if ( isset( $map[ $locale ] ) ) {
			return $map[ $locale ];
		}
		$lang = strtolower( substr( $locale, 0, 2 ) );
		return in_array( $lang, array( 'ja', 'ko', 'th', 'vi' ), true ) ? $lang : 'en';
	}

	/** Product IDs set to wait. @return int[] */
	public static function product_ids() {
		$ids = self::get( 'products' );
		if ( ! is_array( $ids ) ) {
			$ids = explode( ',', (string) $ids );
		}
		return array_values( array_filter( array_map( 'absint', $ids ) ) );
	}

	/** @return int[] */
	public static function category_ids() {
		return array_values( array_filter( array_map( 'absint', (array) self::get( 'categories' ) ) ) );
	}

	/** True when buying this product needs a pass. */
	public static function product_protected( $product_id ) {
		$scope = self::get( 'scope' );
		if ( 'products' !== $scope ) {
			return true;
		}
		$product_id = absint( $product_id );
		$parent     = wp_get_post_parent_id( $product_id );
		$ids        = self::product_ids();
		if ( in_array( $product_id, $ids, true ) || ( $parent && in_array( $parent, $ids, true ) ) ) {
			return true;
		}
		$cats = self::category_ids();
		if ( $cats ) {
			$check = $parent ? $parent : $product_id;
			$terms = wc_get_product_term_ids( $check, 'product_cat' );
			if ( array_intersect( $cats, $terms ) ) {
				return true;
			}
		}
		return false;
	}

	/** True when the current visitor never waits: shop staff (if set) and, on pages only, search engines. */
	public static function bypass( $for_checkout = false ) {
		if ( self::on( 'skip_staff' ) && current_user_can( 'manage_woocommerce' ) ) {
			return true;
		}
		if ( ! $for_checkout && self::on( 'skip_bots' ) && self::is_crawler() ) {
			return true;
		}
		/**
		 * Filters whether the current visitor skips the waiting room.
		 *
		 * @param bool $bypass
		 * @param bool $for_checkout True when placing an order or adding to cart.
		 */
		return (bool) apply_filters( 'hibira_wr_bypass', false, $for_checkout );
	}

	private static function is_crawler() {
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		return '' !== $ua && 1 === preg_match( '/googlebot|bingbot|yandexbot|duckduckbot|baiduspider|applebot|slurp|facebookexternalhit|twitterbot|linkedinbot/i', $ua );
	}
}
