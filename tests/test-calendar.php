<?php
/** Public schedule validation regression tests. */
define( 'ABSPATH', __DIR__ );
require __DIR__ . '/../includes/class-calendar.php';

use MRN\Form\Calendar;

function wp_safe_remote_get( $url, $args ) {
	if ( 'https://calendar.app.google/Test' !== $url || 0 !== $args['redirection'] ) {
		throw new RuntimeException( 'Unexpected network request' );
	}
	return array( 'location' => 'https://calendar.google.com/appointments/schedules/test_1' );
}
function wp_remote_retrieve_header( $response, $header ) {
	return $response[ $header ];
}
$expected = 'https://calendar.google.com/calendar/appointments/schedules/test_1';
foreach ( array( 'https://calendar.app.google/Test', $expected . '?gv=true', $expected ) as $link ) {
	if ( Calendar::resolve( $link ) !== $expected ) {
		throw new RuntimeException( 'Missing public schedule' );
	}
}
foreach ( array( 'https://calendar.app.google.example/Test', 'https://calendar.google.com/calendar/event', $expected . '/extra', 'javascript:example' ) as $link ) {
	if ( Calendar::resolve( $link ) ) {
		throw new RuntimeException( 'Unsafe URL accepted' );
	}
}
echo "Calendar tests passed.\n";
