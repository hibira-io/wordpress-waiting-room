<?php
// php tests/run.php — pass checks and request signing, with no dependencies.
// HIBIRA_TEST_HOST=http://127.0.0.1:6001 also runs a round trip against a
// local Hibira server started with PUSHER_APP_ID=wp-local,
// PUSHER_APP_KEY=wp-local-key and PUSHER_APP_SECRET=wp-local-secret-0123456789abcdef.

require __DIR__ . '/bootstrap.php';

$failures = 0;
$count    = 0;
function check( $name, $ok, $detail = '' ) {
	global $failures, $count;
	$count++;
	if ( ! $ok ) {
		$failures++;
		fwrite( STDERR, "FAIL {$name}" . ( $detail ? ": {$detail}" : '' ) . "\n" );
	}
}

$secret = 'test-secret';
$now    = 1764820800;
$claims = array(
	'v'    => 1,
	'app'  => 'app-1',
	'room' => 'drop',
	'n'    => 42,
	'tid'  => 'abc123',
	'iat'  => $now,
	'exp'  => $now + 1800,
);
$pass = Hibira_WR_Pass::sign( $secret, $claims );

// A pass made the way pusher-server's waitroom.NewPass makes it (fixed vector).
$vector = 'eyJ2IjoxLCJhcHAiOiJhcHAtMSIsInJvb20iOiJkcm9wIiwibiI6NDIsInRpZCI6ImFiYzEyMyIsImlhdCI6MTc2NDgyMDgwMCwiZXhwIjoxNzY0ODIyNjAwfQ';
check( 'payload matches the server encoding', 0 === strpos( $pass, $vector . '.' ), $pass );

$ok = Hibira_WR_Pass::verify( $pass, $secret, 'app-1', 'drop', $now + 10 );
check( 'valid pass', is_array( $ok ) && 42 === $ok['number'] && 'abc123' === $ok['ticket'] && $now + 1800 === $ok['expires'] );
check( 'second secret during rotation', is_array( Hibira_WR_Pass::verify( $pass, array( 'new', $secret ), 'app-1', 'drop', $now ) ) );
check( 'wrong secret', null === Hibira_WR_Pass::verify( $pass, 'other', 'app-1', 'drop', $now ) );
check( 'empty secret', null === Hibira_WR_Pass::verify( $pass, '', 'app-1', 'drop', $now ) );
check( 'expired', null === Hibira_WR_Pass::verify( $pass, $secret, 'app-1', 'drop', $now + 1800 ) );
check( 'other room', null === Hibira_WR_Pass::verify( $pass, $secret, 'app-1', 'other', $now ) );
check( 'other app', null === Hibira_WR_Pass::verify( $pass, $secret, 'app-2', 'drop', $now ) );
check( 'tampered payload', null === Hibira_WR_Pass::verify( 'x' . $pass, $secret, 'app-1', 'drop', $now ) );
check( 'not a string', null === Hibira_WR_Pass::verify( array( $pass ), $secret, 'app-1', 'drop', $now ) );
check( 'no dot', null === Hibira_WR_Pass::verify( 'abc', $secret, 'app-1', 'drop', $now ) );
check( 'too long', null === Hibira_WR_Pass::verify( str_repeat( 'a', 1025 ), $secret, 'app-1', 'drop', $now ) );
// A ticket is signed for another purpose and must never pass as a pass.
$payload = explode( '.', $pass )[0];
$ticket  = $payload . '.' . rtrim( strtr( base64_encode( hash_hmac( 'sha256', 'hibira-waitroom-ticket.' . $payload, $secret, true ) ), '+/', '-_' ), '=' );
check( 'ticket is not a pass', null === Hibira_WR_Pass::verify( $ticket, $secret, 'app-1', 'drop', $now ) );
$v2 = Hibira_WR_Pass::sign( $secret, array_merge( $claims, array( 'v' => 2 ) ) );
check( 'unknown version', null === Hibira_WR_Pass::verify( $v2, $secret, 'app-1', 'drop', $now ) );

// Request signing (Pusher HTTP API docs example).
$c = new Hibira_WR_Client( '3', '278d425bdf160c739803', '7ad3773142a6692b25b8', 'https://ws.hibira.io' );
$q = $c->signed_query( 'POST', '/apps/3/events', '{"name":"foo","channels":["project-3"],"data":"{\"some\":\"data\"}"}', 1353088179 );
check( 'auth_signature', 'da454824c97ba181a32ccc17a72625ba02771f50b50e1e7430e47a1f3f457e6c' === $q['auth_signature'], $q['auth_signature'] );

// Requests as the server sees them.
$seen = null;
$t    = new Hibira_WR_Client(
	'app-1',
	'k',
	's',
	'http://127.0.0.1:6001/',
	function ( $method, $url, $body ) use ( &$seen ) {
		$seen = compact( 'method', 'url', 'body' );
		return array( 404, '{"error":"not_found","message":"waiting room not found"}' );
	}
);
$r = $t->save_room( 'drop', array( 'admit_per_minute' => 60 ) );
check( 'save url', 0 === strpos( $seen['url'], 'http://127.0.0.1:6001/apps/app-1/waiting_rooms/drop?' ), $seen['url'] );
check( 'save body', '{"admit_per_minute":60}' === $seen['body'], $seen['body'] );
check( 'not found code', is_wp_error( $r ) && 'hibira_not_found' === $r->get_error_code() );
$t->admit( 'drop', 5 );
check( 'admit', 'POST' === $seen['method'] && false !== strpos( $seen['url'], '/waiting_rooms/drop/admit?' ) && '{"count":5}' === $seen['body'] );
check( 'not configured', 'hibira_config' === ( new Hibira_WR_Client( '', '', '', 'x' ) )->room( 'a' )->get_error_code() );

// The fail-open check reaches the public status, unsigned.
$probe = function ( $answer ) use ( &$seen ) {
	return new Hibira_WR_Client(
		'app-1',
		'pk_k',
		's',
		'https://ws.hibira.io',
		function ( $method, $url, $body ) use ( &$seen, $answer ) {
			$seen = compact( 'method', 'url' );
			return $answer;
		}
	);
};
check( 'reachable 200', true === $probe( array( 200, '{}' ) )->reachable( 'drop' ) && 'https://ws.hibira.io/waitroom/pk_k/drop' === $seen['url'] && 'GET' === $seen['method'], wp_json_encode( $seen ) );
check( 'reachable 404 still answers', true === $probe( array( 404, '{}' ) )->reachable( 'drop' ) );
check( 'unreachable 522', false === $probe( array( 522, '' ) )->reachable( 'drop' ) );
check( 'unreachable timeout', false === $probe( new WP_Error( 'http_request_failed', 'timed out' ) )->reachable( 'drop' ) );

// Round trip against a local server: create, join, admit, pass, verify.
$host = getenv( 'HIBIRA_TEST_HOST' );
if ( $host ) {
	$http = function ( $method, $url, $body ) {
		$ctx  = stream_context_create(
			array(
				'http' => array(
					'method'        => $method,
					'header'        => "Content-Type: application/json\r\n",
					'content'       => $body,
					'ignore_errors' => true,
				),
			)
		);
		$text = file_get_contents( $url, false, $ctx );
		preg_match( '#HTTP/\S+ (\d+)#', $http_response_header[0], $m );
		return array( (int) $m[1], (string) $text );
	};
	$room = 'unit-' . bin2hex( random_bytes( 3 ) );
	$api  = new Hibira_WR_Client( 'wp-local', 'wp-local-key', 'wp-local-secret-0123456789abcdef', $host, $http );
	$made = $api->save_room( $room, array( 'admit_per_minute' => 1, 'state' => 'paused', 'return_urls' => array( 'http://localhost/' ) ) );
	check( 'live create', is_array( $made ) && 'paused' === $made['state'], wp_json_encode( $made ) );
	list( , $joined ) = $http( 'POST', $host . '/waitroom/wp-local-key/' . $room . '/join', '{}' );
	$joined           = json_decode( $joined, true );
	list( $st )       = $http( 'POST', $host . '/waitroom/wp-local-key/' . $room . '/pass', wp_json_encode( array( 'ticket' => $joined['ticket'] ) ) );
	check( 'live not yet', 409 === $st, (string) $st );
	$api->admit( $room, 1 );
	list( $st, $got ) = $http( 'POST', $host . '/waitroom/wp-local-key/' . $room . '/pass', wp_json_encode( array( 'ticket' => $joined['ticket'] ) ) );
	$got              = json_decode( $got, true );
	$live             = Hibira_WR_Pass::verify( $got['pass'], 'wp-local-secret-0123456789abcdef', 'wp-local', $room );
	check( 'live pass verifies', 200 === $st && is_array( $live ) && $live['number'] === $joined['number'], wp_json_encode( $got ) );
	$live_room = $api->room( $room );
	check( 'live counters', 1 === $live_room['admitted'] && 1 === $live_room['issued'], wp_json_encode( $live_room ) );
}

echo "{$count} checks, {$failures} failed\n";
exit( $failures ? 1 : 0 );
