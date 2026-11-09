<?php
/**
 * Checks a Hibira waiting room pass offline, with the app secret.
 *
 * A pass is base64url(JSON) "." base64url(HMAC-SHA256(secret,
 * "hibira-waitroom-pass." + base64url(JSON))). It has no WordPress
 * dependencies, so the unit tests run it with plain PHP.
 *
 * @package Hibira_Waiting_Room
 */

defined( 'ABSPATH' ) || exit;

class Hibira_WR_Pass {

	const PURPOSE = 'hibira-waitroom-pass';

	/**
	 * Returns the pass's claims, or null when it is missing, forged, expired,
	 * or for another app or room.
	 *
	 * @param mixed           $pass    The pass as received.
	 * @param string|string[] $secrets The app secret; several during a rotation.
	 * @param string          $app_id  Expected app ID.
	 * @param string          $room    Expected room.
	 * @param int|null        $now     Unix time (tests).
	 * @return array{app:string,room:string,number:int,ticket:string,issued:int,expires:int}|null
	 */
	public static function verify( $pass, $secrets, $app_id, $room, $now = null ) {
		if ( ! is_string( $pass ) || strlen( $pass ) > 1024 ) {
			return null;
		}
		$parts = explode( '.', $pass );
		if ( 2 !== count( $parts ) || '' === $parts[0] || ! self::is_b64url( $parts[0] ) || ! self::is_b64url( $parts[1] ) ) {
			return null;
		}
		$ok = false;
		foreach ( (array) $secrets as $secret ) {
			if ( '' === (string) $secret ) {
				continue;
			}
			if ( hash_equals( self::mac( (string) $secret, $parts[0] ), $parts[1] ) ) {
				$ok = true;
				break;
			}
		}
		if ( ! $ok ) {
			return null;
		}
		$json   = self::b64url_decode( $parts[0] );
		$claims = false === $json ? null : json_decode( $json, true );
		if ( ! is_array( $claims ) || ! isset( $claims['v'], $claims['exp'], $claims['app'], $claims['room'] ) || 1 !== $claims['v'] || ! is_int( $claims['exp'] ) ) {
			return null;
		}
		if ( ( null === $now ? time() : (int) $now ) >= $claims['exp'] ) {
			return null;
		}
		if ( (string) $claims['app'] !== (string) $app_id || (string) $claims['room'] !== (string) $room ) {
			return null;
		}
		return array(
			'app'     => (string) $claims['app'],
			'room'    => (string) $claims['room'],
			'number'  => isset( $claims['n'] ) ? (int) $claims['n'] : 0,
			'ticket'  => isset( $claims['tid'] ) ? (string) $claims['tid'] : '',
			'issued'  => isset( $claims['iat'] ) ? (int) $claims['iat'] : 0,
			'expires' => (int) $claims['exp'],
		);
	}

	/** Signs claims the way Hibira does (tests and local development). */
	public static function sign( $secret, array $claims ) {
		$payload = self::b64url_encode( (string) wp_json_encode( $claims ) );
		return $payload . '.' . self::mac( $secret, $payload );
	}

	private static function mac( $secret, $payload ) {
		return self::b64url_encode( hash_hmac( 'sha256', self::PURPOSE . '.' . $payload, $secret, true ) );
	}

	private static function is_b64url( $s ) {
		return 1 === preg_match( '/^[A-Za-z0-9_-]+$/', $s );
	}

	private static function b64url_encode( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- the pass format is base64url.
	}

	private static function b64url_decode( $s ) {
		return base64_decode( strtr( $s, '-_', '+/' ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the pass format is base64url.
	}
}
