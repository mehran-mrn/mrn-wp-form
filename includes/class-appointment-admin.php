<?php
/**
 * Profile editor and booking controls.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** Administrative appointment actions. */
final class Appointment_Admin {
	/** Register only in admin requests. */
	public static function register(): void {
		add_action( 'admin_post_mrnf_schedule', array( self::class, 'save' ) );
		add_action( 'admin_post_mrnf_change_booking', array( self::class, 'change' ) );
		add_action( 'admin_post_mrnf_calendar_auth', array( self::class, 'authorize' ) );
		add_action( 'admin_post_nopriv_mrnf_calendar_auth', array( self::class, 'authorize' ) );
	}

	/** Safe options for the field inspector. */
	public static function choices(): array {
		$choices = array(
			array(
				'value' => '',
				'label' => __( 'Public booking link', 'mrn-forms' ),
			),
		);
		foreach ( Appointments::profiles() as $id => $p ) {
			$choices[] = array(
				'value' => $id,
				'label' => $p['label'],
			);
		}
		return $choices;
	}

	/**
	 * Create a short-lived single-use authorization grant.
	 *
	 * @param string $id Profile key.
	 * @param array  $profile Configuration.
	 */
	private static function link( string $id, array $profile ): string {
		$state = bin2hex( random_bytes( 32 ) );
		set_transient( 'mrnf_auth_' . $state, array( $id, hash( 'sha256', wp_json_encode( $profile ) ) ), 1800 );
		return 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query(
			array(
				'client_id'     => $profile['client'],
				'redirect_uri'  => Appointment_API::callback(),
				'scope'         => Appointment_API::SCOPES,
				'response_type' => 'code',
				'access_type'   => 'offline',
				'prompt'        => 'consent select_account',
				'login_hint'    => $profile['email'],
				'state'         => $state,
			)
		);
	}

	/** Handle a Google redirect. State replaces a WordPress user nonce for the external owner. */
	public static function authorize(): void {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- One-time OAuth state.
		$key      = 'mrnf_auth_' . sanitize_key( wp_unslash( $_GET['state'] ?? '' ) );
		$grant    = get_transient( $key );
		$profiles = Appointments::profiles();
		$profile  = $profiles[ $grant[0] ?? '' ] ?? array();
		if ( ! $profile || ! hash_equals( $grant[1], hash( 'sha256', wp_json_encode( $profile ) ) ) || ! delete_transient( $key ) ) {
			wp_die( esc_html__( 'Expired link. Ask for a new one.', 'mrn-forms' ) );
		}
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- OAuth state consumed above.
		$code               = sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) );
		$result             = Appointment_API::exchange(
			$profile,
			array(
				'code'         => $code,
				'grant_type'   => 'authorization_code',
				'redirect_uri' => Appointment_API::callback(),
			)
		);
		$profile['refresh'] = Appointment_API::secret( $result['refresh_token'] ?? '' );
		if ( ! $profile['refresh'] || empty( $result['access_token'] ) || strcasecmp( Appointment_API::identity( $result['access_token'] ), $profile['email'] ) || ! in_array( 'https://www.googleapis.com/auth/calendar.events.owned', explode( ' ', $result['scope'] ?? '' ), true ) || null === Appointment_API::busy( $profile, time(), time() + DAY_IN_SECONDS ) ) {
			wp_die( esc_html__( 'Check the Google account, calendar ID and granted permissions.', 'mrn-forms' ) );
		}
		$profiles = Appointments::profiles();
		if ( ! hash_equals( $grant[1], hash( 'sha256', wp_json_encode( $profiles[ $grant[0] ] ?? array() ) ) ) ) {
			wp_die( esc_html__( 'Settings changed. Please reconnect.', 'mrn-forms' ) );
		}
		$profiles[ $grant[0] ] = $profile;
		update_option( Appointments::OPTION, $profiles, false );
		wp_die( esc_html__( 'Account connected. The administrator can now enable booking.', 'mrn-forms' ), '', array( 'response' => 200 ) );
	}

	/** Profile fields and defaults. */
	private static function fields(): array {
		return array(
			'label'      => array( __( 'Schedule name', 'mrn-forms' ), 'text', '' ),
			'email'      => array( __( 'Primary Google email', 'mrn-forms' ), 'email', '' ),
			'calendar'   => array( __( 'Owned calendar ID or primary', 'mrn-forms' ), 'text', 'primary' ),
			'client'     => array( __( 'OAuth web client ID', 'mrn-forms' ), 'text', '' ),
			'secret'     => array( __( 'Client secret (leave blank to keep)', 'mrn-forms' ), 'password', '' ),
			'zone'       => array( __( 'Time zone (IANA)', 'mrn-forms' ), 'text', wp_timezone_string() ),
			'start'      => array( __( 'Start time', 'mrn-forms' ), 'time', '09:00' ),
			'end'        => array( __( 'End time', 'mrn-forms' ), 'time', '17:00' ),
			'duration'   => array( __( 'Meeting length in minutes', 'mrn-forms' ), 'number', 30, 5, 480 ),
			'gap'        => array( __( 'Buffer in minutes', 'mrn-forms' ), 'number', 0, 0, 240 ),
			'notice'     => array( __( 'Minimum notice in minutes', 'mrn-forms' ), 'number', 120, 0, 43200 ),
			'horizon'    => array( __( 'Days including today', 'mrn-forms' ), 'number', 14, 1, 90 ),
			'exceptions' => array( __( 'Closed dates (YYYY-MM-DD, comma separated)', 'mrn-forms' ), 'text', '' ),
			'title'      => array( __( 'Google invitation title', 'mrn-forms' ), 'text', __( 'Consultation', 'mrn-forms' ) ),
			'notify'     => array( __( 'Host email subject (blank disables extra email)', 'mrn-forms' ), 'text', '#{entry_id} · {status} · {time}' ),
		);
	}

	/** Save administrator configuration. */
	public static function save(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 403 );
		}
		check_admin_referer( 'mrnf_schedule' );
		$profiles = Appointments::profiles();
		$id       = sanitize_key( wp_unslash( $_POST['profile'] ?? '' ) );
		if ( ! $id ) {
			$id = wp_generate_uuid4();
		}
		$old   = $profiles[ $id ] ?? array();
		$input = isset( $_POST['config'] ) ? array_map( 'sanitize_text_field', wp_unslash( (array) $_POST['config'] ) ) : array();
		$p     = array();
		foreach ( self::fields() as $key => $field ) {
			$value = trim( $input[ $key ] ?? '' );
			if ( 'number' === $field[1] ) {
				if ( ! ctype_digit( $value ) || (int) $value < $field[3] || (int) $value > $field[4] ) {
					wp_die( esc_html( $field[0] ) );
				}
				$value = (int) $value;
			}
			$p[ $key ] = $value;
		}
		$p['days']       = array_values( array_intersect( range( 1, 7 ), array_map( 'absint', (array) ( $_POST['days'] ?? array() ) ) ) );
		$p['exceptions'] = array_values( array_filter( array_map( 'trim', explode( ',', $p['exceptions'] ) ) ) );
		foreach ( $p['exceptions'] as $date ) {
			$parsed = \DateTimeImmutable::createFromFormat( '!Y-m-d', $date );
			if ( ! $parsed || $parsed->format( 'Y-m-d' ) !== $date ) {
				wp_die( esc_html__( 'Invalid closed date.', 'mrn-forms' ) );
			}
		}
		foreach ( array( 'start', 'end' ) as $key ) {
			if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/', $p[ $key ] ) ) {
				wp_die( esc_html__( 'Invalid schedule hours.', 'mrn-forms' ) );
			}
		}
		$p['secret'] = $p['secret'] ? Appointment_API::secret( $p['secret'] ) : ( $old['secret'] ?? '' );
		if ( ! $p['label'] || ! $p['title'] || ! $p['days'] || ! is_email( $p['email'] ) || ! $p['calendar'] || ! str_ends_with( $p['client'], '.apps.googleusercontent.com' ) || ! $p['secret'] || ! in_array( $p['zone'], timezone_identifiers_list(), true ) || strtotime( $p['end'] ) - strtotime( $p['start'] ) < 60 * $p['duration'] ) {
			wp_die( esc_html__( 'Check schedule, weekdays, time zone and Google OAuth credentials.', 'mrn-forms' ) );
		}
		$p['refresh'] = $old['refresh'] ?? '';
		foreach ( array( 'email', 'client', 'secret', 'calendar' ) as $key ) {
			if ( ( $old[ $key ] ?? '' ) !== $p[ $key ] || isset( $_POST['disconnect'] ) ) {
				$p['refresh'] = '';
			}
		}
		$p['active'] = ! empty( $p['refresh'] ) && isset( $_POST['active'] );
		if ( $p['active'] && null === Appointment_API::busy( $p, time(), time() + DAY_IN_SECONDS ) ) {
			wp_die( esc_html__( 'Calendar unavailable. Please reconnect.', 'mrn-forms' ) );
		}
		$profiles[ $id ] = $p;
		update_option( Appointments::OPTION, $profiles, false );
		wp_safe_redirect( admin_url( 'admin.php?page=mrn-form-appointments&profile=' . $id ) );
		exit;
	}

		/** Inline help shared by both editors. */
	public static function guide(): string {
		ob_start();
		?>
<details class="mrnf-schedule-guide"><summary><?php esc_html_e( 'How to add Google Calendar', 'mrn-forms' ); ?></summary>
<strong><?php esc_html_e( 'Public link · booking happens on Google', 'mrn-forms' ); ?></strong><ol>
<li><?php esc_html_e( 'In Google Calendar, create an appointment schedule. Under Booking pages, copy its public booking link.', 'mrn-forms' ); ?></li>
<li><?php esc_html_e( 'Add Google Calendar to your form. Select Public booking link, paste the link, then save and test. Visitors can book without submitting the form.', 'mrn-forms' ); ?></li>
</ol>
<strong><?php esc_html_e( 'Calendar API · book after form submission', 'mrn-forms' ); ?></strong><ol>
<li><?php esc_html_e( 'In Google Cloud enable Calendar API, configure the OAuth audience and create a Web application client. Register the redirect URI shown in Appointment schedules. Add the calendar owner to Test users if testing.', 'mrn-forms' ); ?></li>
<li><?php esc_html_e( 'In Forms → Appointment schedules enter the owner email, client ID and secret. Choose hours and a time zone. Save, have the owner open the private link and approve, then reload, enable bookings and save.', 'mrn-forms' ); ?></li>
<li><?php esc_html_e( 'Add Email and Google Calendar to your form. Select the schedule and email field, choose whether a time is required, enable entry storage and save. Reload a previously open editor first.', 'mrn-forms' ); ?></li>
<li><?php esc_html_e( 'Test a booking and check Inbox and Google Calendar. Disable old public booking links in Google if the form must always be submitted. Changes made in Google do not sync back.', 'mrn-forms' ); ?></li>
</ol>

<a href="https://console.cloud.google.com/apis/library/calendar-json.googleapis.com" target="_blank" rel="noopener noreferrer">Google Cloud ↗</a>
<a href="<?php echo esc_url( admin_url( 'admin.php?page=mrn-form-appointments' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Appointment schedules', 'mrn-forms' ); ?> ↗</a>
</details>
		<?php
		return (string) ob_get_clean();
	}

	/** Calendar settings page. */
	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$url      = admin_url( 'admin.php?page=mrn-form-appointments' );
		$profiles = Appointments::profiles();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only tab.
		$id = sanitize_key( wp_unslash( $_GET['profile'] ?? '' ) );
		$p  = $profiles[ $id ] ?? array();
		?>
<div class="wrap"><h1><?php esc_html_e( 'Appointment schedules', 'mrn-forms' ); ?></h1>
		<?php echo wp_kses_post( self::guide() ); ?>
<p><?php esc_html_e( 'Use an OAuth web client with Google Calendar API enabled. Register this exact redirect URI.', 'mrn-forms' ); ?> <code><?php echo esc_html( Appointment_API::callback() ); ?></code></p>
<p><a class="button" href="<?php echo esc_url( $url ); ?>"><?php esc_html_e( 'New schedule', 'mrn-forms' ); ?></a>
		<?php foreach ( $profiles as $key => $item ) : ?>
<a class="button" href="<?php echo esc_url( add_query_arg( 'profile', $key, $url ) ); ?>"><?php echo esc_html( $item['label'] ); ?></a>
<?php endforeach; ?></p>
		<?php if ( $p && empty( $p['refresh'] ) ) : ?>
<p><?php esc_html_e( 'Send this private link only to the calendar owner. It expires in 30 minutes. Reload after authorization.', 'mrn-forms' ); ?></p>
<textarea readonly rows="3" class="large-text"><?php echo esc_textarea( self::link( $id, $p ) ); ?></textarea>
<?php endif; ?>
<form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
		<?php wp_nonce_field( 'mrnf_schedule' ); ?>
<input type="hidden" name="action" value="mrnf_schedule">
<input type="hidden" name="profile" value="<?php echo esc_attr( $p ? $id : '' ); ?>">
		<?php if ( ! empty( $p['refresh'] ) ) : ?>
<p><label><input type="checkbox" name="active" <?php checked( ! empty( $p['active'] ) ); ?>><?php esc_html_e( 'Connected · enable bookings', 'mrn-forms' ); ?></label>
<label><input type="checkbox" name="disconnect"><?php esc_html_e( 'Disconnect locally', 'mrn-forms' ); ?></label></p>
<?php endif; ?>
<fieldset><legend><?php esc_html_e( 'Available weekdays', 'mrn-forms' ); ?></legend>
		<?php
		global $wp_locale;
		foreach ( range( 1, 7 ) as $day ) :
			?>
<label><input type="checkbox" name="days[]" value="<?php echo esc_attr( (string) $day ); ?>" <?php checked( in_array( $day, $p['days'] ?? range( 1, 5 ), true ) ); ?>><?php echo esc_html( $wp_locale->get_weekday( $day % 7 ) ); ?></label>
		<?php endforeach; ?></fieldset>
<table class="form-table">
		<?php
		foreach ( self::fields() as $key => $field ) :
			$value = 'secret' === $key ? '' : ( $p[ $key ] ?? $field[2] );
			?>
<tr><th><label for="schedule-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $field[0] ); ?></label></th>
<td><input class="regular-text" id="schedule-<?php echo esc_attr( $key ); ?>" name="config[<?php echo esc_attr( $key ); ?>]" type="<?php echo esc_attr( $field[1] ); ?>" value="<?php echo esc_attr( is_array( $value ) ? implode( ', ', $value ) : (string) $value ); ?>" autocomplete="off"></td></tr>
		<?php endforeach; ?></table>
		<?php submit_button(); ?></form></div>
		<?php
	}

	/** Update an existing reservation using saved metadata only. */
	public static function change(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 403 );
		}
		$id = absint( $_POST['entry_id'] ?? 0 );
		check_admin_referer( 'mrnf_change_' . $id );
		$entry  = ( new Entry_Repository() )->find( $id );
		$record = Database::decode( $entry['appointment_json'] ?? '' );
		if ( 'confirmed' !== ( $record['status'] ?? '' ) ) {
			wp_die( esc_html__( 'No confirmed appointment.', 'mrn-forms' ) );
		}
		$cancel = isset( $_POST['cancel'] );
		if ( ! $cancel ) {
			$record['time'] = absint( $_POST['slot'] ?? 0 );
		}
		if ( ! Appointments::commit( $id, $record, $cancel ? 'DELETE' : 'PATCH' ) ) {
			wp_die( esc_html__( 'Unable to update. Check Google Calendar before retrying.', 'mrn-forms' ) );
		}
		wp_safe_redirect( admin_url( 'admin.php?page=mrn-form-entries&entry_id=' . $id ) );
		exit;
	}

	/**
	 * Booking state and management.
	 *
	 * @param array $entry Stored entry.
	 * @param bool  $compact Summary.
	 */
	public static function entry( array $entry, bool $compact = false ): void {
		$record = Database::decode( $entry['appointment_json'] ?? '' );
		if ( empty( $record['status'] ) ) {
			return;
		}
		$profile = Appointments::profiles()[ $record['profile'] ] ?? array();
		echo '<p>' . esc_html( $record['status'] . ' · ' . ( $record['label'] ?? wp_date( 'c', $record['time'] ) ) ) . '</p>';
		if ( $compact || ! current_user_can( 'manage_options' ) || 'confirmed' !== $record['status'] || ! $profile ) {
			return;
		}
		?>
<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<?php wp_nonce_field( 'mrnf_change_' . $entry['id'] ); ?>
<input type="hidden" name="entry_id" value="<?php echo esc_attr( (string) $entry['id'] ); ?>">
<input type="hidden" name="action" value="mrnf_change_booking">
<select name="slot" aria-label="<?php esc_attr_e( 'New time', 'mrn-forms' ); ?>">
<option value=""><?php esc_html_e( 'Choose a time', 'mrn-forms' ); ?></option>
		<?php foreach ( Appointments::available( $profile ) as $time => $label ) : ?>
<option value="<?php echo esc_attr( (string) $time ); ?>"><?php echo esc_html( $label ); ?></option>
<?php endforeach; ?></select>
<button class="button" type="submit"><?php esc_html_e( 'Reschedule', 'mrn-forms' ); ?></button>
<details><summary><?php esc_html_e( 'Cancel appointment', 'mrn-forms' ); ?></summary>
<button type="submit" class="button" name="cancel"><?php esc_html_e( 'Confirm cancellation and notify guest', 'mrn-forms' ); ?></button></details>
</form>
		<?php
	}
}
