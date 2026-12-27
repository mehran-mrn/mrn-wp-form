<?php
/**
 * Deliver independent customer and manager notifications.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** File requests are tied to stored submissions. */
final class Dropbox_Delivery {
	/**
	 * Use the existing email layout and delivery log.
	 *
	 * @param Template_Engine  $templates Email renderer.
	 * @param Entry_Repository $entries Entry storage.
	 */
	public function __construct( private Template_Engine $templates, private Entry_Repository $entries ) {}

	/**
	 * Send an HTML message to exactly one validated address.
	 *
	 * @param int    $form Form or identifier.
	 * @param int    $entry Entry ID.
	 * @param string $address Validated recipient.
	 * @param string $subject Subject line.
	 * @param string $body Message HTML.
	 * @param string $route Notification routing key.
	 */
	private function mail( int $form, int $entry, string $address, string $subject, string $body, string $route ): bool {
		if ( ! is_email( $address ) ) {
			return false;
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$from    = Settings::get( 'from_email', get_option( 'admin_email' ) );
		if ( is_email( $from ) ) {
			$headers[] = 'From: ' . sanitize_text_field( Settings::get( 'from_name', get_bloginfo( 'name' ) ) ) . ' <' . $from . '>';
		}
		list( $sent, $error ) = Notification_Service::deliver( array( $address ), $subject, $this->templates->email_document( $subject, $body ), $headers );
		$this->entries->log_notification( $form, $entry, $address, $sent ? 'sent' : 'failed', $error, $route );
		return $sent;
	}

	/**
	 * Keep the upload URL out of the admin message, form values and response.
	 *
	 * @param array $form Form or identifier.
	 * @param array $values Validated responses.
	 * @param int   $entry Entry ID.
	 * @param array $retry Original delivery row for a targeted retry.
	 * @param array $stored Dropbox metadata for the entry.
	 * @param bool  $customer_only Whether the manager has a separate job.
	 */
	public function send( array $form, array $values, int $entry, array $retry = array(), array $stored = array(), bool $customer_only = false ): array {
		$s         = $form['settings'];
		$customer  = $values[ $s['dropboxEmail'] ] ?? '';
		$reference = self::shared_reference( $stored );
		if ( ! $reference ) {
			$reference = self::new_reference();
		}
		$manual = 'manual' === $s['dropboxMode'];
		$path   = $manual ? $reference : '/' . $s['dropboxFolder'] . '/' . wp_date( 'Y' ) . '/' . $reference;
		$meta   = array(
			'path'   => $path,
			'status' => 'pending',
		);
		$link   = '';
		if ( $retry ) {
			$path      = $stored['path'] ?? '';
			$reference = basename( $path );
			$manual    = $reference === $path;
			if ( ! preg_match( '/^MRN-[A-F0-9]{16}$/D', $reference ) || empty( $s['dropboxEnabled'] ) ) {
				return array();
			}
			if ( 'dropbox_admin' === $retry['channel'] && $retry['recipient'] === $s['dropboxAdmin'] ) {
				$meta = $stored;
				$sent = 'sent' === $stored['status'];
			} elseif ( 'dropbox_user' === $retry['channel'] && $retry['recipient'] === $customer && $manual && 'manual' === $s['dropboxMode'] && Dropbox::valid_link( $s['dropboxLink'] ) && hash_equals( $stored['link_hash'] ?? '', hash( 'sha256', $s['dropboxLink'] ) ) ) {
				$link = $s['dropboxLink'];
				$meta = $stored;
			} else {
				return array();
			}
		} elseif ( is_string( $customer ) && is_email( $customer ) && is_email( $s['dropboxAdmin'] ) && $this->entries->record_dropbox( $entry, $meta ) ) {
			if ( $manual ) {
				$link = Dropbox::valid_link( $s['dropboxLink'] ) ? $s['dropboxLink'] : '';
			} else {
				$link = Dropbox::request( $s['dropboxAccount'], $path, $reference, (int) $s['dropboxDays'] );
			}
		}

		$sent = $sent ?? false;
		if ( $link ) {
			$subject = __( 'Submission received', 'mrn-forms' ) . ' — ' . $reference;
			$body    = '<p dir="auto">' . nl2br( esc_html( $s['dropboxCustomerMsg'] ) ) . '</p><p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Upload documents to Dropbox', 'mrn-forms' ) . '</a></p>';
			if ( $manual ) {
				$meta['link_hash'] = hash( 'sha256', $link );
				$body             .= self::filename_block( $reference, true );
			}
			$sent = $this->mail( $form['id'], $entry, $customer, $subject, $body, 'dropbox_user' );
		}
		if ( ! $retry || $link ) {
			$meta['status'] = $sent ? 'sent' : ( $link ? 'mail_failed' : 'request_failed' );
			$this->entries->record_dropbox( $entry, $meta );
			if ( $retry || $customer_only ) {
				return array( array( 'sent' => $sent ) );
			}
		}
		$detail  = admin_url( 'admin.php?page=mrn-form-entries&entry_id=' . $entry );
		$subject = ( $sent ? __( 'New form submission', 'mrn-forms' ) : __( 'Upload invitation needs attention', 'mrn-forms' ) ) . ' — ' . $reference;
		$body    = '<p dir="auto">' . nl2br( esc_html( $s['dropboxAdminMsg'] ) ) . '</p><p>' . esc_html( self::status( $meta['status'] ) ) . '</p>';
		if ( $manual ) {
			$body .= self::filename_block( $reference );
		} else {
			$body .= '<p dir="ltr">' . esc_html( $path ) . '</p>';
		}
		$body   .= '<p><a href="' . esc_url( $detail ) . '">' . esc_html__( 'View entry', 'mrn-forms' ) . '</a></p>';
		$body   .= '<p><a href="https://www.dropbox.com/requests">' . esc_html__( 'Open Dropbox file requests', 'mrn-forms' ) . '</a></p>';
		$manager = $this->mail( $form['id'], $entry, $s['dropboxAdmin'], $subject, $body, 'dropbox_admin' );
		return array(
			array(
				'id'      => 'dropbox_customer',
				'sent'    => $sent,
				'message' => self::status( $meta['status'] ),
			),
			array(
				'id'      => 'dropbox_manager',
				'sent'    => $manager,
				'message' => $manager ? '' : __( 'Email delivery failed.', 'mrn-forms' ),
			),
		);
	}

	/**
	 * Distinguish handoff to the mailer from an actual document upload.
	 *
	 * @param string $status Invitation state.
	 */
	public static function status( string $status ): string {
		return match ( $status ) {
			'reserved' => __( 'Upload invitation queued.', 'mrn-forms' ),
			'sent'        => __( 'Upload invitation sent. Check Dropbox for files.', 'mrn-forms' ),
			'mail_failed' => __( 'The invitation email failed. Check Dropbox before resending.', 'mrn-forms' ),
			'pending'     => __( 'Invitation pending.', 'mrn-forms' ),
			default       => __( 'No invitation sent. Check your Dropbox connection, plan and file requests.', 'mrn-forms' ),
		};
	}

	/**
	 * Generate a private file matching code.
	 */
	public static function new_reference(): string {
		return 'MRN-' . strtoupper( bin2hex( random_bytes( 8 ) ) );
	}

	/**
	 * Extract a shared request code from entry metadata.
	 *
	 * @param array $meta Stored Dropbox metadata.
	 */
	public static function shared_reference( array $meta ): string {
		$path = (string) ( $meta['path'] ?? '' );
		return preg_match( '/^MRN-[A-F0-9]{16}$/D', $path ) ? $path : '';
	}

	/**
	 * Format the filename instructions and example.
	 *
	 * @param string $reference Filename prefix.
	 * @param bool   $customer Whether to show customer instructions.
	 */
	public static function filename_block( string $reference, bool $customer = false ): string {
		$label = $customer ? __( 'Start each filename with this code before uploading.', 'mrn-forms' )
			: __( 'Dropbox filename prefix for this request', 'mrn-forms' );
		return '<div style="margin:16px 0;padding:14px;background:#f1f5f9;border-radius:8px">'
			. esc_html( $label ) . '<p dir="ltr" style="font:700 16px monospace;overflow-wrap:anywhere">' . esc_html( $reference ) . '</p>'
			. esc_html__( 'Example filename', 'mrn-forms' ) . '<br><code dir="ltr" style="overflow-wrap:anywhere">'
			. esc_html( $reference . '_Invoice.pdf' ) . '</code></div>';
	}
}
