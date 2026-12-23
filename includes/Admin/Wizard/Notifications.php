<?php
/**
 * Setup wizard notification mapping.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Wizard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Cron\Schedules;
use UpdateBee\Cron\Updates_Cron;
use UpdateBee\Emails\Email_Failures;
use UpdateBee\Emails\Email_Successes;
use UpdateBee\Emails\Email_Updates_Available;
use UpdateBee\Options;
use UpdateBee\Updates\Fatal_Detection;
use UpdateBee\Updates\Init as Updates_Init;

/**
 * Load and save the shared wizard notification choices.
 */
class Notifications {

	/**
	 * Failure delivery choices shown in the wizard.
	 *
	 * @var array<int, string>
	 */
	public const FAILURE_DELIVERIES = array(
		'immediately',
		'daily',
		'weekly',
	);

	/**
	 * Available-update delivery choices shown in the wizard.
	 *
	 * @var array<int, string>
	 */
	public const AVAILABLE_DELIVERIES = array(
		'daily',
		'weekly',
	);

	/**
	 * Payload for the Notifications screen.
	 *
	 * @return array<string, mixed> Form values and mismatch flag.
	 */
	public static function get_screen_data(): array {
		$current = self::current_form();

		return array(
			'notifications'    => $current['form'],
			'recipientsDiffer' => $current['recipientsDiffer'],
		);
	}

	/**
	 * Current Step 3 form values.
	 *
	 * A first-run wizard with no saved report options starts on plugin defaults,
	 * except WordPress core emails, which start Off. Those defaults stay in
	 * place after Policy writes updatebee_options, until notification choices
	 * are saved. Existing sites load stored core and fatal settings even when
	 * report rows have never been written.
	 *
	 * @return array{form: array<string, mixed>, recipientsDiffer: bool} Form values and mismatch flag.
	 */
	public static function current_form(): array {
		if ( self::should_use_wizard_defaults() ) {
			return array(
				'form'             => self::wizard_defaults(),
				'recipientsDiffer' => false,
			);
		}

		$success   = Email_Successes::get_options();
		$failure   = Email_Failures::get_options();
		$available = Email_Updates_Available::get_options();
		$lists     = array(
			self::sanitize_email_list( $success['to_field'] ?? array() ),
			self::sanitize_email_list( $failure['to_field'] ?? array() ),
			self::sanitize_email_list( $available['to_field'] ?? array() ),
			self::sanitize_email_list( Options::get_options( 'fatal_email_recipients' ) ),
		);
		$chosen    = self::first_non_empty_list( $lists );
		$differ    = self::lists_differ( $lists );

		if ( array() === $chosen ) {
			$chosen = self::admin_email_list();
		}

		return array(
			'form'             => array(
				'coreEmails'        => Updates_Init::core_emails_enabled(),
				'recipients'        => $chosen,
				'successes'         => Email_Successes::is_enabled( $success ),
				'successDelivery'   => self::report_delivery_from_options( $success ),
				'failures'          => Email_Failures::is_enabled( $failure ),
				'failureDelivery'   => self::report_delivery_from_options( $failure ),
				'fatals'            => Fatal_Detection::is_enabled(),
				'available'         => Email_Updates_Available::is_enabled( $available ),
				'availableDelivery' => self::available_delivery_from_options( $available ),
			),
			'recipientsDiffer' => $differ,
		);
	}

	/**
	 * Wizard defaults when a fresh install has never saved notification settings.
	 *
	 * @return array<string, mixed> Form values.
	 */
	public static function wizard_defaults(): array {
		return array(
			'coreEmails'        => false,
			'recipients'        => self::admin_email_list(),
			'successes'         => false,
			'successDelivery'   => 'immediately',
			'failures'          => false,
			'failureDelivery'   => 'immediately',
			'fatals'            => true,
			'available'         => false,
			'availableDelivery' => 'weekly',
		);
	}

	/**
	 * Save the shared notification choices.
	 *
	 * @param array<string, mixed> $input Posted notification fields.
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

		return self::current_form()['form'];
	}

	/**
	 * Sanitize posted notification fields.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>|\WP_Error Clean values, or an error.
	 */
	public static function sanitize_input( array $input ) {
		$core_emails        = self::is_truthy( $input['core_emails'] ?? false );
		$successes          = self::is_truthy( $input['successes'] ?? false );
		$failures           = self::is_truthy( $input['failures'] ?? false );
		$fatals             = self::is_truthy( $input['fatals'] ?? false );
		$available          = self::is_truthy( $input['available'] ?? false );
		$success_delivery   = isset( $input['success_delivery'] ) ? sanitize_key( (string) $input['success_delivery'] ) : 'immediately';
		$failure_delivery   = isset( $input['failure_delivery'] ) ? sanitize_key( (string) $input['failure_delivery'] ) : 'immediately';
		$available_delivery = isset( $input['available_delivery'] ) ? sanitize_key( (string) $input['available_delivery'] ) : 'weekly';
		$recipients         = self::parse_recipients( $input['recipients'] ?? array() );

		if ( is_wp_error( $recipients ) ) {
			return $recipients;
		}

		if ( ! in_array( $success_delivery, self::FAILURE_DELIVERIES, true ) ) {
			$success_delivery = 'immediately';
		}

		if ( ! in_array( $failure_delivery, self::FAILURE_DELIVERIES, true ) ) {
			$failure_delivery = 'immediately';
		}

		if ( ! in_array( $available_delivery, self::AVAILABLE_DELIVERIES, true ) ) {
			$available_delivery = 'weekly';
		}

		if ( ( $successes || $failures || $fatals || $available ) && array() === $recipients ) {
			return new \WP_Error( 'updatebee_wizard_notifications_recipients', __( 'Enter at least one email address for UpdateBee notifications.', 'updatebee' ) );
		}

		return array(
			'core_emails'        => $core_emails,
			'recipients'         => $recipients,
			'successes'          => $successes,
			'success_delivery'   => $success_delivery,
			'failures'           => $failures,
			'failure_delivery'   => $failure_delivery,
			'fatals'             => $fatals,
			'available'          => $available,
			'available_delivery' => $available_delivery,
		);
	}

	/**
	 * Convert a stored success or failure report into a wizard delivery slug.
	 *
	 * @param array<string, mixed> $options Report options.
	 * @return string immediately, daily, or weekly.
	 */
	public static function report_delivery_from_options( array $options ): string {
		$send_schedule = isset( $options['send_schedule'] ) ? (string) $options['send_schedule'] : 'none';
		if ( 'immediately' === $send_schedule ) {
			return 'immediately';
		}

		if ( 'custom' === $send_schedule ) {
			$schedule = isset( $options['schedule'] ) ? (string) $options['schedule'] : '';
			return 'weekly' === $schedule ? 'weekly' : 'daily';
		}

		return 'immediately';
	}

	/**
	 * Convert a stored available-updates report into a wizard delivery slug.
	 *
	 * @param array<string, mixed> $options Available-updates report options.
	 * @return string daily or weekly.
	 */
	public static function available_delivery_from_options( array $options ): string {
		$schedule = isset( $options['schedule'] ) ? (string) $options['schedule'] : '';

		return 'daily' === $schedule ? 'daily' : 'weekly';
	}

	/**
	 * Write core, fatal, and report settings.
	 *
	 * @param array<string, mixed> $clean Sanitized input.
	 * @return true|\WP_Error True on success.
	 */
	private static function write_settings( array $clean ) {
		$updated = Options::update_options(
			'enable_core_emails',
			array(
				'enable_core_emails' => (bool) $clean['core_emails'],
			)
		);
		if ( null === $updated ) {
			return self::save_failed();
		}

		$updated = Options::update_options(
			'fatal_error_detection',
			array(
				'fatal_error_detection' => (bool) $clean['fatals'],
			)
		);
		if ( null === $updated ) {
			return self::save_failed();
		}

		$updated = Options::update_options( 'fatal_email_recipients', $clean['recipients'] );
		if ( null === $updated ) {
			return self::save_failed();
		}

		$success_map = self::report_schedule_for_delivery(
			(bool) $clean['successes'],
			(string) $clean['success_delivery']
		);
		$success     = self::write_report(
			Email_Successes::OPTIONS_KEY,
			Email_Successes::CRON_HOOK,
			Email_Successes::get_options(),
			$clean['recipients'],
			$success_map['send_schedule'],
			$success_map['schedule']
		);
		if ( is_wp_error( $success ) ) {
			return $success;
		}

		$failure_map = self::report_schedule_for_delivery(
			(bool) $clean['failures'],
			(string) $clean['failure_delivery']
		);
		$failure     = self::write_report(
			Email_Failures::OPTIONS_KEY,
			Email_Failures::CRON_HOOK,
			Email_Failures::get_options(),
			$clean['recipients'],
			$failure_map['send_schedule'],
			$failure_map['schedule']
		);
		if ( is_wp_error( $failure ) ) {
			return $failure;
		}

		$available_map = self::report_schedule_for_delivery(
			(bool) $clean['available'],
			(string) $clean['available_delivery']
		);

		return self::write_report(
			Email_Updates_Available::OPTIONS_KEY,
			Email_Updates_Available::CRON_HOOK,
			Email_Updates_Available::get_options(),
			$clean['recipients'],
			$available_map['send_schedule'],
			$available_map['schedule']
		);
	}

	/**
	 * Map a wizard toggle and delivery onto report schedule fields.
	 *
	 * @param bool   $enabled  Whether the report is on.
	 * @param string $delivery Wizard delivery slug.
	 * @return array{send_schedule: string, schedule: string|null} Stored schedule fields.
	 */
	private static function report_schedule_for_delivery( bool $enabled, string $delivery ): array {
		if ( ! $enabled ) {
			return array(
				'send_schedule' => 'none',
				'schedule'      => null,
			);
		}

		if ( 'immediately' === $delivery ) {
			return array(
				'send_schedule' => 'immediately',
				'schedule'      => null,
			);
		}

		return array(
			'send_schedule' => 'custom',
			'schedule'      => $delivery,
		);
	}

	/**
	 * Persist one report option and its cron hook.
	 *
	 * @param string               $option_key    Site option key.
	 * @param string               $cron_hook     Cron hook.
	 * @param array<string, mixed> $current       Current merged options.
	 * @param array<int, string>   $recipients    Shared recipients.
	 * @param string               $send_schedule Report send schedule.
	 * @param string|null          $schedule      Digest frequency, or null to keep the stored value.
	 * @return true|\WP_Error True on success.
	 */
	private static function write_report( string $option_key, string $cron_hook, array $current, array $recipients, string $send_schedule, $schedule ) {
		$current['to_field']      = $recipients;
		$current['send_schedule'] = $send_schedule;
		if ( is_string( $schedule ) && '' !== $schedule ) {
			$current['schedule'] = $schedule;
		}

		if ( ! self::persist_option( $option_key, $current ) ) {
			return self::save_failed();
		}

		wp_clear_scheduled_hook( $cron_hook );
		if ( 'custom' === $send_schedule && ! Schedules::set_cron_events( $current, $cron_hook ) ) {
			return self::save_failed();
		}

		return true;
	}

	/**
	 * Whether the Notifications screen should start on wizard defaults.
	 *
	 * @return bool True when notification choices have not been saved yet.
	 */
	private static function should_use_wizard_defaults(): bool {
		if ( self::has_saved_reports() ) {
			return false;
		}

		if ( State::is_fresh_install() ) {
			return true;
		}

		return State::is_in_progress() && State::started_fresh();
	}

	/**
	 * Whether any success, failure, or available-update option has been saved.
	 *
	 * @return bool True when at least one report option is stored.
	 */
	private static function has_saved_reports(): bool {
		$keys = array(
			Email_Successes::OPTIONS_KEY,
			Email_Failures::OPTIONS_KEY,
			Email_Updates_Available::OPTIONS_KEY,
		);

		foreach ( $keys as $key ) {
			$stored = get_site_option( $key, false );
			if ( is_array( $stored ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Parse and validate recipient input.
	 *
	 * @param mixed $raw Posted recipients.
	 * @return array<int, string>|\WP_Error Valid unique emails, or an error.
	 */
	private static function parse_recipients( $raw ) {
		$parts = array();
		if ( is_string( $raw ) ) {
			$parts = preg_split( '/\s*,\s*/', $raw );
			if ( ! is_array( $parts ) ) {
				$parts = array();
			}
		} elseif ( is_array( $raw ) ) {
			$parts = $raw;
		}

		$invalid = false;
		$emails  = array();
		foreach ( $parts as $part ) {
			if ( ! is_string( $part ) && ! is_numeric( $part ) ) {
				continue;
			}

			$candidate = trim( (string) $part );
			if ( '' === $candidate ) {
				continue;
			}

			$email = sanitize_email( $candidate );
			if ( ! is_email( $email ) ) {
				$invalid = true;
				continue;
			}

			$emails[] = $email;
		}

		if ( $invalid ) {
			return new \WP_Error( 'updatebee_wizard_notifications_invalid', __( 'One or more email addresses are invalid.', 'updatebee' ) );
		}

		return array_values( array_unique( $emails ) );
	}

	/**
	 * Sanitize a stored email list.
	 *
	 * @param mixed $value Stored recipients.
	 * @return array<int, string> Valid unique emails.
	 */
	private static function sanitize_email_list( $value ): array {
		if ( ! is_array( $value ) ) {
			return array();
		}

		$emails = array();
		foreach ( $value as $email ) {
			if ( ! is_string( $email ) ) {
				continue;
			}

			$email = sanitize_email( $email );
			if ( is_email( $email ) ) {
				$emails[] = $email;
			}
		}

		return array_values( array_unique( $emails ) );
	}

	/**
	 * First stored recipient list that is not empty.
	 *
	 * @param array<int, array<int, string>> $lists Recipient lists in display order.
	 * @return array<int, string> Chosen list.
	 */
	private static function first_non_empty_list( array $lists ): array {
		foreach ( $lists as $list ) {
			if ( array() !== $list ) {
				return $list;
			}
		}

		return array();
	}

	/**
	 * Whether stored recipient lists are not all the same.
	 *
	 * Empty lists are ignored so a never-configured type does not count as a mismatch.
	 *
	 * @param array<int, array<int, string>> $lists Recipient lists.
	 * @return bool True when two non-empty lists differ.
	 */
	private static function lists_differ( array $lists ): bool {
		$normalized = array();
		foreach ( $lists as $list ) {
			if ( array() === $list ) {
				continue;
			}

			$copy = $list;
			sort( $copy );
			$normalized[] = $copy;
		}

		if ( count( $normalized ) < 2 ) {
			return false;
		}

		$first = $normalized[0];
		foreach ( $normalized as $list ) {
			if ( $list !== $first ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Site admin email as a one-item list.
	 *
	 * @return array<int, string> Admin email, or an empty list.
	 */
	private static function admin_email_list(): array {
		$admin_email = sanitize_email( (string) get_site_option( 'admin_email' ) );
		if ( is_email( $admin_email ) ) {
			return array( $admin_email );
		}

		return array();
	}

	/**
	 * Snapshot plugin options, report options, and report cron hooks.
	 *
	 * @return array<string, mixed> Captured state.
	 */
	private static function capture_snapshots(): array {
		$reports = array();
		foreach ( self::report_targets() as $target ) {
			$reports[] = array(
				'key'    => $target['key'],
				'hook'   => $target['hook'],
				'option' => get_site_option( $target['key'], false ),
				'events' => Updates_Cron::capture_hook_events( $target['hook'] ),
			);
		}

		return array(
			'options' => get_site_option( Options::OPTIONS_KEY, false ),
			'reports' => $reports,
		);
	}

	/**
	 * Restore every captured notification setting.
	 *
	 * @param array<string, mixed> $snapshots Captured state.
	 * @return true|\WP_Error True when every snapshot is stored again.
	 */
	private static function restore_snapshots( array $snapshots ) {
		$needs_repair = false;
		$options      = $snapshots['options'] ?? false;
		if ( ! Updates_Cron::restore_site_option( Options::OPTIONS_KEY, $options ) ) {
			$needs_repair = true;
		}

		Options::flush_cache();

		$reports = isset( $snapshots['reports'] ) && is_array( $snapshots['reports'] ) ? $snapshots['reports'] : array();
		foreach ( $reports as $report ) {
			if ( ! is_array( $report ) ) {
				continue;
			}

			$restored = Updates_Cron::restore_saved_hook(
				(string) ( $report['key'] ?? '' ),
				$report['option'] ?? false,
				(string) ( $report['hook'] ?? '' ),
				isset( $report['events'] ) && is_array( $report['events'] ) ? $report['events'] : array()
			);
			if ( is_wp_error( $restored ) ) {
				$needs_repair = true;
			}
		}

		if ( $needs_repair ) {
			return new \WP_Error( 'updatebee_wizard_notifications_needs_repair', __( 'The previous notification settings could not be restored. Check the Emails tab.', 'updatebee' ) );
		}

		return true;
	}

	/**
	 * Report option keys and cron hooks.
	 *
	 * @return array<int, array{key: string, hook: string}> Report targets.
	 */
	private static function report_targets(): array {
		return array(
			array(
				'key'  => Email_Successes::OPTIONS_KEY,
				'hook' => Email_Successes::CRON_HOOK,
			),
			array(
				'key'  => Email_Failures::OPTIONS_KEY,
				'hook' => Email_Failures::CRON_HOOK,
			),
			array(
				'key'  => Email_Updates_Available::OPTIONS_KEY,
				'hook' => Email_Updates_Available::CRON_HOOK,
			),
		);
	}

	/**
	 * Write a site option, treating an unchanged value as success.
	 *
	 * @param string $key   Site option key.
	 * @param mixed  $value Value to store.
	 * @return bool True when the value is stored.
	 */
	private static function persist_option( string $key, $value ): bool {
		$saved = update_site_option( $key, $value );
		if ( $saved ) {
			return true;
		}

		return get_site_option( $key, false ) === $value;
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
	 * Ordinary notification save failure.
	 *
	 * @return \WP_Error Save error.
	 */
	private static function save_failed(): \WP_Error {
		return new \WP_Error( 'updatebee_wizard_notifications_failed', __( 'The notification settings could not be saved. Try again.', 'updatebee' ) );
	}
}
