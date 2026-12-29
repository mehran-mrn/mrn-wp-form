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
		$p['windows'] = array();
		$custom       = isset( $_POST['windows'] ) ? map_deep( wp_unslash( (array) $_POST['windows'] ), 'sanitize_text_field' ) : array();
		foreach ( $p['days'] as $day ) {
			$previous = 0;
			foreach ( (array) ( $custom[ $day ] ?? array() ) as $pair ) {
				$from = $pair[0] ?? '';
				$to   = $pair[1] ?? '';

				if ( ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $from ) || ! preg_match( '/^(?:[01]\d|2[0-3]):[0-5]\d$/D', $to ) || strtotime( $from ) < $previous || strtotime( $to ) - strtotime( $from ) < 60 * $p['duration'] ) {
					wp_die( esc_html__( 'Check the start and end times. Use separate, ordered time ranges.', 'mrn-forms' ) );
				}
				$p['windows'][ $day ][] = array( $from, $to );
				$previous               = strtotime( $to ) + 60 * $p['gap'];
			}
			if ( empty( $p['windows'][ $day ] ) ) {
				wp_die( esc_html__( 'Invalid schedule hours.', 'mrn-forms' ) );
			}
		}
		// Retain a compatible fallback for earlier readers. Each selected day has explicit hours.
		$first                         = $p['windows'][ $p['days'][0] ?? 0 ][0] ?? array( '09:00', '17:00' );
		list( $p['start'], $p['end'] ) = $first;
		$p['secret']                   = $p['secret'] ? Appointment_API::secret( $p['secret'] ) : ( $old['secret'] ?? '' );
		if ( ! $p['label'] || ! $p['title'] || ! $p['days'] || ! $p['calendar'] || ( ( $p['email'] || $p['client'] || $p['secret'] ) && ( ! is_email( $p['email'] ) || ! str_ends_with( $p['client'], '.apps.googleusercontent.com' ) || ! $p['secret'] ) ) || ! in_array( $p['zone'], timezone_identifiers_list(), true ) || strtotime( $p['end'] ) - strtotime( $p['start'] ) < 60 * $p['duration'] ) {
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
		wp_safe_redirect( admin_url( 'admin.php?page=mrn-form-appointments&saved=1&profile=' . $id ) );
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

		/** Render a labeled profile field.
		 *
		 * @param array  $profile Schedule.
		 * @param string $key Setting.
		 */
	private static function input( array $profile, string $key ): void {
		$field = self::fields()[ $key ];
		$value = 'secret' === $key ? '' : ( $profile[ $key ] ?? $field[2] );
		?>
		<label class="mrnf-input"><span><?php echo esc_html( $field[0] ); ?></span>
		<?php if ( 'zone' === $key ) : ?>
		<select name="config[zone]" dir="ltr">
			<?php foreach ( timezone_identifiers_list() as $zone ) : ?>
			<option <?php selected( $value, $zone ); ?>><?php echo esc_html( $zone ); ?></option>
		<?php endforeach; ?>
		</select>
		<?php else : ?>
		<input name="config[<?php echo esc_attr( $key ); ?>]" type="<?php echo esc_attr( $field[1] ); ?>" value="<?php echo esc_attr( is_array( $value ) ? implode( ', ', $value ) : (string) $value ); ?>" autocomplete="<?php echo 'secret' === $key ? 'new-password' : 'off'; ?>"
			<?php if ( isset( $field[3] ) ) : ?>
			min="<?php echo (int) $field[3]; ?>" max="<?php echo (int) $field[4]; ?>" required
		<?php endif; ?>
			<?php
			if ( in_array( $key, array( 'label', 'title', 'calendar' ), true ) ) :
				?>
				required<?php endif; ?>>
		<?php endif; ?></label>
		<?php
	}

	/** Calendar settings page. */
	public static function page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		global $wp_locale;
		$url      = admin_url( 'admin.php?page=mrn-form-appointments' );
		$profiles = Appointments::profiles();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only selection.
		$id        = sanitize_key( wp_unslash( $_GET['profile'] ?? array_key_first( $profiles ) ?? '' ) );
		$p         = $profiles[ $id ] ?? array();
		$connected = ! empty( $p['refresh'] );
		$pending   = ! $connected && ! empty( $p['secret'] );
		$days      = $p['days'] ?? range( 1, 5 );
		$defaults  = array( ! empty( $p['start'] ) ? $p['start'] : '09:00', ! empty( $p['end'] ) ? $p['end'] : '17:00' );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Success message only.
		$saved = isset( $_GET['saved'] );
		?>
		<div class="mrnf-agenda">
			<?php
			if ( $saved ) :
				?>
				<p role="status" class="mrnf-saved"><?php esc_html_e( 'Schedule saved.', 'mrn-forms' ); ?></p><?php endif; ?>
			<div class="mrnf-schedule-bar">
				<h2><?php esc_html_e( 'Appointment schedules', 'mrn-forms' ); ?></h2>
				<?php if ( $profiles ) : ?>
				<select aria-label="<?php esc_attr_e( 'Schedule name', 'mrn-forms' ); ?>" data-profile-picker>
					<?php
					if ( ! $p ) :
						?>
						<option value=""><?php esc_html_e( 'New schedule', 'mrn-forms' ); ?></option><?php endif; ?>
					<?php foreach ( $profiles as $key => $item ) : ?>
					<option value="<?php echo esc_url( add_query_arg( 'profile', $key, $url ) ); ?>" <?php selected( $key, $id ); ?>><?php echo esc_html( $item['label'] ); ?></option>
					<?php endforeach; ?>
				</select>
				<a class="mrnf-button" href="<?php echo esc_url( $url . '&profile=' ); ?>">＋ <?php esc_html_e( 'New schedule', 'mrn-forms' ); ?></a>
				<?php endif; ?>
			</div>
			<form class="mrnf-settings" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" data-week-editor>
			<?php wp_nonce_field( 'mrnf_schedule' ); ?>
			<input type="hidden" name="action" value="mrnf_schedule">
			<input type="hidden" name="profile" value="<?php echo esc_attr( $p ? $id : '' ); ?>">
			<div class="mrnf-schedule-grid">
			<section class="mrnf-panel mrnf-week">
				<div class="mrnf-panel__head"><div><h2><?php esc_html_e( 'Weekly hours', 'mrn-forms' ); ?></h2>
				<p><?php esc_html_e( 'Turn on a day to set its hours. Use + to add up to three time ranges per day.', 'mrn-forms' ); ?></p></div></div>
				<?php
				foreach ( range( 1, 7 ) as $day ) :
					$on      = in_array( $day, $days, true );
					$name    = $wp_locale->get_weekday( $day % 7 );
					$windows = $p['windows'][ $day ] ?? array( $defaults );
					?>
					<div class="mrnf-week-day" data-day="<?php echo (int) $day; ?>" role="group" aria-label="<?php echo esc_attr( $name ); ?>">
						<label class="mrnf-mini-switch"><input type="checkbox" name="days[]" value="<?php echo (int) $day; ?>" <?php checked( $on ); ?>><i aria-hidden="true"></i><b><?php echo esc_html( $name ); ?></b></label>
						<small data-closed
						<?php
						if ( $on ) {
							echo 'hidden'; }
						?>
						><?php esc_html_e( 'Closed', 'mrn-forms' ); ?></small>
						<div data-periods
						<?php
						if ( ! $on ) {
							echo 'hidden'; }
						?>
						>
						<?php foreach ( $windows as $index => $pair ) : ?>
							<div class="mrnf-period">
							<?php foreach ( array( __( 'From', 'mrn-forms' ), __( 'To', 'mrn-forms' ) ) as $edge => $caption ) : ?>
								<label><?php echo esc_html( $caption ); ?><input dir="ltr" type="time" required <?php disabled( ! $on ); ?> name="windows[<?php echo (int) $day; ?>][<?php echo (int) $index; ?>][<?php echo (int) $edge; ?>]" value="<?php echo esc_attr( $pair[ $edge ] ); ?>"></label>
							<?php endforeach; ?>
							<button type="button" class="mrnf-tool" data-remove title="<?php esc_attr_e( 'Remove hours', 'mrn-forms' ); ?>"><span class="dashicons dashicons-trash" aria-hidden="true"></span></button>
							</div>
						<?php endforeach; ?>
						</div>
						<div data-tools
						<?php
						if ( ! $on ) {
							echo 'hidden'; }
						?>
						>
						<button class="mrnf-tool" type="button" data-add title="<?php esc_attr_e( 'Add hours', 'mrn-forms' ); ?>"><span class="dashicons dashicons-plus-alt2" aria-hidden="true"></span></button>
						<button class="mrnf-tool" type="button" data-copy-day title="<?php esc_attr_e( 'Copy hours to other days', 'mrn-forms' ); ?>"><span class="dashicons dashicons-admin-page" aria-hidden="true"></span></button>
						</div>
					</div>
				<?php endforeach; ?>
				<p role="alert" data-week-error hidden><?php esc_html_e( 'Select at least one day and check for overlapping hours, short periods or missing breaks.', 'mrn-forms' ); ?></p>
			</section>
			<div class="mrnf-schedule-side">
				<section class="mrnf-panel">
				<div class="mrnf-panel__head"><h2><?php esc_html_e( 'Appointment details', 'mrn-forms' ); ?></h2></div>
				<?php
				self::input( $p, 'label' );
				self::input( $p, 'zone' );
				self::input( $p, 'duration' );
				?>
				</section>
				<details class="mrnf-panel" data-account
				<?php
				if ( $pending ) :
					?>
					open<?php endif; ?>>
				<summary>Google Calendar <span class="mrnf-state <?php echo $connected ? 'is-ready' : ''; ?>"><?php echo esc_html( ! empty( $p['active'] ) ? __( 'Active', 'mrn-forms' ) : ( $connected ? __( 'Connected', 'mrn-forms' ) : ( $pending ? __( 'Awaiting approval', 'mrn-forms' ) : __( 'Not connected', 'mrn-forms' ) ) ) ); ?></span></summary>
				<?php if ( $connected ) : ?>
					<label class="mrnf-toggle"><input type="checkbox" name="active" <?php checked( ! empty( $p['active'] ) ); ?>><i></i><b><?php esc_html_e( 'Enable bookings', 'mrn-forms' ); ?></b></label>
				<?php elseif ( $pending ) : ?>
					<p><?php esc_html_e( 'Send this private link only to the calendar owner. It expires in 30 minutes. Reload after authorization.', 'mrn-forms' ); ?></p>
					<input type="text" dir="ltr" class="widefat" data-link readonly aria-label="<?php esc_attr_e( 'Private link', 'mrn-forms' ); ?>" value="<?php echo esc_attr( self::link( $id, $p ) ); ?>">
					<button type="button" class="mrnf-button" data-clip data-done="<?php esc_attr_e( 'Copied', 'mrn-forms' ); ?>"><?php esc_html_e( 'Copy private link', 'mrn-forms' ); ?></button>
				<?php else : ?>
					<p><?php esc_html_e( 'Save your hours first. Connect Google when you are ready to accept bookings.', 'mrn-forms' ); ?></p>
				<?php endif; ?>
				<?php self::input( $p, 'email' ); ?>
				<details
				<?php
				if ( ! $connected && ! $pending ) :
					?>
					open<?php endif; ?>>
				<summary><?php esc_html_e( 'Connection settings', 'mrn-forms' ); ?></summary>
				<p><?php esc_html_e( 'Redirect URI for Google Cloud', 'mrn-forms' ); ?></p>
				<input type="text" class="widefat" dir="ltr" readonly data-link aria-label="Redirect URI" value="<?php echo esc_url( Appointment_API::callback() ); ?>">
				<button type="button" class="mrnf-button" data-clip data-done="<?php esc_attr_e( 'Copied', 'mrn-forms' ); ?>"><?php esc_html_e( 'Copy redirect URI', 'mrn-forms' ); ?></button>
				<?php
				self::input( $p, 'client' );
				self::input( $p, 'secret' );
				self::input( $p, 'calendar' );
				?>
				<?php
				if ( $connected ) :
					?>
					<label><input type="checkbox" name="disconnect"><?php esc_html_e( 'Disconnect locally', 'mrn-forms' ); ?></label><?php endif; ?>
				</details>
				</details>
				<details class="mrnf-panel"><summary><?php esc_html_e( 'Booking rules and emails', 'mrn-forms' ); ?></summary>
				<?php
				foreach ( array( 'gap', 'notice', 'horizon', 'exceptions', 'title', 'notify' ) as $key ) {
					self::input( $p, $key ); }
				?>
				</details>
				<?php echo wp_kses_post( self::guide() ); ?>
			</div></div>
			<div class="mrnf-settings__save"><button class="mrnf-button mrnf-button--primary mrnf-button--large" type="submit"><?php esc_html_e( 'Save schedule', 'mrn-forms' ); ?></button></div>
			</form>
			<dialog aria-labelledby="mrnf-copy-title"><h2 id="mrnf-copy-title"><?php esc_html_e( 'Copy hours to other days', 'mrn-forms' ); ?></h2>
			<p><?php esc_html_e( 'This replaces the hours on the selected days.', 'mrn-forms' ); ?></p>
			<form method="dialog"><div data-targets></div><button class="mrnf-button" value="cancel"><?php esc_html_e( 'Cancel', 'mrn-forms' ); ?></button>
			<button class="mrnf-button mrnf-button--primary" value="apply"><?php esc_html_e( 'Apply', 'mrn-forms' ); ?></button></form></dialog>
		</div>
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
