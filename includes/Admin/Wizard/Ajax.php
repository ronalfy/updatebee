<?php
/**
 * Setup wizard Ajax handlers.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Wizard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Admin\Feature_Visibility;
use UpdateBee\Functions;

/**
 * Load, save, skip, and advance the setup wizard.
 */
class Ajax {

	/**
	 * Register Ajax actions.
	 */
	public function run(): void {
		add_action( 'wp_ajax_updatebee_wizard_load', array( $this, 'load' ) );
		add_action( 'wp_ajax_updatebee_wizard_save_policy', array( $this, 'save_policy' ) );
		add_action( 'wp_ajax_updatebee_wizard_set_step', array( $this, 'set_step' ) );
		add_action( 'wp_ajax_updatebee_wizard_skip', array( $this, 'skip' ) );
		add_action( 'wp_ajax_updatebee_wizard_complete', array( $this, 'complete' ) );
	}

	/**
	 * Return Step 1 data and wizard progress.
	 */
	public function load(): void {
		$this->guard( 'updatebee-wizard-load' );

		if ( ! State::is_in_progress() ) {
			State::start( State::get()['step'] );
		}

		wp_send_json_success( Policy::get_screen_data() );
	}

	/**
	 * Save Update Policy choices and advance to Scheduling.
	 */
	public function save_policy(): void {
		$this->guard( 'updatebee-wizard-save-policy' );

		$input = array(
			'policy'       => isset( $_POST['policy'] ) ? sanitize_key( wp_unslash( $_POST['policy'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'core'         => isset( $_POST['core'] ) ? sanitize_key( wp_unslash( $_POST['core'] ) ) : 'minor', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'plugins'      => $this->posted_list( 'plugins' ),
			'themes'       => $this->posted_list( 'themes' ),
			'translations' => isset( $_POST['translations'] ) ? sanitize_text_field( wp_unslash( $_POST['translations'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
		);

		$saved = Policy::save( $input );
		if ( null === $saved ) {
			wp_send_json_error(
				array(
					'message' => __( 'The update policy could not be saved. Try again.', 'updatebee' ),
				)
			);
		}

		$state = State::set_step( 'scheduling' );
		if ( null === $state ) {
			wp_send_json_error(
				array(
					'message' => __( 'The update policy was saved, but the wizard could not move to the next step.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'wizard' => $state,
				'form'   => Policy::form_from_options( $saved ),
			)
		);
	}

	/**
	 * Persist the current wizard step.
	 */
	public function set_step(): void {
		$this->guard( 'updatebee-wizard-set-step' );

		$step  = isset( $_POST['step'] ) ? sanitize_key( wp_unslash( $_POST['step'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
		$state = State::set_step( $step );
		if ( null === $state ) {
			wp_send_json_error(
				array(
					'message' => __( 'The wizard step could not be saved. Try again.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'wizard' => $state,
			)
		);
	}

	/**
	 * Skip the wizard without changing unsaved choices.
	 */
	public function skip(): void {
		$this->guard( 'updatebee-wizard-skip' );

		$state = State::skip();
		if ( null === $state ) {
			wp_send_json_error(
				array(
					'message' => __( 'The wizard could not be skipped. Try again.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'wizard'      => $state,
				'redirectUrl' => Functions::get_settings_url( Feature_Visibility::get_default_tab() ),
			)
		);
	}

	/**
	 * Finish the wizard after the last placeholder step.
	 */
	public function complete(): void {
		$this->guard( 'updatebee-wizard-complete' );

		$state = State::complete();
		if ( null === $state ) {
			wp_send_json_error(
				array(
					'message' => __( 'The wizard could not be finished. Try again.', 'updatebee' ),
				)
			);
		}

		wp_send_json_success(
			array(
				'wizard'      => $state,
				'redirectUrl' => Functions::get_settings_url( Feature_Visibility::get_default_tab() ),
			)
		);
	}

	/**
	 * Capability and nonce check.
	 *
	 * @param string $nonce_action Nonce action.
	 */
	private function guard( string $nonce_action ): void {
		if ( ! Functions::can_access_options() ) {
			wp_send_json_error();
		}

		check_ajax_referer( $nonce_action, 'nonce' );
	}

	/**
	 * Read a posted list of strings.
	 *
	 * @param string $key POST key.
	 * @return array<int, string> Unslashed values.
	 */
	private function posted_list( string $key ): array {
		if ( ! isset( $_POST[ $key ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			return array();
		}

		$raw = wp_unslash( $_POST[ $key ] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Values are sanitized in Policy::save().
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$list = array();
		foreach ( $raw as $value ) {
			if ( is_string( $value ) ) {
				$list[] = $value;
			}
		}

		return $list;
	}
}
