<?php
/**
 * Durable per-recipient notification jobs for stored entries.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/**
 * Manage stored notification attempts.
 */
final class Notification_Queue {
	/**
	 * Whether a worker wakeup is already scheduled.
	 *
	 * @var bool
	 */
	private static bool $requested = false;

	/**
	 * Register the queue runner and fallback schedule.
	 */
	public static function register(): void {
		add_filter(
			'cron_schedules', // phpcs:ignore WordPress.WP.CronInterval.CronSchedulesInterval -- One bounded batch per minute for time-sensitive delivery.
			static function ( $schedules ) {
				$schedules['mrnf_minute'] = array(
					'interval' => 60,
					'display'  => 'MRN Forms',
				);
				return $schedules;
			}
		);
		add_action( 'mrnf_queue_tick', array( self::class, 'run' ) );
		add_action( 'wp_ajax_nopriv_mrnf_worker', array( self::class, 'endpoint' ) );
		add_action( 'wp_ajax_mrnf_worker', array( self::class, 'endpoint' ) );
		if ( ! wp_next_scheduled( 'mrnf_queue_tick' ) ) {
			wp_schedule_event( time() + 60, 'mrnf_minute', 'mrnf_queue_tick' );
		}
	}

	/** Dispatch without cookies or submission data. Cron also scans for missed jobs. */
	private static function wake(): void {
		if ( self::$requested ) {
			return;
		}
		self::$requested = true;
		add_action(
			'shutdown',
			static function () {
				$time = time();
				wp_remote_post(
					admin_url( 'admin-ajax.php' ),
					array(
						'blocking'    => false,
						'timeout'     => 0.1,
						'redirection' => 0,
						'body'        => array(
							'action' => 'mrnf_worker',
							'stamp'  => $time,
							'token'  => wp_hash( 'mrnf_worker:' . $time ),
						),
					)
				);
			}
		);
	}

	/**
	 * Validate a signed loopback request before processing jobs.
	 */
	public static function endpoint(): void {
		$time  = absint( $_POST['stamp'] ?? 0 ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Server loopback signature verified below.
		$token = sanitize_text_field( wp_unslash( $_POST['token'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Server loopback signature verified below.
		if ( abs( time() - $time ) > 90 || ! hash_equals( wp_hash( 'mrnf_worker:' . $time ), $token ) ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		ignore_user_abort( true );
		self::run();
		wp_die();
	}

	/**
	 * Only job IDs, routing information and a definition fingerprint are persisted.
	 *
	 * @param array $form Form definition.
	 * @param array $values Validated field values.
	 * @param int   $entry Stored submission.
	 */
	public static function enqueue( array $form, array $values, int $entry ): array {
		$s    = $form['settings'];
		$jobs = array();
		if ( ! empty( $s['dropboxEnabled'] ) ) {
			// Reserve the shared reference before parallel workers can pick up any notice.
			if ( 'manual' === $s['dropboxMode'] ) {
				global $wpdb;
				$wpdb->update(
					Database::table( 'entries' ),
					array(
						'dropbox_json' => Database::encode(
							array(
								'path'   => Dropbox_Delivery::new_reference(),
								'status' => 'reserved',
							)
						),
					),
					array(
						'id'           => $entry,
						'dropbox_json' => null,
					)
				);
			}
			$jobs[] = array( 'dropbox_user', $values[ $s['dropboxEmail'] ] ?? '', 'dropbox_customer' );
			$jobs[] = array( 'dropbox_admin', $s['dropboxAdmin'], 'dropbox_admin' );
		}
		if ( ! empty( $s['emailNotifications'] ) ) {
			$templates = new Template_Engine();
			foreach ( $form['notifications'] as $notice ) {
				if ( empty( $notice['enabled'] ) || ! Notification_Service::condition_matches( (array) ( $notice['condition'] ?? array() ), $values ) ) {
					continue;
				}
				$to = $templates->render( $notice['to'], $form, $values, $entry, false );
				if ( ! preg_match( '/[^\s,;،؛]/u', $to ) ) {
					continue;
				}
				$addresses = Notification_Service::addresses( $to );
				foreach ( ( $addresses ? $addresses : array( '' ) ) as $email ) {
					$jobs[] = array( Notification_Service::route( $notice ), $email, $notice['id'] );
				}
			}
		}
		$results = array();
		foreach ( $jobs as list( $route, $address, $id ) ) {
			$address   = is_string( $address ) ? $address : '';
			$ok        = self::insert( $form, $entry, $route, $address, 0 );
			$results[] = array(
				'id'     => $id,
				'sent'   => false,
				'status' => $ok && is_email( $address ) ? 'queued' : 'failed',
			);
		}
		return $results;
	}

	/**
	 * Identify the exact notification configuration.
	 *
	 * @param array  $form Form definition.
	 * @param string $route Notification routing key.
	 */
	private static function fingerprint( array $form, string $route ): string {
		if ( str_starts_with( $route, 'dropbox_' ) ) {
			$config = array_filter( $form['settings'], static fn( $key ) => str_starts_with( $key, 'dropbox' ), ARRAY_FILTER_USE_KEY );
			ksort( $config );
		} else {
			$config = array_values( array_filter( $form['notifications'], static fn( $n ) => Notification_Service::route( $n ) === $route ) );
		}
		return hash( 'sha256', wp_json_encode( $config ) );
	}

	/**
	 * Queue a new attempt for a previous delivery.
	 *
	 * @param array $row Delivery log record.
	 * @param array $form Form definition.
	 */
	public static function manual( array $row, array $form ): bool {
		return self::insert( $form, (int) $row['entry_id'], $row['channel'], $row['recipient'], (int) $row['id'] );
	}

	/**
	 * Persist one job per recipient and parent attempt.
	 *
	 * @param array  $form Form definition.
	 * @param int    $entry Stored submission.
	 * @param string $route Notification routing key.
	 * @param string $email Recipient address.
	 * @param int    $previous_id Previous attempt ID or zero.
	 */
	private static function insert( array $form, int $entry, string $route, string $email, int $previous_id ): bool {
		global $wpdb;
		$table = Database::table( 'notification_logs' );
		$key   = hash( 'sha256', implode( '|', array( $entry, $route, strtolower( $email ), $previous_id ) ) );
		if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE job_key=%s', $table, $key ) ) ) {
			return true;
		}
		$valid = is_email( $email ) && strlen( $email ) <= 190;
		$ok    = $wpdb->insert(
			$table,
			array(
				'form_id'     => $form['id'],
				'entry_id'    => $entry,
				'channel'     => $route,
				'recipient'   => $valid ? $email : '',
				'job_key'     => $key,
				'config_hash' => self::fingerprint( $form, $route ),
				'status'      => $valid ? 'queued' : 'failed',
				'message'     => $valid ? '' : __( 'The recipient is invalid.', 'mrn-forms' ),
				'created_at'  => Database::now(),
				'run_at'      => time(),
			)
		);
		if ( ! $ok ) {
			if ( $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE job_key=%s', $table, $key ) ) ) {
				return true;
			}
			( new Entry_Repository() )->log_notification( $form['id'], $entry, $email, 'failed', __( 'Could not queue notification.', 'mrn-forms' ), $route );
			return false;
		}
		self::wake();
		return true;
	}

	/** An empty inbox can also verify the dispatcher, without sending a test email. */
	public static function health(): void {
		global $wpdb;
		$table = Database::table( 'notification_logs' );
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $table, 'job_key' ) ) ) {
			echo '<p>' . esc_html__( 'Queue storage unavailable. Check the database upgrade.', 'mrn-forms' ) . '</p>';
			return;
		}
		$worker = (int) get_option( 'mrnf_worker_seen', 0 );
		$cron   = (int) get_option( 'mrnf_cron_seen', 0 );
		if ( $worker < time() - 300 ) {
			self::wake();
		}
		echo '<small>' . esc_html( __( 'Background worker', 'mrn-forms' ) . ' · ' . ( $worker ? wp_date( 'Y-m-d H:i:s', $worker ) : '—' ) . ' / WP-Cron · ' . ( $cron ? wp_date( 'Y-m-d H:i:s', $cron ) : '—' ) ) . '</small>';
	}

	/**
	 * Claim and process a bounded batch of due jobs.
	 */
	public static function run(): void {
		global $wpdb;
		$table     = Database::table( 'notification_logs' );
		$start     = microtime( true );
		$heartbeat = wp_doing_cron() ? 'mrnf_cron_seen' : 'mrnf_worker_seen';
		// A crash after SMTP acceptance is ambiguous. Never automatically replay it.
		$wpdb->query(
			$wpdb->prepare(
				"UPDATE %i SET status='failed', message=%s WHERE status='processing' AND run_at < %d",
				$table,
				__( 'Interrupted. Check mail logs before retrying.', 'mrn-forms' ),
				time() - 900
			)
		);
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE status IN ('queued','retrying') AND run_at<=%d ORDER BY run_at,id LIMIT 20",
				$table,
				time()
			),
			ARRAY_A
		);
		if ( $wpdb->last_error ) {
			return;
		}
		update_option( $heartbeat, time(), false );
		foreach ( (array) $rows as $row ) {
			if ( microtime( true ) - $start > 15 ) {
				self::wake();
				return;
			}
			if ( 'dropbox_admin' === $row['channel'] && $wpdb->get_var(
				$wpdb->prepare(
					"SELECT id FROM %i WHERE entry_id=%d AND channel='dropbox_user' AND status IN ('queued','processing','retrying') LIMIT 1",
					$table,
					$row['entry_id']
				)
			) ) {
				$wpdb->update(
					$table,
					array( 'run_at' => time() + 30 ),
					array(
						'id'     => $row['id'],
						'status' => $row['status'],
					)
				);
				continue;
			}
			// Compare-and-set protects against overlapping cron and loopback workers.
			$claimed = $wpdb->query(
				$wpdb->prepare(
					"UPDATE %i SET status='processing', attempts=attempts+1, run_at=%d WHERE id=%d AND status=%s AND attempts=%d AND run_at<=%d",
					$table,
					time(),
					$row['id'],
					$row['status'],
					$row['attempts'],
					time()
				)
			);
			if ( 1 !== $claimed ) {
				continue;
			}
			try {
				self::deliver( $row );
			} catch ( \Throwable $exception ) {
				self::finish( $row, 'failed', __( 'Interrupted. Check mail logs before retrying.', 'mrn-forms' ) );
			}
		}
		if ( count( (array) $rows ) === 20 ) {
			self::wake();
		}
	}

	/**
	 * Send a claimed job after rechecking its routing.
	 *
	 * @param array $row Delivery log record.
	 */
	private static function deliver( array $row ): void {
		$id      = (int) $row['entry_id'];
		$form    = ( new Form_Repository() )->find( (int) $row['form_id'] );
		$entries = new Entry_Repository(
			static function ( $status, $error ) use ( $row, $form ) {
				$automatic = 'dropbox_user' === $row['channel'] && 'manual' !== $form['settings']['dropboxMode'];
				if ( 'failed' === $status && ! $automatic && (int) $row['attempts'] < 2 ) {
					$status = 'retrying';
				}
				self::finish( $row, $status, $error );
			}
		);
		$entry   = $entries->find( $id );
		if ( ! $entry || ! $form || 'spam' === $entry['status'] || 'published' !== $form['status'] ||
			$entry['form_id'] !== (int) $form['id'] || self::fingerprint( $form, $row['channel'] ) !== $row['config_hash'] ) {
			self::finish( $row, 'failed', __( 'Entry unavailable or notification settings changed.', 'mrn-forms' ) );
			return;
		}
		$templates = new Template_Engine( Database::decode( $entry['appointment_json'] ?? '' ) );
		$values    = $entry['values'];
		if ( str_starts_with( $row['channel'], 'dropbox_' ) ) {
			$stored = Database::decode( $entry['dropbox_json'] ?? '' );
			$first  = 'dropbox_user' === $row['channel'] && ( ! $stored || 'reserved' === ( $stored['status'] ?? '' ) ) && ! $row['attempts'];
			if ( $first && ( $values[ $form['settings']['dropboxEmail'] ] ?? '' ) !== $row['recipient'] ) {
				self::finish( $row, 'failed', __( 'The recipient is invalid.', 'mrn-forms' ) );
				return;
			}
			( new Dropbox_Delivery( $templates, $entries ) )->send( $form, $values, $id, $first ? array() : $row, $stored, $first );
		} else {
			( new Notification_Service( $templates, $entries ) )->send( $form, $values, $id, $row );
		}
		// No report means routing or request creation failed. Completed rows are immutable.
		self::finish( $row, 'failed', __( 'Delivery skipped. Check recipient, conditions and Dropbox settings.', 'mrn-forms' ) );
	}

	/**
	 * Record an outcome only for the claimed attempt.
	 *
	 * @param array  $row Delivery log record.
	 * @param string $state Delivery status.
	 * @param string $error Transport error if available.
	 */
	private static function finish( array $row, string $state, string $error ): void {
		global $wpdb;
		$log   = Database::decode( $row['attempt_log'] ?? '' );
		$delay = 0;
		if ( 'retrying' === $state ) {
			$delay = $row['attempts'] ? 300 : 60;
			$log[] = array(
				'time'  => Database::now(),
				'error' => sanitize_text_field( $error ),
			);
		}
		$wpdb->update(
			Database::table( 'notification_logs' ),
			array(
				'status'      => $state,
				'message'     => 'retrying' === $state ? '' : sanitize_text_field( $error ),
				'attempt_log' => Database::encode( $log ),
				'created_at'  => Database::now(),
				'run_at'      => time() + $delay,
			),
			array(
				'id'       => $row['id'],
				'status'   => 'processing',
				'attempts' => 1 + (int) $row['attempts'],
			)
		);
	}
}
