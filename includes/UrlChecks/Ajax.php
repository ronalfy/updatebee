<?php
/**
 * Admin AJAX for the URL check list and its notice policy.
 *
 * @package updatebee
 */

namespace UpdateBee\UrlChecks;

use UpdateBee\Functions;
use UpdateBee\Tables\Table_Url_Checks;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * List, create, update, and delete URL checks. Every handler checks a nonce and can_access_options().
 */
class Ajax {

	public const NONCE_LIST = 'updatebee-get-url-checks';

	public const NONCE_CREATE = 'updatebee-create-url-check';

	public const NONCE_NOTICES = 'updatebee-save-url-check-notices';

	/**
	 * Register admin-ajax actions.
	 */
	public function run(): void {
		add_action( 'wp_ajax_updatebee_get_url_checks', array( $this, 'ajax_get_url_checks' ) );
		add_action( 'wp_ajax_updatebee_create_url_check', array( $this, 'ajax_create_url_check' ) );
		add_action( 'wp_ajax_updatebee_update_url_check_url', array( $this, 'ajax_update_url' ) );
		add_action( 'wp_ajax_updatebee_update_url_check', array( $this, 'ajax_update_settings' ) );
		add_action( 'wp_ajax_updatebee_delete_url_check', array( $this, 'ajax_delete_url_check' ) );
		add_action( 'wp_ajax_updatebee_save_url_check_notices', array( $this, 'ajax_save_notices' ) );
	}

	/**
	 * Nonce used to change one row's URL.
	 *
	 * @param int $id Row id.
	 * @return string
	 */
	public static function update_url_nonce_action( int $id ): string {
		return 'updatebee-update-url-check-url-' . $id;
	}

	/**
	 * Nonce used to save one row's gear fields.
	 *
	 * @param int $id Row id.
	 * @return string
	 */
	public static function gear_nonce_action( int $id ): string {
		return 'updatebee-update-url-check-' . $id;
	}

	/**
	 * Nonce used to delete one row.
	 *
	 * @param int $id Row id.
	 * @return string
	 */
	public static function delete_nonce_action( int $id ): string {
		return 'updatebee-delete-url-check-' . $id;
	}

	/**
	 * Return the table rows and the notice policy.
	 */
	public function ajax_get_url_checks(): void {
		$this->authorize( self::NONCE_LIST );

		wp_send_json_success(
			array(
				'checks'  => $this->list_payloads( Table_Url_Checks::get_checks() ),
				'notices' => Notices::payload(),
				'maxRows' => Table_Url_Checks::MAX_ROWS,
			)
		);
	}

	/**
	 * Create one row from a URL.
	 */
	public function ajax_create_url_check(): void {
		$this->authorize( self::NONCE_CREATE );

		$saved = Table_Url_Checks::insert( $this->posted_string( 'url' ) );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => $saved->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'URL check added.', 'updatebee' ),
				'check'   => $this->row_payload( $saved ),
			)
		);
	}

	/**
	 * Save the URL edited on the row.
	 */
	public function ajax_update_url(): void {
		$id = $this->posted_id();
		$this->authorize( self::update_url_nonce_action( $id ) );

		$saved = Table_Url_Checks::update_url( $id, $this->posted_string( 'url' ) );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => $saved->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'URL saved.', 'updatebee' ),
				'check'   => $this->row_payload( $saved ),
			)
		);
	}

	/**
	 * Save the gear fields for one row.
	 */
	public function ajax_update_settings(): void {
		$id = $this->posted_id();
		$this->authorize( self::gear_nonce_action( $id ) );

		$saved = Table_Url_Checks::update_settings(
			$id,
			array(
				'url'                 => $this->posted_string( 'url' ),
				'label'               => $this->posted_string( 'label' ),
				'enabled'             => $this->posted_raw( 'enabled' ),
				'required_phrase'     => $this->posted_string( 'required_phrase' ),
				'css_selector'        => $this->posted_string( 'css_selector' ),
				'status_code'         => $this->posted_raw( 'status_code' ),
				'exact_body'          => $this->posted_raw( 'exact_body' ),
				'exact_selected_text' => $this->posted_raw( 'exact_selected_text' ),
			)
		);
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => $saved->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'URL check saved.', 'updatebee' ),
				'check'   => $this->row_payload( $saved ),
			)
		);
	}

	/**
	 * Delete one URL check.
	 */
	public function ajax_delete_url_check(): void {
		$id = $this->posted_id();
		$this->authorize( self::delete_nonce_action( $id ) );

		if ( ! Table_Url_Checks::delete_check( $id ) ) {
			wp_send_json_error(
				array(
					'message' => __( 'URL check could not be deleted.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'id'      => $id,
				'message' => __( 'URL check deleted.', 'updatebee' ),
			)
		);
	}

	/**
	 * Save the success and failure notice cards.
	 *
	 * This stores the policy only. It does not send mail.
	 */
	public function ajax_save_notices(): void {
		$this->authorize( self::NONCE_NOTICES );

		$saved = Notices::update(
			array(
				'success_recipients' => $this->posted_list( 'success_recipients' ),
				'failure_recipients' => $this->posted_list( 'failure_recipients' ),
				'success_slack'      => $this->posted_raw( 'success_slack' ),
				'success_discord'    => $this->posted_raw( 'success_discord' ),
				'failure_slack'      => $this->posted_raw( 'failure_slack' ),
				'failure_discord'    => $this->posted_raw( 'failure_discord' ),
			)
		);
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => $saved->get_error_message(),
				)
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'URL check notices saved.', 'updatebee' ),
				'notices' => Notices::payload(),
			)
		);
	}

	/**
	 * Capability and nonce check.
	 *
	 * @param string $action Nonce action.
	 */
	private function authorize( string $action ): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( $action, 'nonce' );
	}

	/**
	 * Row id from the request.
	 *
	 * @return int
	 */
	private function posted_id(): int {
		return absint( $this->posted_raw( 'id' ) );
	}

	/**
	 * Posted scalar as a string.
	 *
	 * @param string $key Request key.
	 * @return string
	 */
	private function posted_string( string $key ): string {
		$value = $this->posted_raw( $key );
		if ( is_string( $value ) ) {
			return $value;
		}

		if ( is_scalar( $value ) ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * Posted list, or an empty array when the key is missing.
	 *
	 * @param string $key Request key.
	 * @return array<mixed>
	 */
	private function posted_list( string $key ): array {
		$value = $this->posted_raw( $key );

		return is_array( $value ) ? $value : array();
	}

	/**
	 * One posted value, unslashed.
	 *
	 * @param string $key Request key.
	 * @return mixed
	 */
	private function posted_raw( string $key ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Caller checks the nonce.
		if ( ! isset( $_POST[ $key ] ) ) {
			return null;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Sanitized by the table or notice store. Caller checks the nonce.
		return wp_unslash( $_POST[ $key ] );
	}

	/**
	 * JSON rows for the DataViews table.
	 *
	 * @param array<int, array<string, mixed>> $rows Stored rows.
	 * @return array<int, array<string, mixed>>
	 */
	private function list_payloads( array $rows ): array {
		$payloads = array();
		foreach ( $rows as $row ) {
			$payloads[] = $this->row_payload( $row );
		}

		return $payloads;
	}

	/**
	 * One DataViews row.
	 *
	 * @param array<string, mixed> $row Stored row.
	 * @return array<string, mixed>
	 */
	private function row_payload( array $row ): array {
		$id = isset( $row['id'] ) ? absint( $row['id'] ) : 0;

		return array(
			'id'                => $id,
			'url'               => isset( $row['url'] ) ? (string) $row['url'] : '',
			'enabled'           => ! empty( $row['enabled'] ),
			'label'             => isset( $row['label'] ) ? (string) $row['label'] : '',
			'requiredPhrase'    => isset( $row['required_phrase'] ) ? (string) $row['required_phrase'] : '',
			'cssSelector'       => isset( $row['css_selector'] ) ? (string) $row['css_selector'] : '',
			'statusCode'        => isset( $row['status_code'] ) && is_int( $row['status_code'] ) ? $row['status_code'] : null,
			'exactBody'         => ! empty( $row['exact_body'] ),
			'exactSelectedText' => ! empty( $row['exact_selected_text'] ),
			'updateUrlNonce'    => wp_create_nonce( self::update_url_nonce_action( $id ) ),
			'gearNonce'         => wp_create_nonce( self::gear_nonce_action( $id ) ),
			'deleteNonce'       => wp_create_nonce( self::delete_nonce_action( $id ) ),
		);
	}
}
