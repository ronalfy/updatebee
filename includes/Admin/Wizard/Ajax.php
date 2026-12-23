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
		add_action( 'wp_ajax_updatebee_wizard_save_scheduling', array( $this, 'save_scheduling' ) );
		add_action( 'wp_ajax_updatebee_wizard_save_notifications', array( $this, 'save_notifications' ) );
		add_action( 'wp_ajax_updatebee_wizard_save_security', array( $this, 'save_security' ) );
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

		wp_send_json_success( self::screen_data() );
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

		$screen         = self::screen_data();
		$screen['form'] = array_merge(
			$screen['form'],
			Policy::form_from_options( $saved )
		);

		wp_send_json_success(
			array(
				'wizard' => $state,
				'form'   => $screen['form'],
			)
		);
	}

	/**
	 * Save one shared schedule and advance to Notifications.
	 */
	public function save_scheduling(): void {
		$this->guard( 'updatebee-wizard-save-scheduling' );

		$days_list = array();
		if ( isset( $_POST['days_list'] ) && is_array( $_POST['days_list'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			$days_list = map_deep( wp_unslash( $_POST['days_list'] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Values are sanitized in Scheduling::save().
		}

		$input = array(
			'schedule'   => isset( $_POST['schedule'] ) ? sanitize_key( wp_unslash( $_POST['schedule'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'day'        => isset( $_POST['day'] ) ? sanitize_key( wp_unslash( $_POST['day'] ) ) : 'sunday', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'week'       => isset( $_POST['week'] ) ? sanitize_text_field( wp_unslash( $_POST['week'] ) ) : '1', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'start_time' => isset( $_POST['start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['start_time'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'day_num'    => isset( $_POST['day_num'] ) ? sanitize_text_field( wp_unslash( $_POST['day_num'] ) ) : '1', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'days_list'  => $days_list,
		);

		$saved = Scheduling::save( $input );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => $saved->get_error_message(),
				)
			);
		}

		$state = State::set_step( 'notifications' );
		if ( null === $state ) {
			wp_send_json_error(
				array(
					'message' => __( 'The update schedule was saved, but the wizard could not move to the next step.', 'updatebee' ),
				)
			);
		}

		$screen                       = self::screen_data();
		$screen['form']['scheduling'] = $saved;

		wp_send_json_success(
			array(
				'wizard'          => $state,
				'form'            => $screen['form'],
				'schedulesDiffer' => false,
			)
		);
	}

	/**
	 * Save notification choices and advance to Security.
	 */
	public function save_notifications(): void {
		$this->guard( 'updatebee-wizard-save-notifications' );

		$recipients = '';
		if ( isset( $_POST['recipients'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			$raw = wp_unslash( $_POST['recipients'] ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Values are sanitized in Notifications::save().
			if ( is_array( $raw ) ) {
				$recipients = $this->posted_list( 'recipients' );
			} elseif ( is_string( $raw ) ) {
				$recipients = sanitize_text_field( $raw );
			}
		}

		$input = array(
			'core_emails'        => isset( $_POST['core_emails'] ) ? sanitize_text_field( wp_unslash( $_POST['core_emails'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'recipients'         => $recipients,
			'successes'          => isset( $_POST['successes'] ) ? sanitize_text_field( wp_unslash( $_POST['successes'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'success_delivery'   => isset( $_POST['success_delivery'] ) ? sanitize_key( wp_unslash( $_POST['success_delivery'] ) ) : 'immediately', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'failures'           => isset( $_POST['failures'] ) ? sanitize_text_field( wp_unslash( $_POST['failures'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'failure_delivery'   => isset( $_POST['failure_delivery'] ) ? sanitize_key( wp_unslash( $_POST['failure_delivery'] ) ) : 'immediately', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'fatals'             => isset( $_POST['fatals'] ) ? sanitize_text_field( wp_unslash( $_POST['fatals'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'available'          => isset( $_POST['available'] ) ? sanitize_text_field( wp_unslash( $_POST['available'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'available_delivery' => isset( $_POST['available_delivery'] ) ? sanitize_key( wp_unslash( $_POST['available_delivery'] ) ) : 'weekly', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
		);

		$saved = Notifications::save( $input );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => $saved->get_error_message(),
				)
			);
		}

		$state = State::set_step( 'security' );
		if ( null === $state ) {
			wp_send_json_error(
				array(
					'message' => __( 'The notification settings were saved, but the wizard could not move to the next step.', 'updatebee' ),
				)
			);
		}

		$screen                          = self::screen_data();
		$screen['form']['notifications'] = $saved;

		wp_send_json_success(
			array(
				'wizard'           => $state,
				'form'             => $screen['form'],
				'recipientsDiffer' => false,
			)
		);
	}

	/**
	 * Save security choices. The wizard stays on Security until Finish completes it.
	 */
	public function save_security(): void {
		$this->guard( 'updatebee-wizard-save-security' );

		$scan_days = array();
		if ( isset( $_POST['scan_days_list'] ) && is_array( $_POST['scan_days_list'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			$scan_days = map_deep( wp_unslash( $_POST['scan_days_list'] ), 'sanitize_text_field' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Values are sanitized in Security::save().
		}

		$keywords = '';
		if ( isset( $_POST['keywords'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			$keywords = sanitize_textarea_field( wp_unslash( $_POST['keywords'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
		}

		$input = array(
			'delay_updates'    => isset( $_POST['delay_updates'] ) ? sanitize_text_field( wp_unslash( $_POST['delay_updates'] ) ) : '0', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'keywords_enabled' => isset( $_POST['keywords_enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['keywords_enabled'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'keywords'         => $keywords,
			'scan_enabled'     => isset( $_POST['scan_enabled'] ) ? sanitize_text_field( wp_unslash( $_POST['scan_enabled'] ) ) : '', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'scan_start_time'  => isset( $_POST['scan_start_time'] ) ? sanitize_text_field( wp_unslash( $_POST['scan_start_time'] ) ) : '00:00', // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Guard already checked the nonce.
			'scan_days_list'   => $scan_days,
		);

		$saved = Security::save( $input );
		if ( is_wp_error( $saved ) ) {
			wp_send_json_error(
				array(
					'message' => $saved->get_error_message(),
				)
			);
		}

		$screen                     = self::screen_data();
		$screen['form']['security'] = $saved;

		wp_send_json_success(
			array(
				'wizard' => State::get(),
				'form'   => $screen['form'],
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
					'message' => __( 'The wizard could not be exited. Try again.', 'updatebee' ),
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
	 * Finish the wizard after the Security step.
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
	 * Combined policy, scheduling, notification, and security payload for the wizard.
	 *
	 * @return array<string, mixed> Screen data.
	 */
	private static function screen_data(): array {
		$policy        = Policy::get_screen_data();
		$scheduling    = Scheduling::get_screen_data();
		$notifications = Notifications::get_screen_data();
		$security      = Security::get_screen_data();

		$policy['form']['scheduling']    = $scheduling['scheduling'];
		$policy['form']['notifications'] = $notifications['notifications'];
		$policy['form']['security']      = $security['security'];
		$policy['schedulesDiffer']       = $scheduling['schedulesDiffer'];
		$policy['wpCronStatus']          = $scheduling['wpCronStatus'];
		$policy['recipientsDiffer']      = $notifications['recipientsDiffer'];

		return $policy;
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
