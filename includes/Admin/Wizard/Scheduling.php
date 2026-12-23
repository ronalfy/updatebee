<?php
/**
 * Setup wizard scheduling mapping.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Wizard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Cron\Days_Schedule;
use UpdateBee\Cron\Updates_Cron;
use UpdateBee\Cron\Wp_Cron_Status;

/**
 * Load one shared update schedule and save it onto core, plugins, and themes.
 */
class Scheduling {

	/**
	 * Allowed update-check frequencies.
	 *
	 * @var array<int, string>
	 */
	public const SCHEDULES = array(
		'hourly',
		'two-hours',
		'three-hours',
		'six-hours',
		'twelve-hours',
		'daily',
		'weekly',
		'two-weeks',
		'monthly',
	);

	/**
	 * Allowed weekday names.
	 *
	 * @var array<int, string>
	 */
	private const WEEKDAYS = array(
		'sunday',
		'monday',
		'tuesday',
		'wednesday',
		'thursday',
		'friday',
		'saturday',
	);

	/**
	 * Payload for the Scheduling screen.
	 *
	 * @return array<string, mixed> Form values, mismatch flag, and cron status.
	 */
	public static function get_screen_data(): array {
		$current = self::current_form();

		return array(
			'scheduling'      => $current['form'],
			'schedulesDiffer' => $current['schedulesDiffer'],
			'wpCronStatus'    => Wp_Cron_Status::get_admin_state(),
		);
	}

	/**
	 * Current Step 2 form values.
	 *
	 * A fresh wizard with no saved cron options starts on the mockup defaults.
	 * When the three saved schedules differ, the plugin schedule is shown.
	 *
	 * @return array{form: array<string, mixed>, schedulesDiffer: bool} Form values and mismatch flag.
	 */
	public static function current_form(): array {
		if ( ! self::has_saved_schedule() ) {
			return array(
				'form'            => self::form_from_options( self::wizard_defaults() ),
				'schedulesDiffer' => false,
			);
		}

		$plugins = Updates_Cron::get_cron_options( Updates_Cron::CONTEXT_PLUGINS );
		$themes  = Updates_Cron::get_cron_options( Updates_Cron::CONTEXT_THEMES );
		$core    = Updates_Cron::get_cron_options( Updates_Cron::CONTEXT_CORE );
		$differ  = ! self::schedules_match( $plugins, $themes ) || ! self::schedules_match( $plugins, $core );

		return array(
			'form'            => self::form_from_options( $plugins ),
			'schedulesDiffer' => $differ,
		);
	}

	/**
	 * Mockup defaults for a wizard that has never saved a schedule.
	 *
	 * @return array<string, mixed> Daily 03:00 on every day.
	 */
	public static function wizard_defaults(): array {
		return array(
			'schedule'   => 'daily',
			'day'        => 'sunday',
			'week'       => '1',
			'start_time' => '03:00',
			'day_num'    => '1',
			'days_list'  => array(),
		);
	}

	/**
	 * Save one schedule onto core, plugins, and themes.
	 *
	 * @param array<string, mixed> $input Posted schedule fields.
	 * @return array<string, mixed>|\WP_Error Saved form values, or an error.
	 */
	public static function save( array $input ) {
		$options = self::sanitize_input( $input );
		if ( is_wp_error( $options ) ) {
			return $options;
		}

		$snapshots = self::capture_snapshots();
		foreach ( Updates_Cron::get_contexts() as $context ) {
			$saved = Updates_Cron::save_cron_options( $context, $options );
			if ( is_wp_error( $saved ) ) {
				$restored = self::restore_snapshots( $snapshots );
				if ( is_wp_error( $restored ) ) {
					return $restored;
				}

				return $saved;
			}
		}

		return self::form_from_options( $options );
	}

	/**
	 * Sanitize posted schedule fields into stored cron options.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>|\WP_Error Options, or an error.
	 */
	public static function sanitize_input( array $input ) {
		$schedule = isset( $input['schedule'] ) ? sanitize_key( (string) $input['schedule'] ) : '';
		if ( ! in_array( $schedule, self::SCHEDULES, true ) ) {
			return new \WP_Error( 'updatebee_wizard_schedule_invalid', __( 'The update schedule could not be saved. Try again.', 'updatebee' ) );
		}

		$start_time = isset( $input['start_time'] ) ? sanitize_text_field( (string) $input['start_time'] ) : '';
		if ( 1 !== preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $start_time ) ) {
			return new \WP_Error( 'updatebee_wizard_schedule_invalid', __( 'The update schedule could not be saved. Try again.', 'updatebee' ) );
		}

		$day = isset( $input['day'] ) ? sanitize_key( (string) $input['day'] ) : 'sunday';
		if ( ! in_array( $day, self::WEEKDAYS, true ) ) {
			$day = 'sunday';
		}

		$week = isset( $input['week'] ) ? sanitize_text_field( (string) $input['week'] ) : '1';
		if ( ! in_array( $week, array( '1', '2' ), true ) ) {
			$week = '1';
		}

		$day_num = isset( $input['day_num'] ) ? (string) absint( $input['day_num'] ) : '1';
		if ( (int) $day_num < 1 || (int) $day_num > 28 ) {
			$day_num = '1';
		}

		$options = Updates_Cron::sanitize_schedule_input(
			array(
				'schedule'   => $schedule,
				'day'        => $day,
				'week'       => $week,
				'start_time' => $start_time,
				'day_num'    => $day_num,
				'days_list'  => isset( $input['days_list'] ) && is_array( $input['days_list'] ) ? $input['days_list'] : array(),
			)
		);

		if ( Days_Schedule::schedule_uses_weekdays( $schedule ) && array() === self::run_days( $options ) ) {
			return new \WP_Error( 'updatebee_wizard_schedule_days', __( 'Choose at least one day for automatic updates.', 'updatebee' ) );
		}

		return $options;
	}

	/**
	 * Convert stored cron options into wizard form values.
	 *
	 * @param array<string, mixed> $options Stored schedule options.
	 * @return array<string, mixed> Form values.
	 */
	public static function form_from_options( array $options ): array {
		$schedule = isset( $options['schedule'] ) ? (string) $options['schedule'] : 'daily';
		$options  = Updates_Cron::normalize_days_list_defaults( $schedule, $options );

		return array(
			'schedule'  => $schedule,
			'day'       => isset( $options['day'] ) ? (string) $options['day'] : 'sunday',
			'week'      => isset( $options['week'] ) ? (string) $options['week'] : '1',
			'startTime' => isset( $options['start_time'] ) ? (string) $options['start_time'] : '03:00',
			'dayNum'    => isset( $options['day_num'] ) ? (string) $options['day_num'] : '1',
			'daysList'  => isset( $options['days_list'] ) && is_array( $options['days_list'] ) ? array_values( $options['days_list'] ) : array(),
		);
	}

	/**
	 * Weekdays when updates are allowed to run.
	 *
	 * Daily storage is an except-list. Sub-daily storage is an allow-list.
	 *
	 * @param array<string, mixed> $options Stored schedule options.
	 * @return array<int, int> Day numbers from 1 (Sunday) to 7 (Saturday).
	 */
	public static function run_days( array $options ): array {
		$schedule  = isset( $options['schedule'] ) ? (string) $options['schedule'] : '';
		$days_list = isset( $options['days_list'] ) && is_array( $options['days_list'] ) ? $options['days_list'] : array();
		$days_list = array_values(
			array_unique(
				array_map(
					static function ( $day ) {
						return absint( $day );
					},
					$days_list
				)
			)
		);

		if ( 'daily' === $schedule ) {
			return array_values( array_diff( array( 1, 2, 3, 4, 5, 6, 7 ), $days_list ) );
		}

		return $days_list;
	}

	/**
	 * Whether any update-check schedule option has been saved.
	 *
	 * @return bool True when at least one context has a stored schedule.
	 */
	private static function has_saved_schedule(): bool {
		foreach ( Updates_Cron::get_contexts() as $context ) {
			$stored = get_site_option( Updates_Cron::get_option_key( $context ), false );
			if ( is_array( $stored ) && isset( $stored['schedule'] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether two stored schedules describe the same run.
	 *
	 * @param array<string, mixed> $left  First schedule.
	 * @param array<string, mixed> $right Second schedule.
	 * @return bool True when the compared fields match.
	 */
	private static function schedules_match( array $left, array $right ): bool {
		$fields = array( 'schedule', 'day', 'week', 'start_time', 'day_num' );
		foreach ( $fields as $field ) {
			$left_value  = isset( $left[ $field ] ) ? (string) $left[ $field ] : '';
			$right_value = isset( $right[ $field ] ) ? (string) $right[ $field ] : '';
			if ( $left_value !== $right_value ) {
				return false;
			}
		}

		$left_days  = isset( $left['days_list'] ) && is_array( $left['days_list'] ) ? array_values( $left['days_list'] ) : array();
		$right_days = isset( $right['days_list'] ) && is_array( $right['days_list'] ) ? array_values( $right['days_list'] ) : array();
		sort( $left_days );
		sort( $right_days );

		return $left_days === $right_days;
	}

	/**
	 * Snapshot the three schedule options and hook queues.
	 *
	 * @return array<string, array{key: string, hook: string, option: mixed, events: array<int, mixed>}> Snapshots keyed by context.
	 */
	private static function capture_snapshots(): array {
		$snapshots = array();
		foreach ( Updates_Cron::get_contexts() as $context ) {
			$key                   = Updates_Cron::get_option_key( $context );
			$hook                  = Updates_Cron::get_cron_hook( $context );
			$snapshots[ $context ] = array(
				'key'    => $key,
				'hook'   => $hook,
				'option' => get_site_option( $key, false ),
				'events' => Updates_Cron::capture_hook_events( $hook ),
			);
		}

		return $snapshots;
	}

	/**
	 * Restore every captured schedule option and hook queue.
	 *
	 * @param array<string, array{key: string, hook: string, option: mixed, events: array<int, mixed>}> $snapshots Captured state.
	 * @return true|\WP_Error True when every snapshot is stored again.
	 */
	private static function restore_snapshots( array $snapshots ) {
		$needs_repair = false;
		foreach ( $snapshots as $snapshot ) {
			$restored = Updates_Cron::restore_saved_hook(
				$snapshot['key'],
				$snapshot['option'],
				$snapshot['hook'],
				$snapshot['events']
			);
			if ( is_wp_error( $restored ) ) {
				$needs_repair = true;
			}
		}

		if ( $needs_repair ) {
			return new \WP_Error( 'updatebee_cron_schedule_needs_repair', __( 'The previous schedule could not be restored. Repair the schedule.', 'updatebee' ) );
		}

		return true;
	}
}
