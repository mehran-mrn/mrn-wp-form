<?php
/**
 * Dropbox site connection and form settings.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/** Render inside the existing administrator-only screens. */
final class Dropbox_Admin {
	/** OAuth setup is a separate form so other settings are never overwritten. */
	public static function connection(): void {
		$url    = Dropbox::authorize_url();
		$status = sanitize_key( $_GET['dbx'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Display only.
		?>
		<form class="mrnf-panel" id="mrnf-dropbox" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="mrnf_dropbox">
			<?php wp_nonce_field( 'mrnf_dropbox' ); ?>
			<div class="mrnf-panel__head"><div><span>Dropbox</span><h2><?php esc_html_e( 'Document uploads', 'mrn-forms' ); ?></h2>
			<p><?php esc_html_e( 'Optional for individual folders. To reuse an existing link, open Notifications in the form builder. No connection is needed.', 'mrn-forms' ); ?></p></div></div>
			<?php if ( 'failed' === $status ) : ?>
				<p role="alert"><?php esc_html_e( 'Connection failed. Check the App Key, permissions and code, then start again.', 'mrn-forms' ); ?></p>
			<?php elseif ( 'removed' === $status ) : ?>
				<p><?php esc_html_e( 'Connection removed locally. Check connected apps in Dropbox and close outstanding requests there.', 'mrn-forms' ); ?></p>
			<?php endif; ?>
			<?php if ( Dropbox::account() ) : ?>
				<p><strong><?php esc_html_e( 'Dropbox connected', 'mrn-forms' ); ?></strong> · <code><?php echo esc_html( substr( Dropbox::account(), 0, 10 ) ); ?></code></p>
				<?php if ( 'valid' === $status ) : ?>
					<p><?php esc_html_e( 'Dropbox accepted the connection.', 'mrn-forms' ); ?></p>
				<?php endif; ?>
				<p><?php esc_html_e( 'Open a form and enable Dropbox under Notifications. Disconnecting does not close existing requests.', 'mrn-forms' ); ?></p>
				<button class="mrnf-button mrnf-button--primary" name="operation" value="test"><?php esc_html_e( 'Test connection', 'mrn-forms' ); ?></button>
				<button class="mrnf-button" name="operation" value="disconnect"><?php esc_html_e( 'Disconnect', 'mrn-forms' ); ?></button>
			<?php elseif ( ! Dropbox::available() ) : ?>
				<p><?php esc_html_e( 'Dropbox requires HTTPS and PHP OpenSSL with AES-256-GCM.', 'mrn-forms' ); ?></p>
			<?php elseif ( $url ) : ?>
				<p><a class="mrnf-button mrnf-button--primary" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Authorize on Dropbox', 'mrn-forms' ); ?> ↗</a></p>
				<label class="mrnf-input"><span><?php esc_html_e( 'Approve access in Dropbox and paste the code here within 10 minutes.', 'mrn-forms' ); ?></span>
				<input name="authorization_code" dir="ltr" type="password" autocomplete="off" required></label>
				<p><button class="mrnf-button mrnf-button--primary" name="operation" value="finish"><?php esc_html_e( 'Finish connection', 'mrn-forms' ); ?></button>
				<button class="mrnf-button" name="operation" value="cancel" formnovalidate><?php esc_html_e( 'Cancel', 'mrn-forms' ); ?></button></p>
			<?php else : ?>
				<details><summary><?php esc_html_e( 'How to create an App Key for this site', 'mrn-forms' ); ?></summary>
				<ol>
					<li><a href="https://www.dropbox.com/developers/apps/create" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Create a Dropbox app', 'mrn-forms' ); ?> ↗</a> · Scoped access → App folder</li>
					<li><?php esc_html_e( 'Name the app for this site. In Permissions enable file_requests.write and click Submit.', 'mrn-forms' ); ?></li>
					<li><?php esc_html_e( 'In Settings allow public clients (PKCE). Leave redirect URIs empty and copy the App Key only.', 'mrn-forms' ); ?></li>
				</ol></details>
				<p><?php esc_html_e( 'Connecting sends the app key and authorization data to Dropbox. Enabled forms send a reference, folder path and optional deadline.', 'mrn-forms' ); ?> <a href="https://www.dropbox.com/privacy" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Dropbox privacy policy', 'mrn-forms' ); ?></a></p>
				<label class="mrnf-input"><span><?php esc_html_e( 'App Key (public)', 'mrn-forms' ); ?></span><input name="app_key" required dir="ltr" autocomplete="off" pattern="[A-Za-z0-9_\-]{6,80}"></label>
				<p><button class="mrnf-button mrnf-button--primary" name="operation" value="start"><?php esc_html_e( 'Connect Dropbox', 'mrn-forms' ); ?></button></p>
			<?php endif; ?>
		</form>
		<?php
	}

	/**
	 * Form-specific invitation options.
	 *
	 * @param array $settings Form settings.
	 */
	public static function builder( array $settings ): void {
		$account = Dropbox::account();
		?>
		<section class="mrnf-panel" data-dropbox-account="<?php echo esc_attr( $account ); ?>">
			<div class="mrnf-panel__head"><div><span>Dropbox</span><h2><?php esc_html_e( 'Document uploads', 'mrn-forms' ); ?></h2>
			<p><?php esc_html_e( 'Send one confirmation with an upload link and one manager notice. Existing notifications are separate.', 'mrn-forms' ); ?></p></div></div>
			<?php if ( $settings['dropboxEnabled'] && 'auto' === $settings['dropboxMode'] && $settings['dropboxAccount'] !== $account ) : ?>
				<p role="alert"><?php esc_html_e( 'Account changed. Turn this option off and on to approve the new destination.', 'mrn-forms' ); ?></p>
			<?php endif; ?>
			<label><input type="checkbox" data-mrnf-setting="dropboxEnabled" <?php checked( $settings['dropboxEnabled'] ); ?>> <?php esc_html_e( 'Enable Dropbox file requests', 'mrn-forms' ); ?></label>
			<div data-dropbox-options hidden>
				<label class="mrnf-input"><span><?php esc_html_e( 'Upload method', 'mrn-forms' ); ?></span><select data-mrnf-setting="dropboxMode">
					<option value="manual" <?php selected( $settings['dropboxMode'], 'manual' ); ?>><?php esc_html_e( 'Reuse a File Request link', 'mrn-forms' ); ?></option>
					<option value="auto" <?php selected( $settings['dropboxMode'], 'auto' ); ?> <?php disabled( ! $account ); ?>><?php esc_html_e( 'Create a separate request per entry', 'mrn-forms' ); ?></option>
				</select></label>
				<?php if ( ! $account ) : ?>
					<p><a href="<?php echo esc_url( admin_url( 'admin.php?page=mrn-form-settings#mrnf-dropbox' ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Connect for individual folders', 'mrn-forms' ); ?> ↗</a> · <?php esc_html_e( 'Reload the builder after connecting.', 'mrn-forms' ); ?></p>
				<?php endif; ?>
				<div data-dropbox-mode="manual">
					<label class="mrnf-input"><span>Dropbox File Request URL</span><input type="url" required pattern="https://(www\.)?dropbox\.com/request/[A-Za-z0-9_\-]+/?" dir="ltr" data-mrnf-setting="dropboxLink" placeholder="https://www.dropbox.com/request/…" value="<?php echo esc_attr( $settings['dropboxLink'] ); ?>"></label>
					<a href="https://www.dropbox.com/requests" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Dropbox file requests', 'mrn-forms' ); ?> ↗</a>
					<p><?php esc_html_e( 'All files go to one folder. Customers are asked to include their reference in each filename. Manage expiry in Dropbox.', 'mrn-forms' ); ?></p>
				</div>
				<p><?php esc_html_e( 'Keep entry storage enabled. Anyone with the link can upload until the request is closed. Review your mail logs and privacy notice.', 'mrn-forms' ); ?></p>
				<div class="mrnf-field-grid">
					<label class="mrnf-input"><span><?php esc_html_e( 'Customer email (required field)', 'mrn-forms' ); ?></span><select data-mrnf-setting="dropboxEmail"><option value=""><?php esc_html_e( 'Select a required email field', 'mrn-forms' ); ?></option></select></label>
					<label class="mrnf-input"><span><?php esc_html_e( 'Manager email', 'mrn-forms' ); ?></span><input type="email" dir="ltr" data-mrnf-setting="dropboxAdmin" value="<?php echo esc_attr( $settings['dropboxAdmin'] ); ?>"></label>
					<label class="mrnf-input" data-dropbox-mode="auto"><span><?php esc_html_e( 'Folder name inside the app folder', 'mrn-forms' ); ?></span><input maxlength="80" data-mrnf-setting="dropboxFolder" value="<?php echo esc_attr( $settings['dropboxFolder'] ); ?>"></label>
					<label class="mrnf-input" data-dropbox-mode="auto"><span><?php esc_html_e( 'Deadline in days (0 = none, paid plans only)', 'mrn-forms' ); ?></span><input type="number" min="0" max="30" data-mrnf-setting="dropboxDays" value="<?php echo esc_attr( $settings['dropboxDays'] ); ?>"></label>
					<label class="mrnf-input"><span><?php esc_html_e( 'Customer message', 'mrn-forms' ); ?></span><textarea rows="4" data-mrnf-setting="dropboxCustomerMsg"><?php echo esc_textarea( $settings['dropboxCustomerMsg'] ); ?></textarea></label>
					<label class="mrnf-input"><span><?php esc_html_e( 'Manager message', 'mrn-forms' ); ?></span><textarea rows="4" data-mrnf-setting="dropboxAdminMsg"><?php echo esc_textarea( $settings['dropboxAdminMsg'] ); ?></textarea></label>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Metadata visible only in the inbox.
	 *
	 * @param array $meta Stored reference and state.
	 */
	public static function entry( array $meta ): void {
		if ( ! empty( $meta['path'] ) ) {
			?>
			<section class="mrnf-panel"><b>Dropbox</b> · <code dir="ltr"><?php echo esc_html( $meta['path'] ); ?></code>
			<p><?php echo esc_html( Dropbox_Delivery::status( $meta['status'] ?? '' ) ); ?></p>
			<a href="https://www.dropbox.com/requests" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open Dropbox file requests', 'mrn-forms' ); ?> ↗</a></section>
			<?php
		}
	}
}
