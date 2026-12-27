<?php
/**
 * Location field markup and map assets.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** Render and initialize location fields and their editor. */
final class Location_UI {
	/**
	 * Load the location assets for the requested context.
	 *
	 * @param string $context Editor or public field.
	 */
	public static function assets( string $context ): void {
		wp_enqueue_style( 'mrnf-location', MRNF_URL . 'assets/css/location.css', array(), MRNF_VERSION );
		wp_enqueue_script( 'mrnf-location-map', MRNF_URL . 'assets/js/location-map.js', array(), MRNF_VERSION, true );
		wp_localize_script(
			'mrnf-location-map',
			'mrnfLocation',
			array(
				'key'           => Settings::get( 'maps_browser_key' ),
				'restUrl'       => esc_url_raw( rest_url( 'mrn-form/v1/forms/' ) ),
				'mapError'      => __( 'The map is unavailable. Try again or choose a meeting point if one is listed.', 'mrn-forms' ),
				'noKey'         => __( 'Add a Google Maps browser key in MRN Form → Settings to open the map.', 'mrn-forms' ),
				'noAddress'     => __( 'No matching address. Try a street address with the city, or place the pin on the map.', 'mrn-forms' ),
				'searching'     => __( 'Searching for the address…', 'mrn-forms' ),
				'checking'      => __( 'Checking your location…', 'mrn-forms' ),
				'accepted'      => __( 'This location is in the service area. Confirm it to continue.', 'mrn-forms' ),
				'confirmed'     => __( 'Location confirmed.', 'mrn-forms' ),
				'outside'       => __( 'Pickup is unavailable at this pin. Move it or select an approved meeting point.', 'mrn-forms' ),
				'checkError'    => __( 'Could not check the location. Try confirming it again.', 'mrn-forms' ),
				'selectMeeting' => __( 'Select a meeting point', 'mrn-forms' ),
				'finishFirst'   => __( 'Finish or cancel the current drawing before saving.', 'mrn-forms' ),
				'threePoints'   => __( 'Place at least three different corners on the map.', 'mrn-forms' ),
				'allowedCount'  => __( 'Service areas', 'mrn-forms' ),
				'excludedCount' => __( 'Excluded areas', 'mrn-forms' ),
				'remove'        => __( 'Remove', 'mrn-forms' ),
				'meetingPrompt' => __( 'Enter a name and a description of where to meet.', 'mrn-forms' ),
			)
		);
		wp_enqueue_script( 'mrnf-location-' . $context, MRNF_URL . 'assets/js/location-' . $context . '.js', array( 'mrnf-location-map' ), MRNF_VERSION, true );
	}

	/**
	 * Render an interactive location field.
	 *
	 * @param array  $field Field definition.
	 * @param string $id    Address input ID.
	 * @param string $name  Submission field name.
	 */
	public static function field( array $field, string $id, string $name ): void {
		self::assets( 'field' );
		$config             = Location::normalize( (array) ( $field['location'] ?? array() ) );
		$config['meetings'] = Location::meetings( $config );
		?>
		<div class="mrnf-location" data-mrnf-location="<?php echo esc_attr( wp_json_encode( $config ) ); ?>">
			<input type="hidden" name="<?php echo esc_attr( $name ); ?>" data-location-value>
			<div class="mrnf-location__row">
				<div class="mrnf-location__lookup">
					<input type="text" id="<?php echo esc_attr( $id ); ?>" data-location-address maxlength="220" autocomplete="off" placeholder="<?php echo esc_attr( $field['placeholder'] ? $field['placeholder'] : __( 'Street address and city', 'mrn-forms' ) ); ?>" aria-describedby="<?php echo esc_attr( $id ); ?>-error">
					<div data-location-results hidden></div>
				</div>
				<button type="button" class="mrnf-location__button" data-location-search><?php esc_html_e( 'Find address', 'mrn-forms' ); ?></button>
				<button type="button" class="mrnf-location__button" data-location-open><?php esc_html_e( 'Choose on map', 'mrn-forms' ); ?></button>
			</div>
			<div data-location-map-panel hidden>
				<p><?php esc_html_e( 'Place the pin where the vehicle can stop. Shaded green areas are served, and gray areas are excluded.', 'mrn-forms' ); ?></p>
				<div class="mrnf-location__map" data-location-map></div>
				<button type="button" class="mrnf-location__button" data-location-center><?php esc_html_e( 'Place pin at map center', 'mrn-forms' ); ?></button>
			</div>
			<label data-location-meetings hidden>
				<?php esc_html_e( 'Or meet at an approved pickup point', 'mrn-forms' ); ?>
				<select data-location-meeting aria-describedby="<?php echo esc_attr( $id ); ?>-error"></select>
			</label>
			<p data-location-status class="mrnf-location__status" role="status"></p>
			<div class="mrnf-location__row">
				<button type="button" class="mrnf-location__button" data-location-confirm hidden><?php esc_html_e( 'Confirm pickup location', 'mrn-forms' ); ?></button>
				<button type="button" class="mrnf-location__button" data-location-clear hidden aria-label="<?php esc_attr_e( 'Clear pickup location', 'mrn-forms' ); ?>"><?php esc_html_e( 'Clear', 'mrn-forms' ); ?></button>
			</div>
			<noscript><p><?php esc_html_e( 'Enable JavaScript to choose a pickup location.', 'mrn-forms' ); ?></p></noscript>
		</div>
		<?php
	}
}
