<?php
/**
 * A small signed client for Hibira's waiting room API
 * (/apps/{id}/waiting_rooms/{room}). Requests are signed like the Pusher
 * Channels HTTP API. No dependencies, so the plugin ships without Composer.
 *
 * @package Hibira_Waiting_Room
 */

defined( 'ABSPATH' ) || exit;

class Hibira_WR_Client {

	private $app_id;
	private $key;
	private $secret;
	private $base;

	/** @var callable|null fn( string $method, string $url, string $body ): array{0:int,1:string} */
	private $transport;

	/**
	 * @param string        $base      Scheme, host and port, e.g. https://ws.hibira.io.
	 * @param callable|null $transport Replaces the WordPress HTTP API (tests).
	 */
	public function __construct( $app_id, $key, $secret, $base, $transport = null ) {
		$this->app_id    = (string) $app_id;
		$this->key       = (string) $key;
		$this->secret    = (string) $secret;
		$this->base      = untrailingslashit( (string) $base );
		$this->transport = $transport;
	}

	/**
	 * Whether the room's public status answers within $timeout seconds, the
	 * way a shopper's browser would reach the waiting page. A network error,
	 * a timeout or a 5xx is false.
	 */
	public function reachable( $room, $timeout = 1.5 ) {
		$url = $this->base . '/waitroom/' . rawurlencode( $this->key ) . '/' . rawurlencode( $room );
		if ( $this->transport ) {
			$out = call_user_func( $this->transport, 'GET', $url, '' );
			if ( is_wp_error( $out ) ) {
				return false;
			}
			$status = (int) $out[0];
		} else {
			$res = wp_remote_get(
				$url,
				array(
					'timeout'     => $timeout,
					'redirection' => 0,
				)
			);
			if ( is_wp_error( $res ) ) {
				return false;
			}
			$status = (int) wp_remote_retrieve_response_code( $res );
		}
		return $status > 0 && $status < 500;
	}

	/** @return array|WP_Error The room and its live counters. */
	public function room( $room ) {
		return $this->request( 'GET', '/waiting_rooms/' . rawurlencode( $room ), '' );
	}

	/**
	 * Creates or changes a room. Fields: admit_per_minute, state, starts_at,
	 * burst, pass_ttl_seconds, title, return_urls, and the page's look:
	 * logo_url, brand_color, message, theme, hide_powered_by.
	 *
	 * @return array|WP_Error
	 */
	public function save_room( $room, array $fields ) {
		return $this->request( 'POST', '/waiting_rooms/' . rawurlencode( $room ), (string) wp_json_encode( (object) $fields ) );
	}

	/** Moves the line forward by $count now. @return array|WP_Error */
	public function admit( $room, $count ) {
		return $this->request( 'POST', '/waiting_rooms/' . rawurlencode( $room ) . '/admit', (string) wp_json_encode( array( 'count' => (int) $count ) ) );
	}

	/** The query string the API expects, with its HMAC-SHA256 signature. */
	public function signed_query( $method, $path, $body, $timestamp = null ) {
		$params = array(
			'auth_key'       => $this->key,
			'auth_timestamp' => null === $timestamp ? time() : (int) $timestamp,
			'auth_version'   => '1.0',
		);
		if ( '' !== $body ) {
			$params['body_md5'] = md5( $body );
		}
		ksort( $params );
		$pairs = array();
		foreach ( $params as $k => $v ) {
			$pairs[] = $k . '=' . $v;
		}
		$params['auth_signature'] = hash_hmac( 'sha256', strtoupper( $method ) . "\n" . $path . "\n" . implode( '&', $pairs ), $this->secret );
		return $params;
	}

	private function request( $method, $path, $body ) {
		if ( '' === $this->app_id || '' === $this->key || '' === $this->secret ) {
			return new WP_Error( 'hibira_config', __( 'Set the App ID, Key and Secret first.', 'hibira-waiting-room' ) );
		}
		$full = '/apps/' . rawurlencode( $this->app_id ) . $path;
		$url  = $this->base . $full . '?' . http_build_query( $this->signed_query( $method, $full, $body ), '', '&', PHP_QUERY_RFC3986 );
		if ( $this->transport ) {
			list( $status, $text ) = call_user_func( $this->transport, $method, $url, $body );
		} else {
			$res = wp_remote_request(
				$url,
				array(
					'method'  => $method,
					'headers' => array( 'Content-Type' => 'application/json' ),
					'body'    => '' === $body ? null : $body,
					'timeout' => 8,
				)
			);
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$status = (int) wp_remote_retrieve_response_code( $res );
			$text   = (string) wp_remote_retrieve_body( $res );
		}
		$json = json_decode( $text, true );
		if ( $status < 200 || $status >= 300 ) {
			$message = is_array( $json ) && isset( $json['message'] ) ? (string) $json['message'] : trim( substr( $text, 0, 200 ) );
			/* translators: 1: HTTP status, 2: Hibira's error message. */
			return new WP_Error( 404 === $status ? 'hibira_not_found' : 'hibira_http', sprintf( __( 'Hibira answered %1$d: %2$s', 'hibira-waiting-room' ), $status, $message ), array( 'status' => $status ) );
		}
		return is_array( $json ) ? $json : array();
	}
}
