<?php
/**
 * Dropbox authorization and file requests.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** A site-owned Dropbox connection using OAuth code flow with PKCE. */
final class Dropbox {
	private const OPTION = 'mrnf_dropbox';
	private const TOKEN  = 'https://api.dropboxapi.com/oauth2/token';

	/** Opaque account binding prevents silent rerouting on reconnect. */
	public static function account(): string {
		return get_option( self::OPTION, array() )['account'] ?? '';
	}

	/** Derive a site-specific key for authenticated credential storage. */
	private static function secret(): string {
		return hash_hmac( 'sha256', 'mrnf-dropbox|' . get_current_blog_id() . '|' . home_url(), wp_salt( 'auth' ), true );
	}

	/** Require TLS and authenticated encryption. */
	public static function available(): bool {
		return is_ssl() && function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true );
	}

	/**
	 * Send only to fixed Dropbox endpoints. Never surface OAuth responses in errors.
	 *
	 * @param string $url Fixed endpoint.
	 * @param array  $data Request arguments.
	 * @param string $token Short-lived bearer credential.
	 */
	private static function post( string $url, array $data, string $token = '' ): array {
		$args = array(
			'redirection' => 0,
			'timeout'     => 10,
			'body'        => $data,
		);
		if ( $token ) {
			$args['headers'] = array(
				'Authorization' => 'Bearer ' . $token,
				'Content-Type'  => 'application/json',
			);
			$args['body']    = $data ? wp_json_encode( $data ) : 'null';
		}
		$response = wp_remote_post( $url, $args );
		if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return array();
		}
		$json = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $json ) ? $json : array();
	}

	/**
	 * Store only the encrypted refresh credential.
	 *
	 * @param array  $pending Session challenge.
	 * @param string $code Authorization code.
	 */
	private static function connect( array $pending, string $code ): bool {
		$result = self::post(
			self::TOKEN,
			array(
				'grant_type'    => 'authorization_code',
				'code'          => $code,
				'client_id'     => $pending['key'],
				'code_verifier' => $pending['verifier'],
			)
		);
		if ( empty( $result['refresh_token'] ) || empty( $result['account_id'] ) || ! in_array( 'file_requests.write', explode( ' ', $result['scope'] ?? '' ), true ) ) {
			return false;
		}
		$iv      = random_bytes( 12 );
		$account = hash( 'sha256', $result['account_id'] );
		$cipher  = openssl_encrypt( $result['refresh_token'], 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, $iv, $tag, $pending['key'] . $account );
		return false !== $cipher && update_option(
			self::OPTION,
			array(
				'key'     => $pending['key'],
				'account' => $account,
				'token'   => base64_encode( $iv . $tag . $cipher ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Encode binary ciphertext.
			),
			false
		);
	}

	/** Short-lived access token kept only in request memory. */
	private static function access(): string {
		$data = get_option( self::OPTION, array() );
		$blob = base64_decode( $data['token'] ?? '', true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Decode binary ciphertext.
		if ( ! self::available() || ! $blob || strlen( $blob ) <= 28 ) {
			return '';
		}
		$refresh = openssl_decrypt( substr( $blob, 28 ), 'aes-256-gcm', self::secret(), OPENSSL_RAW_DATA, substr( $blob, 0, 12 ), substr( $blob, 12, 16 ), $data['key'] . $data['account'] );
		if ( ! $refresh ) {
			return '';
		}
		return self::post(
			self::TOKEN,
			array(
				'grant_type'    => 'refresh_token',
				'client_id'     => $data['key'],
				'refresh_token' => $refresh,
			)
		)['access_token'] ?? '';
	}

	/** Bind the short-lived challenge to the current admin session. */
	private static function transient(): string {
		return 'mrnf_dbx_' . hash( 'sha256', wp_get_session_token() );
	}

	/** Start, finish, test or remove a connection. */
	public static function handle(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'mrn-forms' ) );
		}
		check_admin_referer( 'mrnf_dropbox' );
		$action  = sanitize_key( $_POST['operation'] ?? '' );
		$status  = 'failed';
		$pending = get_transient( self::transient() );
		delete_transient( self::transient() );
		if ( 'disconnect' === $action ) {
			$token = self::access();
			if ( $token ) {
				self::post( 'https://api.dropboxapi.com/2/auth/token/revoke', array(), $token );
			}
			delete_option( self::OPTION );
			$status = 'removed';
		} elseif ( self::available() ) {
			if ( 'start' === $action && ! self::account() ) {
				$key = sanitize_text_field( wp_unslash( $_POST['app_key'] ?? '' ) );
				if ( preg_match( '/^[a-zA-Z0-9_-]{6,80}$/D', $key ) ) {
					set_transient(
						self::transient(),
						array(
							'key'      => $key,
							'verifier' => bin2hex( random_bytes( 32 ) ),
						),
						10 * MINUTE_IN_SECONDS
					);
					$status = 'pending';
				}
			} elseif ( 'finish' === $action && $pending && ! self::account() ) {
				$code   = sanitize_text_field( wp_unslash( $_POST['authorization_code'] ?? '' ) );
				$status = $code && self::connect( $pending, $code ) ? 'connected' : 'failed';
			} elseif ( 'test' === $action && self::access() ) {
				$status = 'valid';
			} elseif ( 'cancel' === $action ) {
				$status = '';
			}
		}
		wp_safe_redirect( add_query_arg( 'dbx', $status, admin_url( 'admin.php?page=mrn-form-settings' ) ) . '#mrnf-dropbox' );
		exit;
	}

	/** The copy-code flow supports arbitrary WordPress domains without a relay. */
	public static function authorize_url(): string {
		$pending = get_transient( self::transient() );
		if ( ! $pending ) {
			return '';
		}
		return add_query_arg(
			array(
				'client_id'             => $pending['key'],
				'response_type'         => 'code',
				'token_access_type'     => 'offline',
				'scope'                 => 'file_requests.write',
				'code_challenge_method' => 'S256',
				'code_challenge'        => rtrim( strtr( base64_encode( hash( 'sha256', $pending['verifier'], true ) ), '+/', '-_' ), '=' ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- PKCE base64url.
			),
			'https://www.dropbox.com/oauth2/authorize'
		);
	}

	/**
	 * Only allow Dropbox File Request destinations.
	 *
	 * @param string $url Request URL.
	 */
	public static function valid_link( string $url ): bool {
		return (bool) preg_match( '~^https://(?:www\.)?dropbox\.com/request/[A-Za-z0-9_-]+/?$~D', $url );
	}

	/**
	 * Create a dedicated upload-only request. No shared folder links.
	 *
	 * @param string $account Account fingerprint.
	 * @param string $path App-relative folder.
	 * @param string $reference Opaque reference.
	 * @param int    $days Optional deadline.
	 */
	public static function request( string $account, string $path, string $reference, int $days ): string {
		if ( ! $account || self::account() !== $account ) {
			return '';
		}
		$token = self::access();
		if ( ! $token ) {
			return '';
		}
		$data = array(
			'title'       => $reference,
			'destination' => $path,
			'open'        => true,
		);
		if ( $days ) {
			$data['deadline'] = array( 'deadline' => gmdate( 'Y-m-d\TH:i:s\Z', time() + $days * DAY_IN_SECONDS ) );
		}
		$result = self::post( 'https://api.dropboxapi.com/2/file_requests/create', $data, $token );
		$url    = $result['url'] ?? '';
		return ! empty( $result['id'] ) && ! empty( $result['is_open'] ) && self::valid_link( $url ) ? $url : '';
	}
}
