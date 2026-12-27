<?php
/**
 * Standalone form repository regression tests.
 *
 * @package MRN_Form
 */

define( 'ABSPATH', dirname( __DIR__ ) . DIRECTORY_SEPARATOR );
define( 'ARRAY_A', 'ARRAY_A' );

function __( string $value ): string { return $value; }
function absint( mixed $value ): int { return abs( (int) $value ); }
function sanitize_text_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_textarea_field( mixed $value ): string { return trim( strip_tags( (string) $value ) ); }
function sanitize_title( mixed $value ): string {
	$value = strtolower( trim( (string) $value ) );
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', $value ), '-' );
}
function sanitize_key( mixed $value ): string { return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) ); }
function sanitize_hex_color( mixed $value ): string|false { return preg_match( '/^#[0-9a-f]{6}$/i', (string) $value ) ? (string) $value : false; }
function sanitize_html_class( mixed $value ): string { return (string) preg_replace( '/[^A-Za-z0-9_-]/', '', (string) $value ); }
function esc_url_raw( mixed $value ): string { return (string) $value; }
function wp_kses_post( mixed $value ): string { return (string) $value; }
function wp_parse_args( array $args, array $defaults ): array { return array_merge( $defaults, $args ); }
function wp_json_encode( mixed $value ): string { return (string) json_encode( $value ); }
function get_current_user_id(): int { return 1; }
function current_time(): string { return '2026-08-01 12:00:00'; }
function get_bloginfo(): string { return 'MRN Test'; }
function get_option( string $key, mixed $default = false ): mixed { return $default; }

$wpdb = new class() {
	public string $prefix = 'wp_';
	public string $last_error = '';
	public array $updated = array();
	public array $rows = array(
		7 => array(
			'id' => '7', 'title' => 'Contact Form', 'slug' => 'stable-contact-slug',
			'status' => 'published', 'description' => '', 'fields' => '[]',
			'settings' => '{}', 'notifications' => '[]', 'user_id' => '1',
			'created_at' => '2026-08-01 10:00:00', 'updated_at' => '2026-08-01 10:00:00',
		),
	);

	public function prepare( string $query, mixed ...$args ): array {
		return array( 'query' => $query, 'args' => $args );
	}

	public function get_row( array $prepared ): ?array {
		$id = (int) ( $prepared['args'][1] ?? 0 );
		return $this->rows[ $id ] ?? null;
	}

	public function get_var(): int { return 0; }

	public function update( string $table, array $row, array $where ): int {
		$this->updated = compact( 'table', 'row', 'where' );
		return 1;
	}
};

require_once dirname( __DIR__ ) . '/includes/class-settings.php';
require_once dirname( __DIR__ ) . '/includes/class-database.php';
require_once dirname( __DIR__ ) . '/includes/class-field-registry.php';
require_once dirname( __DIR__ ) . '/includes/class-form-repository.php';

$repository = new \MRN\Form\Form_Repository();
$result = $repository->save(
	array(
		'id' => 7,
		'title' => 'Renamed Contact Form',
		'status' => 'published',
		'fields' => array(),
		'settings' => array(),
		'notifications' => array(
			array( 'id' => 'admin', 'name' => 'Admin', 'enabled' => true, 'to' => 'admin@example.com' ),
		),
	)
);

$errors = array();
if ( 7 !== $result ) {
	$errors[] = 'Updating an existing form should return its ID.';
}
if ( 'stable-contact-slug' !== ( $wpdb->updated['row']['slug'] ?? '' ) ) {
	$errors[] = 'Editing a form without a slug must preserve its existing stable slug.';
}
if ( 'published' !== ( $wpdb->updated['row']['status'] ?? '' ) ) {
	$errors[] = 'Editing notifications must preserve the published status.';
}

if ( $errors ) {
	fwrite( STDERR, implode( PHP_EOL, $errors ) . PHP_EOL );
	exit( 1 );
}

echo "Form repository tests passed.\n";

require_once dirname( __DIR__ ) . '/includes/class-calendar.php';
function wp_generate_password( $size ) { return substr( uniqid(), -$size ); }
$base = 'https://calendar.google.com/calendar/appointments/schedules/';
$wpdb->rows[7]['settings'] = json_encode( array( 'calendarUrl' => $base . 'A', 'calendarLabel' => 'First' ) );
$record = $repository->find( 7 );
if ( isset( $record['settings']['calendarUrl'] ) || 'First' !== $record['fields'][0]['label'] ) {
	throw new RuntimeException( 'Legacy calendar was not converted.' );
}
$record['fields'] = array(
	array( 'type' => 'date', 'key' => 'date' ),
	array( 'type' => 'calendar', 'calendarUrl' => $base . 'B' ),
	array( 'type' => 'text', 'key' => 'name' ),
	$record['fields'][0],
	array( 'type' => 'calendar', 'calendarUrl' => $base . 'C' ),
);
$repository->save( $record );
$wpdb->rows[7] = array_merge( $wpdb->rows[7], $wpdb->updated['row'] );
$loaded = $repository->find( 7 );
if ( array_column( $loaded['fields'], 'type' ) !== array( 'date', 'calendar', 'text', 'calendar', 'calendar' )
	|| array_column( $loaded['fields'], 'calendarUrl' ) !== array( $base . 'B', $base . 'A', $base . 'C' )
	|| str_contains( $wpdb->rows[7]['settings'], 'calendarUrl' ) ) {
	throw new RuntimeException( 'Calendar order or independent URLs were lost.' );
}
echo "Calendar migration and field ordering passed.\n";
require_once dirname( __DIR__ ) . '/includes/class-renderer.php';
function esc_attr( $value ) { return htmlspecialchars( $value ); }
function esc_html( $value ) { return htmlspecialchars( $value ); }
function esc_url( $value ) { return $value; }
function esc_attr_e( $value ) { echo esc_attr( $value ); }
$renderer = new \MRN\Form\Renderer( $repository );
$render_field = new ReflectionMethod( $renderer, 'field' );
foreach ( array( 1 => 'B', 3 => 'A', 4 => 'C' ) as $index => $schedule ) {
	$html = $render_field->invoke( $renderer, $loaded['fields'][ $index ] );
	if ( ! str_contains( $html, 'data-calendar="' . $base . $schedule . '?gv=true"' ) || 1 !== substr_count( $html, '<dialog' ) ) {
		throw new RuntimeException( 'Wrong calendar dialog.' );
	}
}
echo "Independent calendar rendering passed.\n";

foreach ( array( 'outline', 'filled', 'soft', 'link', 'invalid' ) as $variant ) {
	$valid = 'invalid' !== $variant;
	$field = \MRN\Form\Field_Registry::normalize(
		'calendar',
		array(
			'calendarUrl'   => $base . 'X',
			'calendarStyle' => $variant,
			'calendarColor' => $valid ? '#153156' : 'red;display:none',
		)
	);
	$html = $render_field->invoke( $renderer, $field );
	if ( ! str_contains( $html, 'data-button-style="' . ( $valid ? $variant : 'outline' ) . '"' )
		|| $valid !== str_contains( $html, '--booking-color:#153156' )
		|| str_contains( $html, 'display:none' ) ) {
		throw new RuntimeException( 'Unsafe or incorrect calendar style.' );
	}
}
$legacy_html = $render_field->invoke( $renderer, array_diff_key( $loaded['fields'][1], array_flip( array( 'calendarStyle', 'calendarColor' ) ) ) );
if ( ! str_contains( $legacy_html, 'data-button-style="outline"' ) || str_contains( $legacy_html, '--booking-color:' ) ) {
	throw new RuntimeException( 'Existing calendar should inherit the form color and use outline.' );
}
echo "Calendar variants, colors and defaults passed.\n";
