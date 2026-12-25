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
	 */
	private function mail( int $form, int $entry, string $address, string $subject, string $body ): bool {
		if ( ! is_email( $address ) ) {
			return false;
		}
		$headers = array( 'Content-Type: text/html; charset=UTF-8' );
		$from    = Settings::get( 'from_email', get_option( 'admin_email' ) );
		if ( is_email( $from ) ) {
			$headers[] = 'From: ' . sanitize_text_field( Settings::get( 'from_name', get_bloginfo( 'name' ) ) ) . ' <' . $from . '>';
		}
		$sent = wp_mail( array( $address ), $subject, $this->templates->email_document( $subject, $body ), $headers );
		$this->entries->log_notification( $form, $entry, $address, $sent ? 'sent' : 'failed', $sent ? '' : __( 'Email delivery failed.', 'mrn-forms' ) );
		return $sent;
	}

	/**
	 * Keep the upload URL out of the admin message, form values and response.
	 *
	 * @param array $form Form or identifier.
	 * @param array $values Validated responses.
	 * @param int   $entry Entry ID.
	 */
	public function send( array $form, array $values, int $entry ): array {
		$s         = $form['settings'];
		$customer  = $values[ $s['dropboxEmail'] ] ?? '';
		$reference = 'MRN-' . strtoupper( bin2hex( random_bytes( 8 ) ) );
		$manual    = 'manual' === $s['dropboxMode'];
		$path      = $manual ? $reference : '/' . $s['dropboxFolder'] . '/' . wp_date( 'Y' ) . '/' . $reference;
		$meta      = array(
			'path'   => $path,
			'status' => 'pending',
		);
		$link      = '';
		if ( is_string( $customer ) && is_email( $customer ) && is_email( $s['dropboxAdmin'] ) && $this->entries->record_dropbox( $entry, $meta ) ) {
			if ( $manual ) {
				$link = Dropbox::valid_link( $s['dropboxLink'] ) ? $s['dropboxLink'] : '';
			} else {
				$link = Dropbox::request( $s['dropboxAccount'], $path, $reference, (int) $s['dropboxDays'] );
			}
		}

		$sent = false;
		if ( $link ) {
			$subject = __( 'Submission received', 'mrn-forms' ) . ' — ' . $reference;
			$body    = '<p dir="auto">' . nl2br( esc_html( $s['dropboxCustomerMsg'] ) ) . '</p><p><a href="' . esc_url( $link ) . '">' . esc_html__( 'Upload documents to Dropbox', 'mrn-forms' ) . '</a></p>';
			if ( $manual ) {
				$body .= '<p>' . esc_html__( 'Include this reference in each filename before uploading.', 'mrn-forms' ) . ' <b dir="ltr">' . esc_html( $reference ) . '</b></p>';
			}
			$sent = $this->mail( $form['id'], $entry, $customer, $subject, $body );
		}
		$meta['status'] = $sent ? 'sent' : ( $link ? 'mail_failed' : 'request_failed' );
		$this->entries->record_dropbox( $entry, $meta );
		$detail  = admin_url( 'admin.php?page=mrn-form-entries&entry_id=' . $entry );
		$subject = ( $sent ? __( 'New form submission', 'mrn-forms' ) : __( 'Upload invitation needs attention', 'mrn-forms' ) ) . ' — ' . $reference;
		$body    = '<p dir="auto">' . nl2br( esc_html( $s['dropboxAdminMsg'] ) ) . '</p><p>' . esc_html( self::status( $meta['status'] ) ) . '</p>';
		if ( $manual ) {
			$body .= '<p>' . esc_html__( 'Shared request. Match files manually using the reference in their names.', 'mrn-forms' ) . '</p>';
		}
		$body   .= '<p dir="ltr">' . esc_html( $path ) . '</p><p><a href="' . esc_url( $detail ) . '">' . esc_html__( 'View entry', 'mrn-forms' ) . '</a></p>';
		$body   .= '<p><a href="https://www.dropbox.com/requests">' . esc_html__( 'Open Dropbox file requests', 'mrn-forms' ) . '</a></p>';
		$manager = $this->mail( $form['id'], $entry, $s['dropboxAdmin'], $subject, $body );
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
			'sent'        => __( 'Upload invitation sent. Check Dropbox for files.', 'mrn-forms' ),
			'mail_failed' => __( 'The invitation email failed. Check Dropbox before resending.', 'mrn-forms' ),
			'pending'     => __( 'Invitation pending.', 'mrn-forms' ),
			default       => __( 'No invitation sent. Check your Dropbox connection, plan and file requests.', 'mrn-forms' ),
		};
	}
}
