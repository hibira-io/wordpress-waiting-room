<?php
/**
 * WooCommerce → Waiting room: the room's live status and controls (kept on
 * Hibira), and which pages send shoppers through it (kept in WordPress).
 *
 * @package Hibira_Waiting_Room
 */

defined( 'ABSPATH' ) || exit;

class Hibira_WR_Admin {

	const PAGE = 'hibira-waiting-room';
	const CAP  = 'manage_woocommerce';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 60 );
		add_action( 'admin_init', array( __CLASS__, 'register' ) );
		add_action( 'admin_post_hibira_wr_room', array( __CLASS__, 'save_room' ) );
		add_action( 'admin_post_hibira_wr_state', array( __CLASS__, 'set_state' ) );
		add_action( 'admin_post_hibira_wr_admit', array( __CLASS__, 'admit' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
	}

	public static function menu() {
		add_submenu_page( 'woocommerce', __( 'Waiting room', 'hibira-waiting-room' ), __( 'Waiting room', 'hibira-waiting-room' ), self::CAP, self::PAGE, array( __CLASS__, 'render' ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, self::PAGE ) ) {
			return;
		}
		wp_enqueue_style( 'hibira-wr-admin', HIBIRA_WR_URL . 'assets/css/admin.css', array(), HIBIRA_WR_VERSION );
		wp_enqueue_script( 'wc-enhanced-select' );
		wp_enqueue_style( 'woocommerce_admin_styles' );
		wp_enqueue_style( 'wp-color-picker' );
		wp_enqueue_script( 'wp-color-picker' );
		wp_add_inline_script( 'wp-color-picker', 'jQuery(function($){$(".hibira-wr-color").wpColorPicker();});' );
	}

	public static function register() {
		$p     = Hibira_WR::PREFIX;
		$group = 'hibira_wr';
		$text  = array( 'sanitize_callback' => 'sanitize_text_field' );
		$yesno = array(
			'sanitize_callback' => function ( $v ) {
				return 'yes' === $v ? 'yes' : 'no';
			},
		);
		register_setting( $group, $p . 'app_id', $text );
		register_setting( $group, $p . 'key', $text );
		register_setting(
			$group,
			$p . 'secret',
			array(
				'sanitize_callback' => function ( $v ) {
					$v = sanitize_text_field( (string) $v );
					// An empty box keeps the saved secret; it is never printed back.
					return '' === $v ? (string) get_option( Hibira_WR::PREFIX . 'secret', '' ) : $v;
				},
			)
		);
		register_setting( $group, $p . 'host', $text );
		register_setting( $group, $p . 'enabled', $yesno );
		register_setting(
			$group,
			$p . 'room',
			array(
				'sanitize_callback' => function ( $v ) {
					$v = substr( preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $v ), 0, 64 );
					return '' === $v ? 'shop' : $v;
				},
			)
		);
		register_setting(
			$group,
			$p . 'scope',
			array(
				'sanitize_callback' => function ( $v ) {
					return in_array( $v, array( 'products', 'checkout', 'store' ), true ) ? $v : 'products';
				},
			)
		);
		$ids = array(
			'sanitize_callback' => function ( $v ) {
				return array_values( array_filter( array_map( 'absint', (array) $v ) ) );
			},
		);
		register_setting( $group, $p . 'products', $ids );
		register_setting( $group, $p . 'categories', $ids );
		register_setting( $group, $p . 'skip_staff', $yesno );
		register_setting( $group, $p . 'skip_bots', $yesno );
		register_setting( $group, $p . 'once_per_pass', $yesno );
		register_setting( $group, $p . 'fail_open', $yesno );
	}

	private static function url( $args = array() ) {
		return add_query_arg( $args, admin_url( 'admin.php?page=' . self::PAGE ) );
	}

	private static function back( $message, $ok ) {
		set_transient( 'hibira_wr_notice_' . get_current_user_id(), array( $message, $ok ), 60 );
		wp_safe_redirect( self::url() );
		exit;
	}

	private static function allowed() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'hibira-waiting-room' ), 403 );
		}
	}

	public static function save_room() {
		self::allowed();
		check_admin_referer( 'hibira_wr_room' );
		$fields = array(
			'title'            => isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '',
			'admit_per_minute' => isset( $_POST['admit_per_minute'] ) ? max( 1, absint( $_POST['admit_per_minute'] ) ) : 100,
			'pass_ttl_seconds' => isset( $_POST['pass_minutes'] ) ? min( 1440, max( 1, absint( $_POST['pass_minutes'] ) ) ) * 60 : 1800,
			'return_urls'      => array( trailingslashit( home_url() ) ),
			'logo_url'         => isset( $_POST['logo_url'] ) ? esc_url_raw( trim( wp_unslash( $_POST['logo_url'] ) ), array( 'https', 'http' ) ) : '',
			'brand_color'      => isset( $_POST['brand_color'] ) ? self::hex_color( sanitize_text_field( wp_unslash( $_POST['brand_color'] ) ) ) : '',
			'message'          => isset( $_POST['message'] ) ? mb_substr( sanitize_textarea_field( wp_unslash( $_POST['message'] ) ), 0, 600 ) : '',
			'theme'            => isset( $_POST['theme'] ) ? sanitize_key( wp_unslash( $_POST['theme'] ) ) : 'auto',
			'hide_powered_by'  => ! empty( $_POST['hide_powered_by'] ),
		);
		if ( ! in_array( $fields['theme'], array( 'auto', 'light', 'dark' ), true ) ) {
			$fields['theme'] = 'auto';
		}
		$starts = isset( $_POST['starts_at'] ) ? sanitize_text_field( wp_unslash( $_POST['starts_at'] ) ) : '';
		if ( '' === $starts ) {
			$fields['starts_at'] = '';
		} else {
			$date = date_create_immutable( $starts, wp_timezone() );
			if ( $date ) {
				$fields['starts_at'] = $date->format( DATE_RFC3339 );
			}
		}
		$res = Hibira_WR::client()->save_room( Hibira_WR::room(), $fields );
		self::back( is_wp_error( $res ) ? $res->get_error_message() : __( 'Waiting room saved on Hibira.', 'hibira-waiting-room' ), ! is_wp_error( $res ) );
	}

	/** A colour as #rrggbb, or '' when it is not one. */
	private static function hex_color( $value ) {
		$color = (string) sanitize_hex_color( '#' . ltrim( trim( (string) $value ), '#' ) );
		if ( 4 === strlen( $color ) ) {
			$color = '#' . $color[1] . $color[1] . $color[2] . $color[2] . $color[3] . $color[3];
		}
		return strtolower( $color );
	}

	public static function set_state() {
		self::allowed();
		check_admin_referer( 'hibira_wr_state' );
		$state = isset( $_POST['state'] ) ? sanitize_key( wp_unslash( $_POST['state'] ) ) : '';
		if ( ! in_array( $state, array( 'open', 'paused', 'closed' ), true ) ) {
			self::back( __( 'Unknown state.', 'hibira-waiting-room' ), false );
		}
		$res = Hibira_WR::client()->save_room( Hibira_WR::room(), array( 'state' => $state ) );
		self::back( is_wp_error( $res ) ? $res->get_error_message() : self::state_label( $state ), ! is_wp_error( $res ) );
	}

	public static function admit() {
		self::allowed();
		check_admin_referer( 'hibira_wr_admit' );
		$count = isset( $_POST['count'] ) ? absint( $_POST['count'] ) : 0;
		if ( $count < 1 ) {
			self::back( __( 'Enter how many shoppers to let in.', 'hibira-waiting-room' ), false );
		}
		$res = Hibira_WR::client()->admit( Hibira_WR::room(), $count );
		/* translators: %s: number of shoppers. */
		self::back( is_wp_error( $res ) ? $res->get_error_message() : sprintf( _n( 'Let %s more shopper in.', 'Let %s more shoppers in.', $count, 'hibira-waiting-room' ), number_format_i18n( $count ) ), ! is_wp_error( $res ) );
	}

	private static function state_label( $state ) {
		$labels = array(
			'open'   => __( 'Open: the line moves at your rate.', 'hibira-waiting-room' ),
			'paused' => __( 'Paused: shoppers keep their place, nobody is let in.', 'hibira-waiting-room' ),
			'closed' => __( 'Closed: no new places (sold out). Passes already given stay valid.', 'hibira-waiting-room' ),
		);
		return isset( $labels[ $state ] ) ? $labels[ $state ] : $state;
	}

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$notice = get_transient( 'hibira_wr_notice_' . get_current_user_id() );
		if ( $notice ) {
			delete_transient( 'hibira_wr_notice_' . get_current_user_id() );
		}
		echo '<div class="wrap hibira-wr">';
		echo '<h1 class="hibira-wr-title"><img src="' . esc_url( HIBIRA_WR_URL . 'assets/images/hibira-icon.png' ) . '" width="32" height="32" alt=""> ' . esc_html__( 'Hibira Waiting Room', 'hibira-waiting-room' ) . '</h1>';
		echo '<p class="hibira-wr-lead">' . esc_html__( 'When a drop or sale brings more shoppers than your store can serve, they wait their turn on a Hibira waiting page and are let in at the rate you choose. Their pass is checked again when they add to cart and at checkout.', 'hibira-waiting-room' ) . '</p>';
		if ( $notice ) {
			echo '<div class="notice ' . ( $notice[1] ? 'notice-success' : 'notice-error' ) . ' is-dismissible"><p>' . esc_html( $notice[0] ) . '</p></div>';
		}
		settings_errors();
		if ( Hibira_WR::configured() ) {
			self::render_room();
		}
		self::render_settings();
		echo '</div>';
	}

	private static function render_room() {
		$room = Hibira_WR::client()->room( Hibira_WR::room() );
		$new  = is_wp_error( $room ) && 'hibira_not_found' === $room->get_error_code();
		echo '<div class="hibira-wr-card">';
		echo '<h2>' . esc_html( sprintf( /* translators: %s: room name. */ __( 'Room "%s"', 'hibira-waiting-room' ), Hibira_WR::room() ) ) . '</h2>';
		if ( is_wp_error( $room ) && ! $new ) {
			echo '<p class="hibira-wr-error">' . esc_html( $room->get_error_message() ) . '</p></div>';
			return;
		}
		if ( $new ) {
			echo '<p>' . esc_html__( 'This room does not exist on Hibira yet. Choose how fast shoppers are let in and create it.', 'hibira-waiting-room' ) . '</p>';
			$room = array();
		} else {
			$state  = isset( $room['state'] ) ? (string) $room['state'] : '';
			$labels = array(
				'open'   => __( 'Open', 'hibira-waiting-room' ),
				'paused' => __( 'Paused', 'hibira-waiting-room' ),
				'closed' => __( 'Closed', 'hibira-waiting-room' ),
			);
			echo '<p><span class="hibira-wr-state hibira-wr-state-' . esc_attr( $state ) . '">' . esc_html( isset( $labels[ $state ] ) ? $labels[ $state ] : $state ) . '</span> ';
			if ( ! empty( $room['starts_at'] ) && strtotime( $room['starts_at'] ) > time() ) {
				/* translators: %s: date and time. */
				echo esc_html( sprintf( __( 'The line starts moving at %s.', 'hibira-waiting-room' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), strtotime( $room['starts_at'] ) ) ) );
			}
			echo '</p><dl class="hibira-wr-stats">';
			$stats = array(
				array( __( 'Waiting', 'hibira-waiting-room' ), 'waiting' ),
				array( __( 'Let in', 'hibira-waiting-room' ), 'admitted' ),
				array( __( 'Places given', 'hibira-waiting-room' ), 'issued' ),
				array( __( 'Per minute', 'hibira-waiting-room' ), 'admit_per_minute' ),
			);
			foreach ( $stats as list( $label, $field ) ) {
				$value = isset( $room[ $field ] ) ? $room[ $field ] : 0;
				echo '<div><dt>' . esc_html( $label ) . '</dt><dd>' . esc_html( number_format_i18n( (int) $value ) ) . '</dd></div>';
			}
			echo '</dl><div class="hibira-wr-actions">';
			foreach ( array( 'open', 'paused', 'closed' ) as $s ) {
				if ( $s === $state ) {
					continue;
				}
				$button = array(
					'open'   => __( 'Open', 'hibira-waiting-room' ),
					'paused' => __( 'Pause', 'hibira-waiting-room' ),
					'closed' => __( 'Close (sold out)', 'hibira-waiting-room' ),
				);
				echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
				wp_nonce_field( 'hibira_wr_state' );
				echo '<input type="hidden" name="action" value="hibira_wr_state"><input type="hidden" name="state" value="' . esc_attr( $s ) . '">';
				echo '<button class="button" title="' . esc_attr( self::state_label( $s ) ) . '">' . esc_html( $button[ $s ] ) . '</button></form>';
			}
			echo '<form method="post" class="hibira-wr-admit" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			wp_nonce_field( 'hibira_wr_admit' );
			echo '<input type="hidden" name="action" value="hibira_wr_admit">';
			echo '<label>' . esc_html__( 'Let in now', 'hibira-waiting-room' ) . ' <input type="number" name="count" min="1" max="10000000" value="50" class="small-text"></label> ';
			echo '<button class="button">' . esc_html__( 'Let in', 'hibira-waiting-room' ) . '</button></form>';
			echo '<a class="button-link" href="' . esc_url( Hibira_WR::waiting_page_url( trailingslashit( home_url() ) ) ) . '" target="_blank" rel="noopener">' . esc_html__( 'Preview the waiting page', 'hibira-waiting-room' ) . '</a>';
			echo '</div>';
		}

		$starts = '';
		if ( ! empty( $room['starts_at'] ) ) {
			$starts = wp_date( 'Y-m-d\TH:i', strtotime( $room['starts_at'] ) );
		}
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><table class="form-table" role="presentation">';
		wp_nonce_field( 'hibira_wr_room' );
		echo '<input type="hidden" name="action" value="hibira_wr_room">';
		echo '<tr><th scope="row"><label for="hibira-wr-title">' . esc_html__( 'Title on the waiting page', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-title" name="title" class="regular-text" maxlength="120" value="' . esc_attr( isset( $room['title'] ) ? $room['title'] : get_bloginfo( 'name' ) ) . '"></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-rate">' . esc_html__( 'Let in per minute', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-rate" name="admit_per_minute" type="number" min="1" class="small-text" value="' . esc_attr( isset( $room['admit_per_minute'] ) ? $room['admit_per_minute'] : 100 ) . '"><p class="description">' . esc_html__( 'Roughly how many shoppers your checkout handles per minute.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-starts">' . esc_html__( 'Line starts moving at', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-starts" name="starts_at" type="datetime-local" value="' . esc_attr( $starts ) . '"><p class="description">' . esc_html__( 'Optional, in the site\'s time zone. Shoppers who arrive earlier keep their place in order of arrival.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-ttl">' . esc_html__( 'Pass valid for', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-ttl" name="pass_minutes" type="number" min="1" max="1440" class="small-text" value="' . esc_attr( isset( $room['pass_ttl_seconds'] ) ? (int) ( $room['pass_ttl_seconds'] / 60 ) : 30 ) . '"> ' . esc_html__( 'minutes after their turn comes, to shop and check out.', 'hibira-waiting-room' ) . '</td></tr>';
		echo '</table>';
		self::render_look( $room );
		submit_button( $new ? __( 'Create the waiting room', 'hibira-waiting-room' ) : __( 'Save room', 'hibira-waiting-room' ), 'primary', 'submit', false );
		echo '</form></div>';
	}

	/** The waiting page's look: logo, colour, message, theme and the "Powered by" line. */
	private static function render_look( $room ) {
		$value = function ( $field, $fallback = '' ) use ( $room ) {
			return isset( $room[ $field ] ) && '' !== $room[ $field ] ? $room[ $field ] : $fallback;
		};
		echo '<h3>' . esc_html__( 'Waiting page look', 'hibira-waiting-room' ) . '</h3><table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="hibira-wr-logo">' . esc_html__( 'Logo', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-logo" name="logo_url" type="url" class="regular-text" maxlength="512" placeholder="https://" value="' . esc_attr( $value( 'logo_url' ) ) . '"><p class="description">' . esc_html__( 'An https address of your logo image, for example from the Media Library. Empty shows your store title only.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-color">' . esc_html__( 'Brand colour', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-color" name="brand_color" class="hibira-wr-color" value="' . esc_attr( $value( 'brand_color' ) ) . '"><p class="description">' . esc_html__( 'Used for the progress bar and buttons. Empty keeps the Hibira red.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-message">' . esc_html__( 'Message', 'hibira-waiting-room' ) . '</label></th><td><textarea id="hibira-wr-message" name="message" rows="3" class="large-text" maxlength="600">' . esc_textarea( $value( 'message' ) ) . '</textarea><p class="description">' . esc_html__( 'Optional, up to 600 characters, shown under the heading. For example what is on sale and the limit per order.', 'hibira-waiting-room' ) . '</p></td></tr>';
		$theme  = $value( 'theme', 'auto' );
		$themes = array(
			'auto'  => __( 'Follow the shopper\'s device', 'hibira-waiting-room' ),
			'light' => __( 'Light', 'hibira-waiting-room' ),
			'dark'  => __( 'Dark', 'hibira-waiting-room' ),
		);
		echo '<tr><th scope="row">' . esc_html__( 'Theme', 'hibira-waiting-room' ) . '</th><td><fieldset>';
		foreach ( $themes as $key => $label ) {
			echo '<label><input type="radio" name="theme" value="' . esc_attr( $key ) . '"' . checked( $theme, $key, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</fieldset></td></tr>';
		echo '<tr><th scope="row">' . esc_html__( 'Hibira credit', 'hibira-waiting-room' ) . '</th><td><label><input type="checkbox" name="hide_powered_by" value="1"' . checked( ! empty( $room['hide_powered_by'] ), true, false ) . '> ' . esc_html__( 'Hide "Powered by Hibira" on the waiting page', 'hibira-waiting-room' ) . '</label><p class="description">' . esc_html__( 'Needs a paid waiting room plan. On the free plan Hibira refuses to save the room with this ticked.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '</table>';
	}

	private static function render_settings() {
		$p      = Hibira_WR::PREFIX;
		$locked = function ( $constant ) {
			return defined( $constant ) ? ' disabled' : '';
		};
		echo '<form method="post" action="options.php" class="hibira-wr-card">';
		settings_fields( 'hibira_wr' );
		echo '<h2>' . esc_html__( 'Who waits', 'hibira-waiting-room' ) . '</h2><table class="form-table" role="presentation">';

		echo '<tr><th scope="row">' . esc_html__( 'Waiting room', 'hibira-waiting-room' ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $p ) . 'enabled" value="yes"' . checked( Hibira_WR::on( 'enabled' ), true, false ) . '> ' . esc_html__( 'Send shoppers through the waiting room', 'hibira-waiting-room' ) . '</label><p class="description">' . esc_html__( 'Turn it on before the drop and off after. While it is off, nothing changes for shoppers.', 'hibira-waiting-room' ) . '</p></td></tr>';

		$scope   = Hibira_WR::get( 'scope' );
		$options = array(
			'products' => __( 'Only the products and categories below (their pages, add to cart and checkout)', 'hibira-waiting-room' ),
			'checkout' => __( 'Checkout only', 'hibira-waiting-room' ),
			'store'    => __( 'The whole shop: shop, product, cart and checkout pages', 'hibira-waiting-room' ),
		);
		echo '<tr><th scope="row">' . esc_html__( 'Pages', 'hibira-waiting-room' ) . '</th><td><fieldset>';
		foreach ( $options as $value => $label ) {
			echo '<label><input type="radio" name="' . esc_attr( $p ) . 'scope" value="' . esc_attr( $value ) . '"' . checked( $scope, $value, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</fieldset></td></tr>';

		echo '<tr><th scope="row"><label for="hibira-wr-products">' . esc_html__( 'Products', 'hibira-waiting-room' ) . '</label></th><td><select id="hibira-wr-products" class="wc-product-search" multiple style="width:100%;max-width:32em" name="' . esc_attr( $p ) . 'products[]" data-placeholder="' . esc_attr__( 'Search for a product…', 'hibira-waiting-room' ) . '" data-action="woocommerce_json_search_products_and_variations">';
		foreach ( Hibira_WR::product_ids() as $id ) {
			$product = wc_get_product( $id );
			if ( $product ) {
				echo '<option value="' . esc_attr( $id ) . '" selected>' . esc_html( wp_strip_all_tags( $product->get_formatted_name() ) ) . '</option>';
			}
		}
		echo '</select></td></tr>';

		$cats = get_terms(
			array(
				'taxonomy'   => 'product_cat',
				'hide_empty' => false,
			)
		);
		echo '<tr><th scope="row"><label for="hibira-wr-cats">' . esc_html__( 'Categories', 'hibira-waiting-room' ) . '</label></th><td><select id="hibira-wr-cats" class="wc-enhanced-select" multiple style="width:100%;max-width:32em" name="' . esc_attr( $p ) . 'categories[]" data-placeholder="' . esc_attr__( 'Any product in these categories', 'hibira-waiting-room' ) . '">';
		foreach ( is_array( $cats ) ? $cats : array() as $cat ) {
			echo '<option value="' . esc_attr( $cat->term_id ) . '"' . selected( in_array( (int) $cat->term_id, Hibira_WR::category_ids(), true ), true, false ) . '>' . esc_html( $cat->name ) . '</option>';
		}
		echo '</select></td></tr>';

		echo '<tr><th scope="row">' . esc_html__( 'Rules', 'hibira-waiting-room' ) . '</th><td><fieldset>';
		$rules = array(
			'once_per_pass' => __( 'Each place in line can check out once', 'hibira-waiting-room' ),
			'skip_staff'    => __( 'Shop managers skip the line', 'hibira-waiting-room' ),
			'skip_bots'     => __( 'Search engines can still read product pages (they cannot buy)', 'hibira-waiting-room' ),
			'fail_open'     => __( 'Let shoppers in if the waiting room can\'t be reached', 'hibira-waiting-room' ),
		);
		foreach ( $rules as $name => $label ) {
			echo '<label><input type="hidden" name="' . esc_attr( $p . $name ) . '" value="no"><input type="checkbox" name="' . esc_attr( $p . $name ) . '" value="yes"' . checked( Hibira_WR::on( $name ), true, false ) . '> ' . esc_html( $label ) . '</label><br>';
		}
		echo '</fieldset></td></tr></table>';

		echo '<h2>' . esc_html__( 'Hibira app', 'hibira-waiting-room' ) . '</h2>';
		/* translators: %s: link to the Hibira portal. */
		echo '<p>' . wp_kses_post( sprintf( __( 'Make a free waiting room at %s and copy the App ID, Key and Secret it gives you. Use the same room name below. The secret signs the passes, so only your store can check them.', 'hibira-waiting-room' ), '<a href="https://hibira.io/portal/waiting-rooms" target="_blank" rel="noopener">hibira.io</a>' ) ) . '</p>';
		echo '<table class="form-table" role="presentation">';
		echo '<tr><th scope="row"><label for="hibira-wr-app">' . esc_html__( 'App ID', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-app" class="regular-text" name="' . esc_attr( $p ) . 'app_id" value="' . esc_attr( Hibira_WR::get( 'app_id' ) ) . '"' . esc_attr( $locked( 'HIBIRA_APP_ID' ) ) . '></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-key">' . esc_html__( 'Key', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-key" class="regular-text" name="' . esc_attr( $p ) . 'key" value="' . esc_attr( Hibira_WR::get( 'key' ) ) . '"' . esc_attr( $locked( 'HIBIRA_APP_KEY' ) ) . '></td></tr>';
		$has_secret = '' !== Hibira_WR::get( 'secret' );
		echo '<tr><th scope="row"><label for="hibira-wr-secret">' . esc_html__( 'Secret', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-secret" type="password" autocomplete="new-password" class="regular-text" name="' . esc_attr( $p ) . 'secret" value="" placeholder="' . esc_attr( $has_secret ? __( 'Saved. Leave empty to keep it.', 'hibira-waiting-room' ) : '' ) . '"' . esc_attr( $locked( 'HIBIRA_APP_SECRET' ) ) . '><p class="description">' . esc_html__( 'Or define HIBIRA_APP_SECRET in wp-config.php to keep it out of the database.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-host">' . esc_html__( 'Host', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-host" class="regular-text" name="' . esc_attr( $p ) . 'host" value="' . esc_attr( Hibira_WR::get( 'host' ) ) . '"' . esc_attr( $locked( 'HIBIRA_HOST' ) ) . '><p class="description">' . esc_html__( 'ws.hibira.io unless your app lives in another cluster.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '<tr><th scope="row"><label for="hibira-wr-room">' . esc_html__( 'Room name', 'hibira-waiting-room' ) . '</label></th><td><input id="hibira-wr-room" class="regular-text" name="' . esc_attr( $p ) . 'room" value="' . esc_attr( Hibira_WR::room() ) . '" pattern="[A-Za-z0-9_\-]{1,64}"><p class="description">' . esc_html__( 'Letters, digits, - and _. Use a new name for each drop to start a fresh line.', 'hibira-waiting-room' ) . '</p></td></tr>';
		echo '</table>';
		submit_button();
		echo '</form>';
	}
}
