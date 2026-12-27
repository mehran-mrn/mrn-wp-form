<?php
/**
 * Notification history in the admin inbox.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/**
 * Manage stored notification attempts.
 */
final class Notification_History {
	/**
	 * Connect form and entry repositories.
	 *
	 * @param Form_Repository  $forms Form repository.
	 * @param Entry_Repository $entries Entry repository.
	 */
	public function __construct( private Form_Repository $forms, private Entry_Repository $entries ) {}

	/**
	 * Load the page in one query, newest first.
	 *
	 * @param array $ids Entry IDs.
	 */
	public static function rows( array $ids ): array {
		global $wpdb;
		if ( ! $ids ) {
			return array();
		}
		$table   = Database::table( 'notification_logs' );
		$slots   = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$rows    = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE entry_id IN ($slots) ORDER BY id DESC", array_merge( array( $table ), $ids ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Slots contain only generated placeholders.
		$grouped = array();
		foreach ( (array) $rows as $row ) {
			$grouped[ $row['entry_id'] ][] = $row;
		}
		return $grouped;
	}

	/**
	 * Group attempts by notification and mailbox.
	 *
	 * @param array $row Delivery log record.
	 */
	private static function key( array $row ): string {
		// Legacy logs cannot distinguish two notices to one mailbox.
		return 'email' === $row['channel'] ? 'old-' . $row['id'] : $row['channel'] . ':' . strtolower( $row['recipient'] );
	}

	/**
	 * Show the latest outcome per recipient.
	 *
	 * @param array $rows Delivery history.
	 */
	public static function summary( array $rows ): void {
		$latest = array();
		foreach ( $rows as $row ) {
			$latest[ self::key( $row ) ] ??= $row['status'];
		}
		if ( ! $latest ) {
			echo '—';
			return;
		}
		$count = count( $latest );
		$sent  = count( array_keys( $latest, 'sent', true ) );
		$color = $sent === $count ? '#146440' : ( $sent ? '#945500' : '#ac2020' );
		echo '<strong style="color:' . esc_attr( $color ) . '"><bdi>' . esc_html( "$sent/$count" ) . '</bdi> ' . esc_html__( 'Sent', 'mrn-forms' ) . '</strong>';
		foreach ( array( 'processing', 'retrying', 'queued', 'failed' ) as $state ) {
			if ( in_array( $state, $latest, true ) ) {
				echo '<br>';
				self::badge( $state );
			}
		}
	}

	/**
	 * Render an accessible delivery state.
	 *
	 * @param string $state Delivery status.
	 */
	private static function badge( string $state ): void {
		$labels                = array(
			'queued'     => array( '#805600', __( 'Queued', 'mrn-forms' ) ),
			'processing' => array( '#135e96', __( 'Processing', 'mrn-forms' ) ),
			'retrying'   => array( '#994300', __( 'Retrying', 'mrn-forms' ) ),
			'sent'       => array( '#146440', __( 'Sent', 'mrn-forms' ) ),
			'failed'     => array( '#ac2020', __( 'Failed', 'mrn-forms' ) ),
		);
		list( $color, $label ) = $labels[ $state ] ?? $labels['failed'];
		echo '<strong style="color:' . esc_attr( $color ) . '">' . esc_html( $label ) . '</strong>';
	}

	/**
	 * Resolve the configured notification name.
	 *
	 * @param string $route Notification routing key.
	 * @param array  $form Form definition.
	 */
	private static function label( string $route, array $form ): string {
		if ( 'email' === $route ) {
			return __( 'Legacy email', 'mrn-forms' );
		}
		if ( 'dropbox_user' === $route ) {
			return __( 'Dropbox invitation', 'mrn-forms' );
		}
		if ( 'dropbox_admin' === $route ) {
			return __( 'Dropbox manager', 'mrn-forms' );
		}
		foreach ( $form['notifications'] ?? array() as $notice ) {
			if ( Notification_Service::route( $notice ) === $route ) {
				$kind = str_starts_with( $route, 'user' ) ? __( 'Submitter', 'mrn-forms' ) : __( 'Admin', 'mrn-forms' );
				return $kind . ' · ' . $notice['name'];
			}
		}
		return __( 'Email notification', 'mrn-forms' );
	}

	/**
	 * Check whether the current entry permits a retry.
	 *
	 * @param array $row Delivery log record.
	 * @param array $entry Stored submission.
	 * @param array $form Form definition.
	 */
	private static function allowed( array $row, array $entry, array $form ): bool {
		if ( ! in_array( $row['status'], array( 'failed', 'sent' ), true ) || ! is_email( $row['recipient'] ) || 'spam' === $entry['status'] || (int) $row['form_id'] !== $entry['form_id'] ) {
			return false;
		}
		$s = $form['settings'] ?? array();
		if ( str_starts_with( $row['channel'], 'dropbox_' ) ) {
			$meta = Database::decode( $entry['dropbox_json'] ?? '' );
			return ! empty( $s['dropboxEnabled'] ) && ( 'dropbox_admin' === $row['channel'] ? $s['dropboxAdmin'] === $row['recipient'] :
				( ! empty( $meta['link_hash'] ) && 'manual' === $s['dropboxMode'] && hash_equals( $meta['link_hash'], hash( 'sha256', $s['dropboxLink'] ) ) ) );
		}
		$matches = array_filter( $form['notifications'] ?? array(), static fn( $n ) => ! empty( $n['enabled'] ) && Notification_Service::route( $n ) === $row['channel'] );
		return ! empty( $s['emailNotifications'] ) && 1 === count( $matches );
	}

	/**
	 * Look up unique same-second matches only. Neither plugin shares a message ID.
	 *
	 * @param array $rows Delivery history.
	 */
	private static function hub_matches( array $rows ): array {
		global $wpdb;
		if ( ! defined( 'MRN_MAILORA_VERSION' ) || ! $rows ) {
			return array();
		}
		$times   = array_unique( array_column( $rows, 'created_at' ) );
		$slots   = implode( ',', array_fill( 0, count( $times ), '%s' ) );
		$table   = $wpdb->prefix . 'mrn_mailora_logs';
		$events  = $wpdb->get_results( $wpdb->prepare( "SELECT recipients, created_at, subject, transport, status FROM %i WHERE created_at IN ($slots)", array_merge( array( $table ), array_values( $times ) ) ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Slots contain only generated placeholders.
		$matches = array();
		foreach ( (array) $events as $event ) {
			foreach ( explode( ', ', $event['recipients'] ) as $address ) {
				$matches[ $event['created_at'] . ':' . strtolower( $address ) . ':' . $event['status'] ][] = $event;
			}
		}
		return $matches;
	}

	/**
	 * Display the timeline for an entry.
	 *
	 * @param array      $entry Stored submission.
	 * @param array|null $form Form definition.
	 */
	public static function render( array $entry, ?array $form ): void {
		$form ??= array();
		$id     = $entry['id'];
		$rows   = self::rows( array( $id ) )[ $id ] ?? array();
		$hub    = self::hub_matches( $rows );
		$seen   = array();
		?>
		<section class="mrnf-panel" style="margin-block:16px;padding:18px">
			<h2><?php esc_html_e( 'Notification history', 'mrn-forms' ); ?> · <?php self::summary( $rows ); ?></h2>
			<p><?php esc_html_e( 'Sent means WordPress accepted the email. Inbox delivery is unconfirmed. Retries use the current template and only the listed address.', 'mrn-forms' ); ?></p>
			<?php if ( empty( $form['settings']['dropboxEnabled'] ) ) : ?>
				<p><?php esc_html_e( 'Dropbox invitations are currently disabled.', 'mrn-forms' ); ?></p>
			<?php endif; ?>
			<?php
			foreach ( $form['notifications'] ?? array() as $notice ) :
				if ( empty( $notice['enabled'] ) || empty( $form['settings']['emailNotifications'] ) ) {
					echo '<p>' . esc_html( $notice['name'] . ' · ' . __( 'Currently disabled', 'mrn-forms' ) ) . '</p>';
				}
			endforeach;
			?>
			<?php if ( ! $rows ) : ?>
				<p><?php esc_html_e( 'No recorded attempts.', 'mrn-forms' ); ?></p>
			<?php else : ?>
				<?php if ( in_array( 'email', array_column( $rows, 'channel' ), true ) ) : ?>
				<p><?php esc_html_e( 'Older attempts have no notification ID. Use Mail Hub logs to check their subjects. Resending is unavailable for these attempts.', 'mrn-forms' ); ?></p>
			<?php endif; ?>
			<div class="mrnf-table-wrap"><table class="mrnf-table"><thead><tr>
				<?php
				foreach ( array( __( 'Recipient', 'mrn-forms' ), __( 'Notification', 'mrn-forms' ), __( 'Time', 'mrn-forms' ), __( 'Status', 'mrn-forms' ), __( 'Actions', 'mrn-forms' ) ) as $title ) {
					echo '<th>' . esc_html( $title ) . '</th>';
				}
				?>
			</tr></thead><tbody>
				<?php
				foreach ( $rows as $row ) :
					$key     = self::key( $row );
					$sent    = 'sent' === $row['status'];
					$matches = $hub[ $row['created_at'] . ':' . strtolower( $row['recipient'] ) . ':' . $row['status'] ] ?? array();
					?>
				<tr><td><bdi><?php echo esc_html( $row['recipient'] ? $row['recipient'] : '—' ); ?></bdi>
					<?php if ( defined( 'MRN_MAILORA_VERSION' ) && $row['recipient'] ) : ?>
					<br><a href="<?php echo esc_url( add_query_arg( 's', rawurlencode( $row['recipient'] ), admin_url( 'admin.php?page=mrn-mailora-logs' ) ) ); ?>"><?php esc_html_e( 'Mail Hub logs', 'mrn-forms' ); ?></a>
				<?php endif; ?></td>
				<td><?php echo esc_html( self::label( $row['channel'], $form ) ); ?>
					<?php if ( 1 === count( $matches ) ) : ?>
						<small><?php echo esc_html( 'Mail Hub ≈ ' . $matches[0]['transport'] . ' · ' . $matches[0]['subject'] ); ?></small>
					<?php endif; ?>
				</td>
				<td><?php echo esc_html( get_date_from_gmt( $row['created_at'] ) ); ?></td>
				<td><?php self::badge( $row['status'] ); ?><small><?php echo esc_html( $row['message'] ); ?></small>
					<?php foreach ( Database::decode( $row['attempt_log'] ?? '' ) as $attempt ) : ?>
					<small><?php echo esc_html( get_date_from_gmt( $attempt['time'] ) . ' · ' . $attempt['error'] ); ?></small>
				<?php endforeach; ?></td>
				<td><?php if ( ! isset( $seen[ $key ] ) && self::allowed( $row, $entry, $form ) ) : ?>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="mrnf_retry">
						<input type="hidden" name="entry" value="<?php echo esc_attr( $id ); ?>">
						<input type="hidden" name="attempt" value="<?php echo esc_attr( $row['id'] ); ?>">
						<?php wp_nonce_field( 'mrnf_retry_' . $id . '_' . $row['id'], 'mrnf_token_' . $row['id'], false ); ?>
						<button class="button" type="submit"><?php echo esc_html( $sent ? __( 'Resend', 'mrn-forms' ) : __( 'Retry', 'mrn-forms' ) ); ?></button>
					</form>
					<?php
				else :
					?>
						—<?php endif; ?></td></tr>
					<?php
					$seen[ $key ] = true;
			endforeach;
				?>
			</tbody></table></div>
			<?php endif; ?>
		</section>
		<?php
	}

	/**
	 * Validate and queue a requested resend.
	 */
	public function retry(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 403 );
		}
		$id      = absint( $_POST['entry'] ?? 0 );
		$attempt = absint( $_POST['attempt'] ?? 0 );
		check_admin_referer( 'mrnf_retry_' . $id . '_' . $attempt, 'mrnf_token_' . $attempt );
		$entry = $this->entries->find( $id );
		$form  = $entry ? $this->forms->find( $entry['form_id'] ) : null;
		$seen  = array();
		$lock  = 'mrnf_retry_' . $attempt;
		foreach ( self::rows( array( $id ) )[ $id ] ?? array() as $row ) {
			$key = self::key( $row );
			if ( (int) $row['id'] !== $attempt ) {
				$seen[ $key ] = true;
				continue;
			}
			if ( ! $form || isset( $seen[ $key ] ) || ! self::allowed( $row, $entry, $form ) || ! add_option( $lock, time(), '', false ) ) {
				break;
			}
			try {
				$result = Notification_Queue::manual( $row, $form );
			} finally {
				delete_option( $lock );
			}
			if ( $result ) {
				wp_safe_redirect( admin_url( 'admin.php?page=mrn-form-entries&entry_id=' . $id ) );
				exit;
			}
			break;
		}
		wp_die( esc_html__( 'Cannot resend. Refresh the entry and check the current recipient and notification settings.', 'mrn-forms' ) );
	}
}
