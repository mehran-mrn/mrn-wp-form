<?php
/**
 * Availability and entry-bound reservations.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** The public form never receives credentials or busy event details. */
final class Appointments {
	const OPTION = 'mrnf_appointments';

	/** Profiles indexed by immutable ID. */
	public static function profiles(): array {
		return (array) get_option( self::OPTION, array() );
	}

	/**
	 * Compute candidate starts on local calendar days.
	 *
	 * @param array $profile Schedule.
	 * @param int   $now UTC timestamp.
	 * @param array $ranges Busy pairs.
	 */
	public static function slots( array $profile, int $now, array $ranges ): array {
		$out      = array();
		$zone     = new \DateTimeZone( $profile['zone'] );
		$day      = ( new \DateTimeImmutable( '@' . $now ) )->setTimezone( $zone )->setTime( 12, 0 );
		$duration = 60 * $profile['duration'];
		$gap      = 60 * $profile['gap'];
		for ( $i = 0;$i < $profile['horizon'];++$i, $day = $day->modify( '+1 day' ) ) {
			if ( ! in_array( (int) $day->format( 'N' ), $profile['days'], true ) || in_array( $day->format( 'Y-m-d' ), $profile['exceptions'], true ) ) {
				continue;
			}
			$windows = $profile['windows'][ (int) $day->format( 'N' ) ] ?? array( array( $profile['start'], $profile['end'] ) );
			foreach ( $windows as $window ) {
				$start = $day->setTime( ...array_map( 'intval', explode( ':', $window[0] ) ) )->getTimestamp();
				$end   = $day->setTime( ...array_map( 'intval', explode( ':', $window[1] ) ) )->getTimestamp();
				for ( $time = $start;$time + $duration <= $end;$time += $duration + $gap ) {
					if ( $time < $now + 60 * $profile['notice'] ) {
						continue;
					}
					foreach ( $ranges as $range ) {
						if ( $range[0] < $time + $duration + $gap && $range[1] > $time - $gap ) {
							continue 2;
						}
					}
					$out[ $time ] = wp_date( 'D, M j · g:i A T', $time, $zone );
				}
			}
		}
		return $out;
	}

	/**
	 * Fetch candidate slots with a short cache for rendering only.
	 *
	 * @param array $profile Schedule.
	 */
	public static function available( array $profile ): array {
		if ( empty( $profile['active'] ) ) {
			return array();
		}
		$key    = 'mrnf_slots_' . md5( wp_json_encode( $profile ) );
		$ranges = get_transient( $key );
		$now    = time();
		if ( false === $ranges ) {
			$ranges = Appointment_API::busy( $profile, $now - $profile['gap'] * 60, $now + ( $profile['horizon'] + 1 ) * DAY_IN_SECONDS );
			set_transient( $key, $ranges ?? 'offline', 45 );
		}
		return is_array( $ranges ) ? self::slots( $profile, $now, $ranges ) : array();
	}

	/**
	 * Render native keyboard-accessible choices.
	 *
	 * @param array  $field Definition.
	 * @param string $id Control ID.
	 */
	public static function render( array $field, string $id ): void {
		$profile = self::profiles()[ $field['schedule'] ] ?? array();
		$slots   = self::available( $profile );
		if ( ! $slots ) {
			echo '<div class="mrnf-appointment"><p>' . esc_html( ! empty( $field['required'] ) ? __( 'No times available. Please contact us or try again later.', 'mrn-forms' ) : __( 'Submit your request and we will contact you to arrange a time. No appointment is booked yet.', 'mrn-forms' ) ) . '</p></div>';
			return;
		}
		echo '<label class="mrnf-field__label" for="' . esc_attr( $id ) . '">' . esc_html( $field['label'] . ' · ' . $profile['zone'] ) . '</label>';
		echo '<select data-schedule-zone="' . esc_attr( $profile['zone'] ) . '" id="' . esc_attr( $id ) . '" name="mrnf[' . esc_attr( $field['key'] ) . ']" ' . ( ! empty( $field['required'] ) ? 'required' : '' ) . '><option value="">' . esc_html( ! empty( $field['required'] ) ? __( 'Choose a time', 'mrn-forms' ) : __( 'Contact me to arrange a time', 'mrn-forms' ) ) . '</option>';
		foreach ( $slots as $time => $label ) {
			echo '<option value="' . esc_attr( (string) $time ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select><small>' . esc_html__( 'Your time is confirmed only after successful submission and calendar confirmation.', 'mrn-forms' ) . '</small>';
	}

	/**
	 * Use validated contact values. Ignore hidden fields and untrusted times.
	 *
	 * @param array     $fields Public definitions.
	 * @param array     $raw Submitted data.
	 * @param array     $result Validation result.
	 * @param Validator $validator Visibility checks.
	 */
	public static function validate( array $fields, array $raw, array &$result, Validator $validator ): array {
		foreach ( $fields as $field ) {
			if ( 'calendar' !== $field['type'] || empty( $field['schedule'] ) || ! $validator->is_visible( $field, $raw ) ) {
				continue;
			}
			$key   = $field['key'];
			$value = $raw[ $key ] ?? '';
			if ( '' === $value && empty( $field['required'] ) ) {
				continue;
			}
			$profile = self::profiles()[ $field['schedule'] ] ?? array();
			$time    = is_scalar( $value ) ? (int) $value : 0;
			if ( empty( $profile['active'] ) || ! isset( self::slots( $profile, time(), array() )[ $time ] ) ) {
				$result['errors'][ $key ] = __( 'Choose an available appointment time.', 'mrn-forms' );
				return array();
			}
			$values = $result['values'];
			$email  = $values[ $field['guestEmail'] ] ?? '';
			if ( ! is_string( $email ) || ! is_email( $email ) ) {
				$result['errors'][ $field['guestEmail'] ] = __( 'Enter a valid guest email.', 'mrn-forms' );
			}
			if ( ! empty( $field['guestPhone'] ) && empty( $values[ $field['guestPhone'] ] ) ) {
				$result['errors'][ $field['guestPhone'] ] = __( 'Enter a phone number for the appointment.', 'mrn-forms' );
			}
			$name = $values[ $field['guestName'] ?? '' ] ?? '';
			return array(
				'profile' => $field['schedule'],
				'time'    => $time,
				'label'   => wp_date( 'D, M j, Y g:i A T', $time, new \DateTimeZone( $profile['zone'] ) ),
				'guest'   => array(
					'email'       => $email,
					'displayName' => is_string( $name ) ? sanitize_text_field( $name ) : '',
				),
			);
		}
		return array();
	}

	/**
	 * Hold a calendar-wide lock through the final free/busy check and write.
	 *
	 * @param int    $id Saved entry.
	 * @param array  $record Requested booking.
	 * @param string $method POST, PATCH or DELETE.
	 */
	public static function commit( int $id, array $record, string $method = 'POST' ): bool {
		global $wpdb;
		$profile = self::profiles()[ $record['profile'] ] ?? array();
		if ( ! $id || empty( $profile['refresh'] ) || ( 'DELETE' !== $method && empty( $profile['active'] ) ) ) {
			return false;
		}
		$guest = $record['guest'] ?? array();
		unset( $record['guest'] );
		$calendar = hash( 'sha256', 'primary' === $profile['calendar'] ? strtolower( $profile['email'] ) : $profile['calendar'] );
		if ( 'POST' === $method ) {
			$record['calendar'] = $calendar;
			$record['event']    = 'ab' . hash( 'sha256', home_url() . '|' . $id . '|' . wp_generate_uuid4() );
			$record['status']   = 'pending';
			if ( ! self::save( $id, $record ) ) {
				return false;
			}
		} elseif ( ( $record['calendar'] ?? '' ) !== $calendar || empty( $record['etag'] ) ) {
			return false;
		}
		$lock = 'mrnf_' . substr( $calendar, 0, 48 );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Advisory locks cannot be cached.
		if ( 1 !== (int) $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 3)', $lock ) ) ) {
			return false;
		}
		try {
			$time = $record['time'];
			if ( 'DELETE' !== $method ) {
				if ( ! isset( self::slots( $profile, time(), array() )[ $time ] ) ) {
					return false;
				}
				$busy = Appointment_API::busy( $profile, $time - 60 * $profile['gap'], $time + 60 * ( $profile['duration'] + $profile['gap'] ) );
				if ( array() !== $busy ) {
					return false;
				}
			}
			$event    = Appointment_API::event( $profile, $record, $method, $guest );
			$expected = 'DELETE' === $method ? 'cancelled' : 'confirmed';
			if ( ( $event['status'] ?? '' ) !== $expected ) {
				return false;
			}
			$record['status'] = $expected;
			$record['etag']   = $event['etag'] ?? '';
			$record['label']  = wp_date( 'D, M j, Y g:i A T', $time, new \DateTimeZone( $profile['zone'] ) );
			delete_transient( 'mrnf_slots_' . md5( wp_json_encode( $profile ) ) );
			if ( ! self::save( $id, $record ) ) {
				return false;
			}
		} finally {
	 // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Release the same connection lock.
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
		if ( ! empty( $profile['notify'] ) ) {
			wp_mail(
				$profile['email'],
				strtr(
					$profile['notify'],
					array(
						'{status}'   => $expected,
						'{time}'     => $record['label'],
						'{entry_id}' => (string) $id,
					)
				),
				__( 'Appointment time', 'mrn-forms' ) . ': ' . $record['label'] . "\n"
				. __( 'Google Calendar status', 'mrn-forms' ) . ': ' . ( 'confirmed' === $expected ? __( 'Confirmed', 'mrn-forms' ) : __( 'Cancelled', 'mrn-forms' ) )
				. "\n\n" . admin_url( 'admin.php?page=mrn-form-entries&entry_id=' . $id )
			);
		}
		return true;
	}

	/**
	 * Persist state without exposing event identifiers to public forms.
	 *
	 * @param int   $id Entry ID.
	 * @param array $data State.
	 */
	private static function save( int $id, array $data ): bool {
		global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Plugin-owned entry table.
		return false !== $wpdb->update( Database::table( 'entries' ), array( 'appointment_json' => Database::encode( $data ) ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
	}
}
