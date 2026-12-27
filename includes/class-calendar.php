<?php
/**
 * Google appointment schedules.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** Optional appointment picker. */
final class Calendar {
	/**
	 * Validate the public schedule and normalize the embed path.
	 *
	 * @param string $url Public schedule.
	 * @return string
	 */
	public static function canonical( string $url ): string {
		if ( ! preg_match( '~^https://calendar\.google\.com/(?:calendar/)?(?:u/\d+/)?appointments/schedules/([A-Za-z0-9_-]+)/?(?:\?[^#\s]*)?$~D', $url, $parts ) ) {
			return '';
		}
		return 'https://calendar.google.com/calendar/appointments/schedules/' . $parts[1];
	}

	/**
	 * Resolve short links only on explicit form save.
	 *
	 * @param string $url Public schedule.
	 * @return string
	 */
	public static function resolve( string $url ): string {
		if ( preg_match( '~^https://calendar\.app\.google/([A-Za-z0-9_-]+)/?(?:\?[^#\s]*)?$~D', $url, $parts ) ) {
			$response = wp_safe_remote_get(
				'https://calendar.app.google/' . $parts[1],
				array(
					'redirection'         => 0,
					'timeout'             => 8,
					'limit_response_size' => 4096,
				)
			);
			$url      = (string) wp_remote_retrieve_header( $response, 'location' );
		}
		return self::canonical( $url );
	}

	/** Supported calendar button variants. */
	public const STYLES = array( 'outline', 'filled', 'soft', 'link' );

	/**
	 * Print an independent booking action.
	 *
	 * @param string $url Public schedule.
	 * @param string $label Button label.
	 * @param string $style Button variant.
	 * @param string $color Optional button color.
	 * @return void
	 */
	public static function render( string $url, string $label, string $style = 'outline', string $color = '' ): void {
		$url = self::canonical( $url );
		if ( ! $url ) {
			return;
		}
		$style = in_array( $style, self::STYLES, true ) ? $style : 'outline';
		$color = sanitize_hex_color( $color );
		$label = $label ? $label : __( 'Choose a time', 'mrn-forms' );
		?>
		<div class="mrnf-booking" data-button-style="<?php echo esc_attr( $style ); ?>" style="<?php echo esc_attr( $color ? '--booking-color:' . $color : '' ); ?>">
			<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer" aria-haspopup="dialog">
				<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4"/></svg>
				<?php echo esc_html( $label ); ?>
			</a>
			<dialog aria-label="<?php echo esc_attr( $label ); ?>">
				<div><span class="mrnf-booking-mark" aria-hidden="true"><svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><rect x="3" y="5" width="18" height="16" rx="3"/><path d="M7 3v4m10-4v4M3 10h18m-12 5 2 2 4-4"/></svg></span><strong><?php echo esc_html( $label ); ?></strong>
					<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer">Google Calendar &#8599;</a>
					<button type="button" aria-label="<?php esc_attr_e( 'Close', 'mrn-forms' ); ?>" autofocus>&times;</button>
				</div>
				<iframe title="<?php echo esc_attr( $label ); ?>" referrerpolicy="no-referrer" data-calendar="<?php echo esc_url( $url . '?gv=true' ); ?>"></iframe>
			</dialog>
		</div>
		<?php
	}
}
