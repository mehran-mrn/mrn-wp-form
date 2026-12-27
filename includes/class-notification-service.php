<?php
/**
 * Email notification delivery.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/**
 * Deliver enabled email notifications and record their outcomes.
 */
final class Notification_Service {
	/**
	 * Create the delivery service.
	 *
	 * @param Template_Engine  $templates Merge-tag and email renderer.
	 * @param Entry_Repository $entries Delivery log storage.
	 */
	public function __construct(
		private Template_Engine $templates,
		private Entry_Repository $entries
	) {}

	/**
	 * Deliver all enabled notifications.
	 *
	 * @param array<string, mixed> $form Form.
	 * @param array<string, mixed> $values Values.
	 * @param int                  $entry_id Entry ID or zero.
	 * @param array                $retry Original delivery row for a targeted retry.
	 * @return array<int, array<string, mixed>>
	 */
	public function send( array $form, array $values, int $entry_id, array $retry = array() ): array {
		$results = array();
		if ( ! $retry && $entry_id && ! empty( $form['settings']['dropboxEnabled'] ) ) {
			$results = ( new Dropbox_Delivery( $this->templates, $this->entries ) )->send( $form, $values, $entry_id );
		}
		if ( empty( $form['settings']['emailNotifications'] ) ) {
			return $results;
		}
		foreach ( $form['notifications'] as $notification ) {
			$route = self::route( $notification );
			if ( $retry && $retry['channel'] !== $route ) {
				continue;
			}
			if ( empty( $notification['enabled'] ) || ! self::condition_matches( (array) ( $notification['condition'] ?? array() ), $values ) ) {
				continue;
			}
			$to      = $this->templates->render( $notification['to'], $form, $values, $entry_id, false );
			$subject = $this->templates->render( $notification['subject'], $form, $values, $entry_id, false );
			$body    = $this->templates->render( $notification['body'], $form, $values, $entry_id, true );
			$reply   = $this->templates->render( $notification['replyTo'], $form, $values, $entry_id, false );
			if ( ! preg_match( '/[^\s,;،؛]/u', $to ) ) {
				continue;
			}
			$emails = self::addresses( $to );
			if ( $retry ) {
				if ( ! in_array( $retry['recipient'], $emails, true ) ) {
					return array();
				}
				$emails = array( $retry['recipient'] );
			}
			if ( ! $emails ) {
				$this->entries->log_notification( (int) $form['id'], $entry_id, '', 'failed', __( 'The recipient is invalid.', 'mrn-forms' ), $route );
				$results[] = array(
					'id'      => $notification['id'],
					'sent'    => false,
					'message' => __( 'The recipient is invalid.', 'mrn-forms' ),
				);
				continue;
			}
			$headers = array( 'Content-Type: text/html; charset=UTF-8' );
			if ( is_email( $reply ) ) {
				$headers[] = 'Reply-To: ' . sanitize_email( $reply );
			}
			$from_email = Settings::get( 'from_email', get_option( 'admin_email' ) );
			$from_name  = Settings::get( 'from_name', get_bloginfo( 'name' ) );
			if ( is_email( $from_email ) ) {
				$headers[] = 'From: ' . sanitize_text_field( $from_name ) . ' <' . sanitize_email( $from_email ) . '>';
			}

			if ( $entry_id && ! empty( $form['settings']['dropboxEnabled'] ) && str_starts_with( $route, 'mail' ) ) {
				$entry     = $this->entries->find( $entry_id );
				$reference = Dropbox_Delivery::shared_reference( Database::decode( $entry['dropbox_json'] ?? '' ) );
				if ( $reference ) {
					$body .= Dropbox_Delivery::filename_block( $reference );
				}
			}
			$document = $this->templates->email_document( $subject, $body );
			$all_sent = true;
			foreach ( $emails as $email ) {
				list( $sent, $error ) = self::deliver( array( $email ), $subject, $document, $headers );
				$all_sent             = $all_sent && $sent;
				$this->entries->log_notification( (int) $form['id'], $entry_id, $email, $sent ? 'sent' : 'failed', $error, $route );
			}
			$sent      = $all_sent;
			$results[] = array(
				'id'      => $notification['id'],
				'sent'    => $sent,
				'message' => $sent ? '' : __( 'Email delivery failed.', 'mrn-forms' ),
			);
			do_action( 'mrnf_after_notification', $notification, $sent, $form, $values, $entry_id );
			if ( $retry ) {
				break;
			}
		}
		return (array) apply_filters( 'mrnf_notification_results', $results, $form, $values, $entry_id );
	}

	/**
	 * Resolve distinct valid recipient addresses.
	 *
	 * @param string $to Recipient addresses.
	 */
	public static function addresses( string $to ): array {
		$emails = array();
		foreach ( (array) preg_split( '/[\s,;،؛]+/u', $to, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			if ( is_email( $part ) ) {
				$emails[ strtolower( $part ) ] ??= $part;
			}
		}
		return array_values( $emails );
	}

	/**
	 * Stable routing key fits the existing 20-character channel column.
	 *
	 * @param array $notification Notification definition.
	 */
	public static function route( array $notification ): string {
		$prefix = str_contains( $notification['to'], '{field:' ) ? 'user' : 'mail';
		return $prefix . substr( hash( 'sha256', $notification['id'] ), 0, 16 );
	}

	/**
	 * Capture only the error message, never mail arguments or body.
	 *
	 * @param array  $to Recipient addresses.
	 * @param string $subject Email subject.
	 * @param string $body Message HTML.
	 * @param array  $headers Mail headers.
	 */
	public static function deliver( array $to, string $subject, string $body, array $headers ): array {
		$error   = '';
		$capture = static function ( $failure ) use ( &$error ) {
			$error = wp_html_excerpt( wp_strip_all_tags( $failure->get_error_message() ), 480 );
		};
		add_action( 'wp_mail_failed', $capture );
		try {
			$sent = wp_mail( $to, $subject, $body, $headers );
		} finally {
			remove_action( 'wp_mail_failed', $capture );
		}
		return array( $sent, $sent ? '' : ( $error ? $error : __( 'Email delivery failed.', 'mrn-forms' ) ) );
	}

	/**
	 * Evaluate optional notification routing.
	 *
	 * @param array<string, mixed> $condition Routing condition.
	 * @param array<string, mixed> $values Submitted values.
	 * @return bool
	 */
	public static function condition_matches( array $condition, array $values ): bool {
		if ( empty( $condition['enabled'] ) || empty( $condition['field'] ) ) {
			return true;
		}
		$actual = $values[ $condition['field'] ] ?? '';
		$actual = is_array( $actual ) ? implode( ',', $actual ) : (string) $actual;
		$target = (string) ( $condition['value'] ?? '' );
		return match ( $condition['operator'] ?? 'equals' ) {
			'not_equals' => $actual !== $target,
			'contains'   => str_contains( $actual, $target ),
			'not_empty'  => '' !== trim( $actual ),
			'empty'      => '' === trim( $actual ),
			default      => $actual === $target,
		};
	}
}
