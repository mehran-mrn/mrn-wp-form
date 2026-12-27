<?php
/** Standalone tests with a simulated Dropbox endpoint and mail transport. */
use MRN\Form\Dropbox;
use MRN\Form\Notification_Service;
use MRN\Form\Template_Engine;
use MRN\Form\Entry_Repository;

define( 'ABSPATH', __DIR__ . '/../' );
define( 'DAY_IN_SECONDS', 86400 );
foreach ( array( 'database', 'settings', 'entry-repository', 'template-engine', 'notification-service', 'dropbox', 'dropbox-delivery' ) as $file ) {
	require_once ABSPATH . 'includes/class-' . $file . '.php';
}
function check_dbx( $value, $label ) {
	if ( ! $value ) { throw new RuntimeException( $label ); }
}
function __( $s ) { return $s; }
function esc_html__( $s ) { return $s; }
function esc_html( $s ) { return htmlspecialchars( $s ); }
function esc_attr( $s ) { return esc_html( $s ); }
function esc_url( $s ) { return $s; }
function wp_kses_post( $s ) { return $s; }
function sanitize_text_field( $s ) { return $s; }
function sanitize_email( $s ) { return $s; }
function sanitize_key( $s ) { return $s; }
function is_email( $s ) { return filter_var( $s, FILTER_VALIDATE_EMAIL ); }
function is_rtl() { return false; }
function is_ssl() { return true; }
function wp_salt() { return 'test-only'; }
function wp_date( $format ) { return '2026'; }
function get_current_blog_id() { return 1; }
function get_bloginfo() { return 'MRN'; }
function home_url() { return 'https://example.org'; }
function admin_url( $s ) { return home_url() . '/wp-admin/' . $s; }
function current_time() { return '2026-01-01'; }
function wp_parse_args( $a, $b ) { return array_merge( $b, $a ); }
function wp_json_encode( $v ) { return json_encode( $v ); }
function get_option( $k, $d = false ) { return $GLOBALS['opts'][ $k ] ?? $d; }
function update_option( $k, $v ) { $GLOBALS['opts'][ $k ] = $v; return true; }
function wp_mail( $to, $subject, $body ) {
	$GLOBALS['mails'][] = compact( 'to', 'subject', 'body' );
	return $to[0] !== ( $GLOBALS['fail'] ?? '' );
}
function wp_remote_post( $url, $args ) {
	$GLOBALS['calls'][] = $args;
	check_dbx( 0 === $args['redirection'], 'Redirects disabled' );
	if ( str_ends_with( $url, '/oauth2/token' ) ) {
		if ( isset( $args['body']['code'] ) ) {
			return array( 'refresh_token' => 'private-test-token', 'scope' => 'file_requests.write', 'account_id' => 'demo' );
		}
		check_dbx( 'private-test-token' === $args['body']['refresh_token'], 'Refresh token round trip' );
		return array( 'access_token' => 'temporary' );
	}
	check_dbx( 'Bearer temporary' === $args['headers']['Authorization'], 'Authorization' );
	return array( 'id' => 'abc', 'is_open' => true, 'url' => $GLOBALS['reply'] );
}
function wp_remote_retrieve_response_code() { return 200; }
function wp_remote_retrieve_body( $response ) { return json_encode( $response ); }
$wpdb = new class() {
	public $prefix = 'wp_';
	public $meta;
	public function update( $table, $data ) { $this->meta = $data['dropbox_json']; return 1; }
	public function insert( $table, $data ) { return true; }
};
$calls = $mails = array();
$service = new Notification_Service( new Template_Engine(), new Entry_Repository() );
$link = 'https://www.dropbox.com/request/abc123';
foreach ( array( 'http://www.dropbox.com/request/a', 'https://www.dropbox.com/s/abc', 'https://dropbox.com.bad.example/request/a', $link . '?next=BAD', $link . '/../../' ) as $bad ) {
	check_dbx( ! Dropbox::valid_link( $bad ), 'Reject non-request links' );
}
$s = array(
	'dropboxEnabled' => true, 'dropboxMode' => 'manual', 'dropboxEmail' => 'customer',
	'dropboxAdmin' => 'admin@example.org', 'dropboxLink' => $link, 'dropboxDays' => 3,
	'dropboxFolder' => 'Forms', 'dropboxCustomerMsg' => 'Thanks', 'dropboxAdminMsg' => 'Check the entry',
);
$run = static function () use ( $service, &$s ) {
	$GLOBALS['mails'] = array();
	return $service->send( array( 'id' => 2, 'settings' => $s ), array( 'customer' => 'client@example.org' ), 42 );
};
$result = $run();
check_dbx( ! $calls && count( $mails ) === 2, 'Manual link must work offline' );
check_dbx( $mails[0]['to'] === array( 'client@example.org' ) && str_contains( $mails[0]['body'], $link ), 'Customer link' );
check_dbx( $mails[1]['to'] === array( 'admin@example.org' ) && str_contains( $mails[1]['body'], 'entry_id=42' ), 'Private admin entry' );
check_dbx( ! str_contains( $wpdb->meta . $mails[1]['body'] . json_encode( $result ), $link ), 'Link isolation' );
$ref = json_decode( $wpdb->meta, true )['path'];
check_dbx( str_contains( $mails[0]['body'], $ref ) && str_contains( $mails[1]['body'], $ref ), 'Common reference' );
$stored = json_decode( $wpdb->meta, true );
$delivery = new \MRN\Form\Dropbox_Delivery( new Template_Engine(), new Entry_Repository() );
$retry = array( 'channel' => 'dropbox_user', 'recipient' => 'client@example.org' );
$values = array( 'customer' => $retry['recipient'] );
$form = array( 'id' => 2, 'settings' => $s );
$mails = array();
$delivery->send( $form, $values, 42, $retry, $stored );
check_dbx( ! $calls && count( $mails ) === 1 && str_contains( $mails[0]['body'], $ref ), 'Retry only original shared invitation' );
$form['settings']['dropboxLink'] .= 'changed';
$delivery->send( $form, $values, 42, $retry, $stored );
check_dbx( count( $mails ) === 1, 'Changed links blocked' );
$delivery->send( $form, $values, 42, array( 'channel' => 'dropbox_admin', 'recipient' => $s['dropboxAdmin'] ), $stored );
check_dbx( count( $mails ) === 2 && ! str_contains( $mails[1]['body'], $link ), 'Manager only' );
$fail = 'client@example.org';
$run();
check_dbx( str_contains( $wpdb->meta, 'mail_failed' ) && count( $mails ) === 2, 'Manager warned on mail failure' );
$fail = '';
$s['dropboxMode'] = 'auto';
$s['dropboxAccount'] = 'different';
$run();
check_dbx( ! $calls && count( $mails ) === 1 && str_contains( $wpdb->meta, 'request_failed' ), 'No fallback to shared link' );
$connect = new ReflectionMethod( Dropbox::class, 'connect' );
check_dbx( $connect->invoke( null, array( 'key' => 'testapp', 'verifier' => 'demo' ), 'test-code' ), 'OAuth exchange' );
check_dbx( ! str_contains( json_encode( $opts ), 'private-test-token' ), 'Encrypted credential' );
$s['dropboxAccount'] = Dropbox::account();
$reply = $link . 'unique';
$run();
check_dbx( count( $mails ) === 2 && str_contains( $mails[0]['body'], $reply ), 'Unique URL' );
$payload = json_decode( end( $calls )['body'], true );
check_dbx( isset( $payload['deadline'] ) && '/Forms/2026/' . $payload['title'] === $payload['destination'], 'Destination and deadline' );
check_dbx( ! str_contains( json_encode( $calls ), 'client@example.org' ), 'No customer details sent to API' );
$reply = 'https://example.org/request/fake';
$run();
check_dbx( count( $mails ) === 1 && str_contains( $wpdb->meta, 'request_failed' ), 'Untrusted URL blocked' );
echo "Dropbox tests passed.\n";

function add_action( ...$args ) {}

function remove_action( ...$args ) {}
