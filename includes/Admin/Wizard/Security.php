<?php
/**
 * Setup wizard security mapping.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Wizard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Cron\Updates_Cron;
use UpdateBee\Cron\Vulnerability_Scan;
use UpdateBee\Options;
use UpdateBee\Updates\Upgrade_Notice_Keywords;
use UpdateBee\Updates\Vulnerability;

/**
 * Load and save the wizard delay, keyword, and scan choices.
 */
class Security {

	/**
	 * Payload for the Security screen.
	 *
	 * @return array<string, mixed> Form values.
	 */
	public static function get_screen_data(): array {
		return array(
			'security' => self::current_form(),
		);
	}

	/**
	 * Current Step 4 form values from Advanced settings.
	 *
	 * Plugin defaults are delay 0, keywords Off with the default list, and
	 * scanning Off at 00:00 every day.
	 *
	 * @return array<string, mixed> Form values.
	 */
	public static function current_form(): array {
		$keywords = Options::get_options( 'upgrade_notice_keywords' );
		if ( ! is_string( $keywords ) ) {
			$keywords = '';
		}

		return array(
			'delayUpdates'    => absint( Options::get_options( 'delay_updates' ) ),
			'keywordsEnabled' => Upgrade_Notice_Keywords::is_enabled(),
			'keywords'        => $keywords,
			'scanEnabled'     => Vulnerability::is_enabled(),
			'scanStartTime'   => Vulnerability::start_time(),
			'scanDaysList'    => Vulnerability::days_list(),
		);
	}

	/**
	 * Save delay, keywords, and scanning.
	 *
	 * Alert emails, Slack/Discord, and trigger-update-cron stay unchanged.
	 *
	 * @param array<string, mixed> $input Posted security fields.
	 * @return array<string, mixed>|\WP_Error Saved form values, or an error.
	 */
	public static function save( array $input ) {
		$clean = self::sanitize_input( $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		$snapshots = self::capture_snapshots();
		$saved     = self::write_settings( $clean );
		if ( is_wp_error( $saved ) ) {
			$restored = self::restore_snapshots( $snapshots );
			if ( is_wp_error( $restored ) ) {
				return $restored;
			}

			return $saved;
		}

		Options::flush_cache();

		return self::current_form();
	}

	/**
	 * Sanitize posted security fields.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>|\WP_Error Clean values, or an error.
	 */
	public static function sanitize_input( array $input ) {
		$delay            = absint( $input['delay_updates'] ?? 0 );
		$keywords_enabled = self::is_truthy( $input['keywords_enabled'] ?? false );
		$keywords         = Upgrade_Notice_Keywords::sanitize( $input['keywords'] ?? '' );
		$scan_enabled     = self::is_truthy( $input['scan_enabled'] ?? false );
		$scan_start_time  = isset( $input['scan_start_time'] ) ? (string) $input['scan_start_time'] : '00:00';
		$sanitized_time   = Vulnerability::sanitize_start_time( $scan_start_time );
		$scan_days        = isset( $input['scan_days_list'] ) && is_array( $input['scan_days_list'] ) ? $input['scan_days_list'] : array();
		$scan_days        = Vulnerability::sanitize_days_list( $scan_days );

		if ( null === $sanitized_time ) {
			$sanitized_time = '00:00';
		}

		if ( $keywords_enabled && '' === $keywords ) {
			return new \WP_Error( 'updatebee_wizard_security_keywords', __( 'Enter at least one security keyword.', 'updatebee' ) );
		}

		if ( $scan_enabled && array() === $scan_days ) {
			return new \WP_Error( 'updatebee_wizard_security_scan_days', __( 'Choose at least one day for security scanning.', 'updatebee' ) );
		}

		return array(
			'delay_updates'    => $delay,
			'keywords_enabled' => $keywords_enabled,
			'keywords'         => $keywords,
			'scan_enabled'     => $scan_enabled,
			'scan_start_time'  => $sanitized_time,
			'scan_days_list'   => $scan_days,
		);
	}

	/**
	 * Write delay, keyword, and scan settings.
	 *
	 * @param array<string, mixed> $clean Sanitized input.
	 * @return true|\WP_Error True on success.
	 */
	private static function write_settings( array $clean ) {
		$writes = array(
			'delay_updates'                   => $clean['delay_updates'],
			'upgrade_notice_keywords_enabled' => (bool) $clean['keywords_enabled'],
			'upgrade_notice_keywords'         => (string) $clean['keywords'],
			'vulnerability_scan_enabled'      => (bool) $clean['scan_enabled'],
			'vulnerability_scan_start_time'   => (string) $clean['scan_start_time'],
			'vulnerability_scan_days_list'    => $clean['scan_days_list'],
		);

		foreach ( $writes as $key => $value ) {
			$updated = Options::update_options(
				$key,
				array(
					$key => $value,
				)
			);
			if ( null === $updated ) {
				return self::save_failed();
			}
		}

		Vulnerability_Scan::reschedule();

		return true;
	}

	/**
	 * Snapshot plugin options and the scan cron hook.
	 *
	 * @return array<string, mixed> Captured state.
	 */
	private static function capture_snapshots(): array {
		return array(
			'options' => get_site_option( Options::OPTIONS_KEY, false ),
			'events'  => Updates_Cron::capture_hook_events( Vulnerability_Scan::HOOK ),
		);
	}

	/**
	 * Restore the captured security settings.
	 *
	 * @param array<string, mixed> $snapshots Captured state.
	 * @return true|\WP_Error True when the snapshot is stored again.
	 */
	private static function restore_snapshots( array $snapshots ) {
		$restored = Updates_Cron::restore_saved_hook(
			Options::OPTIONS_KEY,
			$snapshots['options'] ?? false,
			Vulnerability_Scan::HOOK,
			isset( $snapshots['events'] ) && is_array( $snapshots['events'] ) ? $snapshots['events'] : array()
		);

		Options::flush_cache();

		if ( is_wp_error( $restored ) ) {
			return new \WP_Error( 'updatebee_wizard_security_needs_repair', __( 'The previous security settings could not be restored. Check the Advanced tab.', 'updatebee' ) );
		}

		return true;
	}

	/**
	 * Whether a posted flag is on.
	 *
	 * @param mixed $value Posted value.
	 * @return bool True when the flag is enabled.
	 */
	private static function is_truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( is_int( $value ) || is_float( $value ) ) {
			return 1 === (int) $value;
		}

		if ( ! is_string( $value ) ) {
			return false;
		}

		return in_array( strtolower( $value ), array( '1', 'true', 'on', 'yes' ), true );
	}

	/**
	 * Ordinary security save failure.
	 *
	 * @return \WP_Error Save error.
	 */
	private static function save_failed(): \WP_Error {
		return new \WP_Error( 'updatebee_wizard_security_failed', __( 'The security settings could not be saved. Try again.', 'updatebee' ) );
	}
}
