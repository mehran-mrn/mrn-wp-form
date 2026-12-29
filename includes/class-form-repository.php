<?php
/**
 * Form persistence.
 *
 * @package MRN_Form
 */

namespace MRN\Form;

defined( 'ABSPATH' ) || exit;

/**
 * Store and query form definitions in the plugin-owned forms table.
 */
final class Form_Repository {
	/**
	 * Get fields available to a visitor.
	 *
	 * @param array $form Form definition.
	 * @return array Public fields.
	 */
	public static function public_fields( array $form ): array {
		return (array) apply_filters( 'mrnf_public_fields', $form['fields'], $form );
	}

	/**
	 * Find one form by ID or slug.
	 *
	 * @param int|string $identifier Form ID or slug.
	 * @return array<string, mixed>|null
	 */
	public function find( int|string $identifier ): ?array {
		global $wpdb;
		$table = Database::table( 'forms' );
		if ( is_numeric( $identifier ) ) {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', $table, absint( $identifier ) ), ARRAY_A );
		} else {
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE slug = %s', $table, sanitize_title( $identifier ) ), ARRAY_A );
		}
		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Query forms.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return array<int, array<string, mixed>>
	 */
	public function all( array $args = array() ): array {
		global $wpdb;
		$table  = Database::table( 'forms' );
		$args   = wp_parse_args(
			$args,
			array(
				'status' => '',
				'search' => '',
				'limit'  => 100,
				'offset' => 0,
			)
		);
		$status = sanitize_key( $args['status'] );
		$search = sanitize_text_field( $args['search'] );
		$rows   = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM %i WHERE (%s = '' OR status = %s) AND (%s = '' OR title LIKE %s) ORDER BY updated_at DESC LIMIT %d OFFSET %d",
				$table,
				$status,
				$status,
				$search,
				'%' . $wpdb->esc_like( $search ) . '%',
				max( 1, min( 500, absint( $args['limit'] ) ) ),
				absint( $args['offset'] )
			),
			ARRAY_A
		);
		return array_map( array( $this, 'hydrate' ), $rows ? $rows : array() );
	}

	/**
	 * Create or update a form.
	 *
	 * @param array<string, mixed> $data Form data.
	 * @return int|\WP_Error
	 */
	public function save( array $data ): int|\WP_Error {
		global $wpdb;
		$table = Database::table( 'forms' );
		$id    = absint( $data['id'] ?? 0 );
		$title = sanitize_text_field( $data['title'] ?? '' );
		if ( '' === $title ) {
			return new \WP_Error( 'mrnf_title_required', __( 'The form title is required.', 'mrn-forms' ) );
		}
		$fields     = Field_Registry::normalize_many( (array) ( $data['fields'] ?? array() ) );
		$schedules  = array();
		$integrated = false;
		$maps       = array_column( $fields, null, 'key' );
		foreach ( $fields as $index => $field ) {
			if ( 'calendar' !== $field['type'] ) {
				continue;
			}
			if ( ! empty( $field['schedule'] ) ) {
				if ( $integrated || empty( Appointments::profiles()[ $field['schedule'] ] ) || 'email' !== ( $maps[ $field['guestEmail'] ]['type'] ?? '' ) || ( $field['guestName'] && ! in_array( $maps[ $field['guestName'] ]['type'] ?? '', array( 'name', 'text' ), true ) ) || ( $field['guestPhone'] && ! in_array( $maps[ $field['guestPhone'] ]['type'] ?? '', array( 'tel', 'phone', 'text' ), true ) ) ) {
					return new \WP_Error( 'mrnf_schedule', __( 'Use one connected schedule per form with valid field mappings.', 'mrn-forms' ) );
				}
				$integrated = true;
				continue;
			}
			$link                 = $field['calendarUrl'];
			$schedules[ $link ] ??= Calendar::resolve( $link );
			if ( ! $schedules[ $link ] && ( $link || 'published' === ( $data['status'] ?? '' ) ) ) {
				/* translators: %s: Calendar field label. */
				return new \WP_Error( 'mrnf_calendar_url', sprintf( __( 'Enter a public Google Calendar appointment schedule URL for %s. If a short link fails, use the full booking URL.', 'mrn-forms' ), $field['label'] ) );
			}
			$fields[ $index ]['calendarUrl'] = $schedules[ $link ];
		}
		$settings = $this->sanitize_form_settings( (array) ( $data['settings'] ?? array() ) );
		if ( $integrated && empty( $settings['storeEntries'] ) ) {
			return new \WP_Error( 'mrnf_store', __( 'Enable entry storage to use appointments.', 'mrn-forms' ) );
		}
		if ( $settings['dropboxEnabled'] ) {
			$email = array_column( $fields, null, 'key' )[ $settings['dropboxEmail'] ] ?? array();
			if ( ! $settings['storeEntries'] || 'email' !== ( $email['type'] ?? '' ) || empty( $email['required'] ) || ! empty( $email['condition']['enabled'] ) || ! is_email( $settings['dropboxAdmin'] ) ) {
				return new \WP_Error( 'mrnf_dropbox_fields', __( 'Dropbox requires entry storage, an unconditional required email field and a valid manager email.', 'mrn-forms' ) );
			}
			if ( 'manual' === $settings['dropboxMode'] && ! Dropbox::valid_link( $settings['dropboxLink'] ) ) {
				return new \WP_Error( 'mrnf_dropbox_link', __( 'Paste a Dropbox File Request URL, not a shared folder link.', 'mrn-forms' ) );
			}
			if ( 'auto' === $settings['dropboxMode'] && ( ! $settings['dropboxAccount'] || Dropbox::account() !== $settings['dropboxAccount'] ) ) {
				return new \WP_Error( 'mrnf_dropbox_account', __( 'Connect Dropbox and confirm the account in Notifications.', 'mrn-forms' ) );
			}
		}
		if ( 'published' === ( $data['status'] ?? '' ) && 'off' !== $settings['anarMode'] && ! Anar_Integration::phone_key( compact( 'fields', 'settings' ) ) ) {
			return new \WP_Error( 'mrnf_anar_phone_field', __( 'Select a required phone field with no visibility condition in the Anar settings.', 'mrn-forms' ) );
		}

		$slug_source = $data['slug'] ?? '';
		if ( $id && ! array_key_exists( 'slug', $data ) ) {
			$existing    = $this->find( $id );
			$slug_source = $existing['slug'] ?? '';
		}
		$slug    = sanitize_title( $slug_source ? $slug_source : $title );
		$slug    = $this->unique_slug( $slug ? $slug : 'form', $id );
		$row     = array(
			'title'         => $title,
			'slug'          => $slug,
			'status'        => in_array( $data['status'] ?? '', array( 'published', 'draft', 'archived' ), true ) ? $data['status'] : 'draft',
			'description'   => sanitize_textarea_field( $data['description'] ?? '' ),
			'fields'        => Database::encode( $fields ),
			'settings'      => Database::encode( $settings ),
			'notifications' => Database::encode( $this->sanitize_notifications( (array) ( $data['notifications'] ?? array() ) ) ),
			'user_id'       => get_current_user_id(),
			'updated_at'    => Database::now(),
		);
		$formats = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s' );

		if ( $id ) {
			$result = $wpdb->update( $table, $row, array( 'id' => $id ), $formats, array( '%d' ) );
			return false === $result ? new \WP_Error( 'mrnf_db_error', $wpdb->last_error ) : $id;
		}

		$row['created_at'] = Database::now();
		$formats[]         = '%s';
		$result            = $wpdb->insert( $table, $row, $formats );
		return false === $result ? new \WP_Error( 'mrnf_db_error', $wpdb->last_error ) : (int) $wpdb->insert_id;
	}

	/**
	 * Duplicate a form as a draft.
	 *
	 * @param int $id Source form.
	 * @return int|\WP_Error
	 */
	public function duplicate( int $id ): int|\WP_Error {
		$form = $this->find( $id );
		if ( ! $form ) {
			return new \WP_Error( 'mrnf_not_found', __( 'Form not found.', 'mrn-forms' ) );
		}
		unset( $form['id'], $form['created_at'], $form['updated_at'] );
		$form['title']  = $form['title'] . ' ' . __( '(Copy)', 'mrn-forms' );
		$form['slug']   = $form['slug'] . '-copy';
		$form['status'] = 'draft';
		return $this->save( $form );
	}

	/**
	 * Delete a form and its related data.
	 *
	 * @param int $id Form ID.
	 * @return bool
	 */
	public function delete( int $id ): bool {
		global $wpdb;
		$wpdb->delete( Database::table( 'notification_logs' ), array( 'form_id' => $id ), array( '%d' ) );
		$wpdb->delete( Database::table( 'entries' ), array( 'form_id' => $id ), array( '%d' ) );
		return false !== $wpdb->delete( Database::table( 'forms' ), array( 'id' => $id ), array( '%d' ) );
	}

	/**
	 * Count forms.
	 *
	 * @param string $status Optional status.
	 * @return int
	 */
	public function count( string $status = '' ): int {
		global $wpdb;
		$table = Database::table( 'forms' );
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE (%s = '' OR status = %s)", $table, $status, $status ) );
	}

	/**
	 * Turn database values into domain values.
	 *
	 * @param array<string, mixed> $row Database row.
	 * @return array<string, mixed>
	 */
	private function hydrate( array $row ): array {
		$row['id']            = (int) $row['id'];
		$row['user_id']       = (int) $row['user_id'];
		$row['fields']        = Database::decode( $row['fields'] );
		$row['settings']      = wp_parse_args( Database::decode( $row['settings'] ), self::default_settings() );
		$row['notifications'] = Database::decode( $row['notifications'] );
		// Expose the 1.13.0 action as a movable field until the next save.
		$legacy = $row['settings']['calendarUrl'] ?? '';
		if ( $legacy && Calendar::canonical( $legacy ) ) {
			$key = 'calendar_legacy';
			while ( in_array( $key, array_column( $row['fields'], 'key' ), true ) || in_array( $key, array_column( $row['fields'], 'id' ), true ) ) {
				$key .= '_1';
			}
			$booking = Field_Registry::normalize(
				'calendar',
				array(
					'id'          => $key,
					'key'         => $key,
					'calendarUrl' => $legacy,
					'label'       => ! empty( $row['settings']['calendarLabel'] ) ? $row['settings']['calendarLabel'] : __( 'Choose a time', 'mrn-forms' ),
				)
			);
			array_unshift( $row['fields'], $booking );
		}
		unset( $row['settings']['calendarUrl'], $row['settings']['calendarLabel'] );
		return $row;
	}

	/**
	 * Form appearance and behavior defaults.
	 *
	 * @return array<string, mixed>
	 */
	public static function default_settings(): array {
		return array(

			'submitLabel'        => __( 'Submit form', 'mrn-forms' ),
			'successMessage'     => __( 'Thank you! Your information was received successfully.', 'mrn-forms' ),
			'errorMessage'       => __( 'Please correct the highlighted errors.', 'mrn-forms' ),
			'redirectUrl'        => '',
			'ajax'               => true,
			'showTitle'          => true,
			'showDescription'    => true,
			'labelPosition'      => 'top',
			'direction'          => 'auto',
			'layoutGap'          => '16',
			'borderRadius'       => '12',
			'primaryColor'       => Settings::get( 'primary_color', '#0b5e62' ),
			'accentColor'        => Settings::get( 'accent_color', '#d9a04d' ),
			'backgroundColor'    => '#ffffff',
			'textColor'          => '#173b3d',
			'buttonFullWidth'    => false,
			'customClass'        => '',
			'storeEntries'       => true,
			'dropboxEnabled'     => false,
			'dropboxMode'        => 'manual',
			'dropboxLink'        => '',
			'dropboxEmail'       => '',
			'dropboxAccount'     => '',
			'dropboxAdmin'       => get_option( 'admin_email', '' ),
			'dropboxFolder'      => 'MRN Forms',
			'dropboxDays'        => 0,
			'dropboxCustomerMsg' => __( 'We received your form. Use the private upload link below to send your documents. Do not forward this link.', 'mrn-forms' ),
			'dropboxAdminMsg'    => __( 'A new form was submitted. Check the reference in Dropbox File requests for uploaded documents.', 'mrn-forms' ),
			'emailNotifications' => true,
			'anarMode'           => 'off',
			'anarPhoneField'     => '',
		);
	}

	/**
	 * Default administrator and submitter notifications.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function default_notifications(): array {
		return array(
			array(
				'id'        => 'admin',
				'name'      => __( 'Administrator notification', 'mrn-forms' ),
				'enabled'   => true,
				'to'        => '{admin_email}',
				'subject'   => __( 'New submission from {form_title}', 'mrn-forms' ),
				'body'      => __( 'A new submission was received from “{form_title}”.<br><br>{all_fields}', 'mrn-forms' ),
				'replyTo'   => '{field:email}',
				'condition' => array(
					'enabled'  => false,
					'field'    => '',
					'operator' => 'equals',
					'value'    => '',
				),
			),
			array(
				'id'        => 'submitter',
				'name'      => __( 'Submitter receipt', 'mrn-forms' ),
				'enabled'   => true,
				'to'        => '{field:email}',
				'subject'   => __( 'We received your information | {site_name}', 'mrn-forms' ),
				'body'      => __( 'Hello {field:name},<br><br>We received your information successfully. A copy of your responses appears below.<br><br>{all_fields}', 'mrn-forms' ),
				'replyTo'   => '{admin_email}',
				'condition' => array(
					'enabled'  => false,
					'field'    => '',
					'operator' => 'equals',
					'value'    => '',
				),
			),
		);
	}

	/**
	 * Sanitize per-form settings.
	 *
	 * @param array<string, mixed> $input Input.
	 * @return array<string, mixed>
	 */
	private function sanitize_form_settings( array $input ): array {
		$data      = wp_parse_args( $input, self::default_settings() );
		$anar_mode = in_array( $data['anarMode'], array( 'sms', 'registration' ), true ) ? $data['anarMode'] : 'off';
		$folder    = trim( preg_replace( '/[^\p{L}\p{N} _-]/u', '', sanitize_text_field( $data['dropboxFolder'] ) ) );
		return array(

			'submitLabel'        => sanitize_text_field( $data['submitLabel'] ),
			'successMessage'     => sanitize_text_field( $data['successMessage'] ),
			'errorMessage'       => sanitize_text_field( $data['errorMessage'] ),
			'redirectUrl'        => esc_url_raw( $data['redirectUrl'] ),
			'ajax'               => 'off' !== $anar_mode || ! empty( $data['ajax'] ),
			'showTitle'          => ! empty( $data['showTitle'] ),
			'showDescription'    => ! empty( $data['showDescription'] ),
			'labelPosition'      => in_array( $data['labelPosition'], array( 'top', 'inline', 'hidden' ), true ) ? $data['labelPosition'] : 'top',
			'direction'          => in_array( $data['direction'], array( 'auto', 'rtl', 'ltr' ), true ) ? $data['direction'] : 'auto',
			'layoutGap'          => max( 0, min( 48, absint( $data['layoutGap'] ) ) ),
			'borderRadius'       => max( 0, min( 40, absint( $data['borderRadius'] ) ) ),
			'primaryColor'       => sanitize_hex_color( $data['primaryColor'] ) ? sanitize_hex_color( $data['primaryColor'] ) : '#0b5e62',
			'accentColor'        => sanitize_hex_color( $data['accentColor'] ) ? sanitize_hex_color( $data['accentColor'] ) : '#d9a04d',
			'backgroundColor'    => sanitize_hex_color( $data['backgroundColor'] ) ? sanitize_hex_color( $data['backgroundColor'] ) : '#ffffff',
			'textColor'          => sanitize_hex_color( $data['textColor'] ) ? sanitize_hex_color( $data['textColor'] ) : '#173b3d',
			'buttonFullWidth'    => ! empty( $data['buttonFullWidth'] ),
			'customClass'        => sanitize_html_class( $data['customClass'] ),
			'storeEntries'       => 'registration' === $anar_mode || ! empty( $data['storeEntries'] ),
			'dropboxEnabled'     => ! empty( $data['dropboxEnabled'] ),
			'dropboxMode'        => 'auto' === $data['dropboxMode'] ? 'auto' : 'manual',
			'dropboxLink'        => 'manual' === $data['dropboxMode'] ? esc_url_raw( $data['dropboxLink'] ) : '',
			'dropboxEmail'       => sanitize_key( $data['dropboxEmail'] ),
			'dropboxAccount'     => ! empty( $data['dropboxEnabled'] ) ? sanitize_key( $data['dropboxAccount'] ) : '',
			'dropboxAdmin'       => sanitize_text_field( $data['dropboxAdmin'] ),
			'dropboxFolder'      => '' !== $folder ? $folder : 'MRN Forms',
			'dropboxDays'        => min( 30, absint( $data['dropboxDays'] ) ),
			'dropboxCustomerMsg' => sanitize_textarea_field( $data['dropboxCustomerMsg'] ),
			'dropboxAdminMsg'    => sanitize_textarea_field( $data['dropboxAdminMsg'] ),
			'emailNotifications' => ! empty( $data['emailNotifications'] ),
			'anarMode'           => $anar_mode,
			'anarPhoneField'     => sanitize_key( $data['anarPhoneField'] ),
		);
	}

	/**
	 * Normalize delimiters and duplicates while retaining merge tags.
	 *
	 * @param string $raw Recipient list.
	 */
	public static function recipient_list( string $raw ): string {
		$unique = array();
		foreach ( (array) preg_split( '/[\s,;،؛]+/u', $raw, -1, PREG_SPLIT_NO_EMPTY ) as $part ) {
			$key              = str_contains( $part, '{' ) ? $part : strtolower( $part );
			$unique[ $key ] ??= $part;
		}
		return implode( ', ', $unique );
	}

	/**
	 * Consolidate identical static alerts in the editor without rewriting pending jobs.
	 *
	 * @param array $notices Notification definitions.
	 */
	public static function recipient_lists( array $notices ): array {
		$groups = array();
		$out    = array();
		foreach ( $notices as $notice ) {
			$notice['to'] = self::recipient_list( $notice['to'] ?? '' );
			if ( str_contains( $notice['to'], '{field:' ) || str_starts_with( $notice['id'], 'submitter' ) ) {
				$out[] = $notice;
				continue;
			}
			$definition = $notice;
			unset( $definition['name'], $definition['id'], $definition['to'] );
			$key = wp_json_encode( $definition );
			if ( ! isset( $groups[ $key ] ) ) {
				$groups[ $key ] = count( $out );
				$out[]          = $notice;
				continue;
			}
			$i                 = $groups[ $key ];
			$out[ $i ]['to']   = self::recipient_list( $out[ $i ]['to'] . ',' . $notice['to'] );
			$out[ $i ]['name'] = preg_replace( '/\s*#?\d+$/u', '', $out[ $i ]['name'] );
		}
		return $out;
	}

	/**
	 * Sanitize notification definitions.
	 *
	 * @param array<int, mixed> $notifications Notifications.
	 * @return array<int, array<string, mixed>>
	 */
	private function sanitize_notifications( array $notifications ): array {
		$output = array();
		foreach ( $notifications as $index => $raw ) {
			if ( ! is_array( $raw ) ) {
				continue;
			}
			$output[] = array(
				'id'        => sanitize_key( $raw['id'] ?? 'notification_' . $index ),
				'name'      => sanitize_text_field( $raw['name'] ?? __( 'Email notification', 'mrn-forms' ) ),
				'enabled'   => ! empty( $raw['enabled'] ),
				'to'        => self::recipient_list( sanitize_text_field( $raw['to'] ?? '' ) ),
				'subject'   => sanitize_text_field( $raw['subject'] ?? '' ),
				'body'      => wp_kses_post( $raw['body'] ?? '' ),
				'replyTo'   => sanitize_text_field( $raw['replyTo'] ?? '' ),
				'condition' => $this->sanitize_notification_condition( (array) ( $raw['condition'] ?? array() ) ),
			);
		}
		return $output ? $output : self::default_notifications();
	}

	/**
	 * Sanitize one notification routing condition.
	 *
	 * @param array<string, mixed> $condition Raw condition.
	 * @return array<string, mixed>
	 */
	private function sanitize_notification_condition( array $condition ): array {
		$operators = array( 'equals', 'not_equals', 'contains', 'not_empty', 'empty' );
		return array(
			'enabled'  => ! empty( $condition['enabled'] ),
			'field'    => sanitize_key( $condition['field'] ?? '' ),
			'operator' => in_array( $condition['operator'] ?? '', $operators, true ) ? $condition['operator'] : 'equals',
			'value'    => sanitize_text_field( $condition['value'] ?? '' ),
		);
	}

	/**
	 * Generate a collision-free slug.
	 *
	 * @param string $slug Candidate.
	 * @param int    $exclude_id Existing form ID.
	 * @return string
	 */
	private function unique_slug( string $slug, int $exclude_id ): string {
		global $wpdb;
		$table     = Database::table( 'forms' );
		$candidate = $slug;
		$index     = 2;
		while ( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE slug = %s AND id != %d', $table, $candidate, $exclude_id ) ) ) {
			$candidate = $slug . '-' . ( $index++ );
		}
		return $candidate;
	}
}
