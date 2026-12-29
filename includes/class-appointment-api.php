<?php
/**
 * Google OAuth and Calendar transport.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** Only contact fixed Google endpoints. */
final class Appointment_API {
	const BASE   = 'https://www.googleapis.com/calendar/v3/';
	const SCOPES = 'openid email https://www.googleapis.com/auth/calendar.freebusy https://www.googleapis.com/auth/calendar.events.owned';

	/** OAuth callback for the web application. */
	public static function callback(): string {
		return admin_url( 'admin-post.php?action=mrnf_calendar_auth' );
	}

	/**
	 * Protect tokens at rest with the site's secure auth salt.
	 *
	 * @param string $value Secret or ciphertext.
	 * @param bool   $read Decrypt.
	 */
	public static function secret( string $value, bool $read = false ): string {
		if ( ! $value || ! function_exists( 'openssl_encrypt' ) ) {
			return '';
		}
		$key = hash( 'sha256', wp_salt( 'secure_auth' ), true );
		if ( $read ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decode authenticated ciphertext.
			$raw = base64_decode( $value, true );
			if ( ! $raw || strlen( $raw ) < 29 ) {
				return '';
			}
			return (string) openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		}
		$iv   = random_bytes( 12 );
		$data = openssl_encrypt( $value, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Store binary ciphertext as text.
		return $data ? base64_encode( $iv . $tag . $data ) : '';
	}

	/**
	 * Discard Google errors and sensitive response bodies.
	 *
	 * @param string $url Endpoint.
	 * @param array  $args Request.
	 */
	private static function request( string $url, array $args ): array {
		$result = wp_remote_request(
			$url,
			$args + array(
				'timeout'     => 8,
				'redirection' => 0,
			)
		);
		if ( is_wp_error( $result ) ) {
			return array();
		}
		$code = wp_remote_retrieve_response_code( $result );
		if ( 204 === $code ) {
			return array( 'status' => 'cancelled' );
		}
		if ( 200 !== $code ) {
			return array();
		}
		return (array) json_decode( wp_remote_retrieve_body( $result ), true );
	}

	/**
	 * Request tokens.
	 *
	 * @param array $profile Calendar configuration.
	 * @param array $body Grant.
	 */
	public static function exchange( array $profile, array $body ): array {
		return self::request(
			'https://oauth2.googleapis.com/token',
			array(
				'method' => 'POST',
				'body'   => $body + array(
					'client_id'     => $profile['client'],
					'client_secret' => self::secret( $profile['secret'], true ),
				),
			)
		);
	}

	/**
	 * Refresh server credentials once per request.
	 *
	 * @param array $profile Calendar configuration.
	 */
	private static function token( array $profile ): string {
		static $tokens = array();
		if ( empty( $profile['refresh'] ) ) {
			return '';
		}
		$key = $profile['refresh'];
		if ( ! isset( $tokens[ $key ] ) ) {
			$response       = self::exchange(
				$profile,
				array(
					'grant_type'    => 'refresh_token',
					'refresh_token' => self::secret( $key, true ),
				)
			);
			$tokens[ $key ] = $response['access_token'] ?? '';
		}
		return $tokens[ $key ];
	}

	/**
	 * Check the selected Google identity.
	 *
	 * @param string $token OAuth access token.
	 */
	public static function identity( string $token ): string {
		$user = self::request( 'https://openidconnect.googleapis.com/v1/userinfo', array( 'headers' => array( 'Authorization' => 'Bearer ' . $token ) ) );
		return ! empty( $user['email_verified'] ) ? ( $user['email'] ?? '' ) : '';
	}

	/**
	 * Call Calendar with optional optimistic concurrency.
	 *
	 * @param array  $profile Calendar configuration.
	 * @param string $path Resource.
	 * @param string $method Verb.
	 * @param array  $body Payload.
	 * @param string $etag Event revision.
	 */
	private static function api( array $profile, string $path, string $method, array $body = array(), string $etag = '' ): array {
		$token = self::token( $profile );
		if ( ! $token ) {
			return array();
		}
		$args = array(
			'method'  => $method,
			'headers' => array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			),
		);
		if ( $etag ) {
			$args['headers']['If-Match'] = $etag;
		}
		if ( $body ) {
			$args['body'] = wp_json_encode( $body );
		}
		return self::request( self::BASE . $path, $args );
	}

	/**
	 * Null means unknown availability and must never be treated as free.
	 *
	 * @param array $profile Calendar configuration.
	 * @param int   $from Start.
	 * @param int   $until End.
	 */
	public static function busy( array $profile, int $from, int $until ): ?array {
		$id       = $profile['calendar'];
		$response = self::api(
			$profile,
			'freeBusy',
			'POST',
			array(
				'timeMin' => gmdate( 'c', $from ),
				'timeMax' => gmdate( 'c', $until ),
				'items'   => array( array( 'id' => $id ) ),
			)
		);
		$data     = $response['calendars'][ $id ] ?? array();
		if ( ! empty( $data['errors'] ) || ! is_array( $data['busy'] ?? null ) ) {
			return null;
		}
		$ranges = array();
		foreach ( $data['busy'] as $range ) {
			$start = strtotime( $range['start'] ?? '' );
			$end   = strtotime( $range['end'] ?? '' );
			if ( ! $start || $end <= $start ) {
				return null;
			}
			$ranges[] = array( $start, $end );
		}
		return $ranges;
	}

	/**
	 * Create, move or cancel a private event.
	 *
	 * @param array  $profile Calendar configuration.
	 * @param array  $record Booking.
	 * @param string $method HTTP verb.
	 * @param array  $guest Validated attendee.
	 */
	public static function event( array $profile, array $record, string $method, array $guest = array() ): array {
		$url  = 'calendars/' . rawurlencode( $profile['calendar'] ) . '/events';
		$body = array();
		if ( 'POST' === $method ) {
			$body = array(
				'id'                    => $record['event'],
				'summary'               => $profile['title'],
				'visibility'            => 'private',
				'guestsCanInviteOthers' => false,
				'attendees'             => array( $guest ),
			);
		} else {
			$url .= '/' . rawurlencode( $record['event'] );
		}
		if ( 'DELETE' !== $method ) {
			$body['start'] = array( 'dateTime' => gmdate( 'c', $record['time'] ) );
			$body['end']   = array( 'dateTime' => gmdate( 'c', $record['time'] + 60 * $profile['duration'] ) );
		}
		return self::api( $profile, $url . '?sendUpdates=all', $method, $body, $record['etag'] ?? '' );
	}
}
