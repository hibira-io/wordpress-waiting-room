<?php
/**
 * Checks the pass again where it matters: adding a waiting room product to
 * the cart and placing the order (classic checkout and the checkout block),
 * and records the queue number on the order so each number buys once.
 *
 * @package Hibira_Waiting_Room
 */

defined( 'ABSPATH' ) || exit;

class Hibira_WR_Checkout {

	const META_TICKET = '_hibira_wr_ticket';
	const META_NUMBER = '_hibira_wr_number';

	public static function init() {
		add_filter( 'woocommerce_add_to_cart_validation', array( __CLASS__, 'add_to_cart_validation' ), 10, 4 );
		add_action( 'woocommerce_store_api_validate_add_to_cart', array( __CLASS__, 'store_api_add_to_cart' ), 10, 1 );
		add_action( 'woocommerce_after_checkout_validation', array( __CLASS__, 'classic_validation' ), 10, 2 );
		add_action( 'woocommerce_checkout_create_order', array( __CLASS__, 'classic_create_order' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( __CLASS__, 'block_checkout' ), 10, 1 );
		add_action( 'woocommerce_before_pay_action', array( __CLASS__, 'classic_pay' ), 10, 1 );
		add_action( 'woocommerce_store_api_checkout_order_processed', array( __CLASS__, 'block_pay' ), 10, 1 );
		add_action( 'woocommerce_admin_order_data_after_order_details', array( __CLASS__, 'admin_order_note' ) );
	}

	/** True when the cart holds something only shoppers with a pass may buy. */
	public static function cart_needs_pass() {
		if ( ! Hibira_WR::active() || ! function_exists( 'WC' ) || ! WC()->cart ) {
			return false;
		}
		if ( 'products' !== Hibira_WR::get( 'scope' ) ) {
			return ! WC()->cart->is_empty();
		}
		foreach ( WC()->cart->get_cart() as $item ) {
			$id = ! empty( $item['variation_id'] ) ? $item['variation_id'] : $item['product_id'];
			if ( Hibira_WR::product_protected( $id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Why the shopper may not go on, or '' when they may.
	 *
	 * @param WC_Order|null $order The order being placed, left out of the repeat check.
	 */
	public static function refusal( $order = null ) {
		if ( Hibira_WR::bypass( true ) ) {
			return '';
		}
		$pass = Hibira_WR::current_pass();
		if ( ! $pass ) {
			return Hibira_WR::failed_open() ? '' : self::queue_message();
		}
		if ( Hibira_WR::on( 'once_per_pass' ) && '' !== $pass['ticket'] && self::ticket_used( $pass['ticket'], $order ? $order->get_id() : 0 ) ) {
			return self::used_message();
		}
		return '';
	}

	private static function used_message() {
		return __( 'This place in line has already been used for an order. Each place in the waiting room can check out once.', 'hibira-waiting-room' );
	}

	/**
	 * True when this order's place in line has since paid for another order.
	 * Goes by the ticket on the order, since a payment link works without the pass cookie.
	 *
	 * @param WC_Order $order
	 */
	private static function paid_elsewhere( $order ) {
		if ( ! Hibira_WR::active() || ! Hibira_WR::on( 'once_per_pass' ) || Hibira_WR::bypass( true ) ) {
			return false;
		}
		$ticket = (string) $order->get_meta( self::META_TICKET );
		return '' !== $ticket && self::ticket_used( $ticket, $order->get_id() );
	}

	/**
	 * Paying for an existing order on the order-pay page. WooCommerce takes no payment while there is an error notice.
	 *
	 * @param WC_Order $order
	 */
	public static function classic_pay( $order ) {
		if ( self::paid_elsewhere( $order ) ) {
			wc_add_notice( self::used_message(), 'error' );
		}
	}

	/**
	 * The last step before the checkout block or the Store API takes a payment, for new and existing orders.
	 *
	 * @param WC_Order $order
	 */
	public static function block_pay( $order ) {
		if ( self::paid_elsewhere( $order ) ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'hibira_waiting_room', esc_html( self::used_message() ), 403 );
		}
	}

	/** @param string $return_url Where the shopper comes back to; the checkout when empty. */
	public static function queue_message( $return_url = '' ) {
		$url = Hibira_WR::waiting_page_url( '' === $return_url ? wc_get_checkout_url() : $return_url );
		/* translators: %s: link to the waiting room. */
		return sprintf( __( 'This sale uses a waiting room so everyone gets a fair turn. Please %s first; you will come back here when it is your turn.', 'hibira-waiting-room' ), '<a href="' . esc_url( $url ) . '">' . esc_html__( 'join the waiting room', 'hibira-waiting-room' ) . '</a>' );
	}

	public static function add_to_cart_validation( $passed, $product_id, $quantity = 1, $variation_id = 0 ) {
		if ( ! $passed || ! Hibira_WR::active() || ! Hibira_WR::product_protected( $variation_id ? $variation_id : $product_id ) ) {
			return $passed;
		}
		if ( Hibira_WR::bypass( true ) || Hibira_WR::current_pass() || Hibira_WR::failed_open() ) {
			return $passed;
		}
		wc_add_notice( self::queue_message( (string) get_permalink( $product_id ) ), 'error' );
		return false;
	}

	/** @param WC_Product $product */
	public static function store_api_add_to_cart( $product ) {
		if ( ! Hibira_WR::active() || ! $product || ! Hibira_WR::product_protected( $product->get_id() ) ) {
			return;
		}
		if ( Hibira_WR::bypass( true ) || Hibira_WR::current_pass() || Hibira_WR::failed_open() ) {
			return;
		}
		throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'hibira_waiting_room', esc_html( wp_strip_all_tags( self::queue_message( (string) get_permalink( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ) ) ), 403 );
	}

	/** @param WP_Error $errors */
	public static function classic_validation( $data, $errors ) {
		if ( ! self::cart_needs_pass() ) {
			return;
		}
		$why = self::refusal();
		if ( '' !== $why ) {
			$errors->add( 'hibira_waiting_room', $why );
		}
	}

	/** @param WC_Order $order */
	public static function classic_create_order( $order ) {
		self::record( $order );
	}

	/** @param WC_Order $order */
	public static function block_checkout( $order ) {
		if ( ! self::cart_needs_pass() ) {
			return;
		}
		$why = self::refusal( $order );
		if ( '' !== $why ) {
			throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException( 'hibira_waiting_room', esc_html( wp_strip_all_tags( $why ) ), 403 );
		}
		self::record( $order );
	}

	/** Stores the queue number and ticket on the order. */
	private static function record( $order ) {
		if ( ! self::cart_needs_pass() ) {
			return;
		}
		$pass = Hibira_WR::current_pass();
		if ( ! $pass ) {
			return;
		}
		$order->update_meta_data( self::META_TICKET, $pass['ticket'] );
		$order->update_meta_data( self::META_NUMBER, $pass['number'] );
	}

	/**
	 * True when another order that is paid or on hold already used this ticket.
	 * Unpaid and failed orders do not count, so a shopper can retry a payment.
	 */
	public static function ticket_used( $ticket, $except_order_id = 0 ) {
		$statuses = array_map(
			function ( $status ) {
				return 'wc-' . $status;
			},
			array_unique( array_merge( wc_get_is_paid_statuses(), array( 'on-hold' ) ) )
		);
		$args     = array(
			'limit'  => 2,
			'return' => 'ids',
			'status' => $statuses,
		);
		// wc_get_orders() drops meta_query without a word when orders are stored as posts, and meta_key when they are not.
		if ( \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled() ) {
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- one indexed lookup at checkout.
				array(
					'key'   => self::META_TICKET,
					'value' => $ticket,
				),
			);
		} else {
			$args['meta_key']   = self::META_TICKET; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one indexed lookup at checkout.
			$args['meta_value'] = $ticket; // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- as above.
		}
		$ids = wc_get_orders( $args );
		foreach ( $ids as $id ) {
			if ( (int) $id !== (int) $except_order_id ) {
				return true;
			}
		}
		return false;
	}

	/** @param WC_Order $order */
	public static function admin_order_note( $order ) {
		$number = $order->get_meta( self::META_NUMBER );
		if ( '' === $number ) {
			return;
		}
		/* translators: %s: the shopper's number in the waiting room. */
		echo '<p class="form-field form-field-wide">' . esc_html( sprintf( __( 'Waiting room: place #%s', 'hibira-waiting-room' ), number_format_i18n( (int) $number ) ) ) . '</p>';
	}
}
