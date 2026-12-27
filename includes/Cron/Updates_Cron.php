<?php
/**
 * WordPress update check cron schedules (plugins, themes, core).
 *
 * @package updatebee
 */

namespace UpdateBee\Cron;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Admin\Cron_Ajax;

/**
 * Per-context update cron options and rescheduling.
 */
class Updates_Cron {

	public const CONTEXT_PLUGINS = 'plugins';
	public const CONTEXT_THEMES  = 'themes';
	public const CONTEXT_CORE    = 'core';

	public const NONCE_ACTION = 'updatebee-save-cron-schedules';

	/**
	 * Context slug to internal context key.
	 *
	 * @var array<string, string>
	 */
	private const SLUG_TO_CONTEXT = array(
		'plugin_updates' => self::CONTEXT_PLUGINS,
		'theme_updates'  => self::CONTEXT_THEMES,
		'core_updates'   => self::CONTEXT_CORE,
	);

	/**
	 * Register hooks and AJAX.
	 */
	public function run(): void {
		$cron_ajax = new Cron_Ajax();
		$cron_ajax->run();

		$days_schedule = new Days_Schedule();
		$days_schedule->run();

		add_action( 'init', array( self::class, 'sync_saved_schedules' ), 20 );
	}

	/**
	 * Resolve ajax slug to context.
	 *
	 * @param string $slug plugin_updates|theme_updates|core_updates.
	 * @return string|null Internal context or null.
	 */
	public static function context_from_slug( string $slug ): ?string {
		return self::SLUG_TO_CONTEXT[ $slug ] ?? null;
	}

	/**
	 * Valid internal contexts.
	 *
	 * @return string[]
	 */
	public static function get_contexts(): array {
		return array(
			self::CONTEXT_PLUGINS,
			self::CONTEXT_THEMES,
			self::CONTEXT_CORE,
		);
	}

	/**
	 * Site option key for a context.
	 *
	 * @param string $context plugins|themes|core.
	 */
	public static function get_option_key( string $context ): string {
		switch ( $context ) {
			case self::CONTEXT_PLUGINS:
				return 'updatebee_plugin_cron_schedule';
			case self::CONTEXT_THEMES:
				return 'updatebee_theme_cron_schedule';
			case self::CONTEXT_CORE:
				return 'updatebee_core_cron_schedule';
			default:
				return '';
		}
	}

	/**
	 * WordPress cron hook for a context.
	 *
	 * @param string $context plugins|themes|core.
	 */
	public static function get_cron_hook( string $context ): string {
		switch ( $context ) {
			case self::CONTEXT_PLUGINS:
				return 'wp_update_plugins';
			case self::CONTEXT_THEMES:
				return 'wp_update_themes';
			case self::CONTEXT_CORE:
				return 'wp_version_check';
			default:
				return '';
		}
	}

	/**
	 * Default schedule option shape.
	 *
	 * @return array<string, mixed>
	 */
	public static function get_cron_defaults(): array {
		return array(
			'schedule'   => 'twelve-hours',
			'day'        => 'sunday',
			'week'       => '1',
			'start_time' => '00:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
	}

	/**
	 * Normalize days_list defaults for a schedule.
	 *
	 * @param string               $schedule Schedule slug.
	 * @param array<string, mixed> $options  Options array.
	 * @return array<string, mixed>
	 */
	public static function normalize_days_list_defaults( string $schedule, array $options ): array {
		if ( ! isset( $options['days_list'] ) || ! is_array( $options['days_list'] ) ) {
			if ( 'daily' === $schedule ) {
				$options['days_list'] = array();
			} else {
				$options['days_list'] = array( 1, 2, 3, 4, 5, 6, 7 );
			}
		}

		$options['days_list'] = array_values(
			array_unique(
				array_map(
					static function ( $day ) {
						return absint( $day );
					},
					$options['days_list']
				)
			)
		);

		return $options;
	}

	/**
	 * Whether a schedule option has been stored for a context.
	 *
	 * @param string $context plugins|themes|core.
	 * @return bool True when a schedule array is stored.
	 */
	public static function has_saved_schedule( string $context ): bool {
		$key    = self::get_option_key( $context );
		$stored = '' !== $key ? get_site_option( $key, false ) : false;

		return is_array( $stored ) && isset( $stored['schedule'] );
	}

	/**
	 * Retrieve saved cron options for a context.
	 *
	 * @param string $context plugins|themes|core.
	 * @return array<string, mixed>
	 */
	public static function get_cron_options( string $context ): array {
		$key     = self::get_option_key( $context );
		$options = get_site_option( $key, array() );

		if ( ! is_array( $options ) ) {
			$options = array();
		}

		$options  = wp_parse_args( $options, self::get_cron_defaults() );
		$schedule = isset( $options['schedule'] ) ? (string) $options['schedule'] : 'twelve-hours';
		$options  = self::normalize_days_list_defaults( $schedule, $options );

		return $options;
	}

	/**
	 * Persist options and reschedule the context hook.
	 *
	 * @param string               $context plugins|themes|core.
	 * @param array<string, mixed> $options Options to save.
	 * @return true|\WP_Error True when the replacement event is scheduled.
	 */
	public static function save_cron_options( string $context, array $options ) {
		$key             = self::get_option_key( $context );
		$hook            = self::get_cron_hook( $context );
		$previous_option = get_site_option( $key, false );
		$previous_events = self::snapshot_hook_events( $hook );
		update_site_option( $key, $options );
		$stored = get_site_option( $key, false );
		if ( ! self::stored_schedule_matches( $stored, $options ) ) {
			if ( $stored === $previous_option ) {
				return self::schedule_failed();
			}

			if ( ! self::restore_cron_option( $key, $previous_option ) ) {
				return self::schedule_needs_repair();
			}

			return self::schedule_failed();
		}

		$scheduled_at = null;
		if ( ! self::set_cron_events( $context, $scheduled_at ) || ! self::hook_has_single_event( $hook, $options, $scheduled_at ) ) {
			$restored = self::rollback_save( $key, $previous_option, $hook, $previous_events );
			if ( is_wp_error( $restored ) ) {
				return $restored;
			}

			return self::schedule_failed();
		}

		return true;
	}

	/**
	 * Events currently queued for one hook.
	 *
	 * @param string $hook Cron hook.
	 * @return array<int, array{timestamp: int, schedule: string, args: array<int, mixed>}> Snapshotted events.
	 */
	public static function capture_hook_events( string $hook ): array {
		return self::snapshot_hook_events( $hook );
	}

	/**
	 * Put back a site option and hook queue captured before a save.
	 *
	 * @param string            $option_key      Site option key.
	 * @param mixed             $previous_option Previous value, or false when nothing was stored.
	 * @param string            $hook            Cron hook.
	 * @param array<int, mixed> $previous_events Snapshotted events.
	 * @return true|\WP_Error True when the snapshot is stored again.
	 */
	public static function restore_saved_hook( string $option_key, $previous_option, string $hook, array $previous_events ) {
		return self::rollback_save( $option_key, $previous_option, $hook, $previous_events );
	}

	/**
	 * Put back a site option captured before a save.
	 *
	 * @param string $key      Site option key.
	 * @param mixed  $previous Previous value, or false when nothing was stored.
	 * @return bool True when the previous value is stored.
	 */
	public static function restore_site_option( string $key, $previous ): bool {
		return self::restore_cron_option( $key, $previous );
	}

	/**
	 * Events currently queued for one hook.
	 *
	 * @param string $hook Cron hook.
	 * @return array<int, array{timestamp: int, schedule: string, args: array<int, mixed>}> Snapshotted events.
	 */
	private static function snapshot_hook_events( string $hook ): array {
		$cron   = _get_cron_array();
		$events = array();
		if ( ! is_array( $cron ) ) {
			return $events;
		}

		foreach ( $cron as $timestamp => $hooks ) {
			if ( ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
				continue;
			}

			foreach ( $hooks[ $hook ] as $event ) {
				if ( ! is_array( $event ) ) {
					continue;
				}

				$events[] = array(
					'timestamp' => (int) $timestamp,
					'schedule'  => isset( $event['schedule'] ) ? (string) $event['schedule'] : '',
					'args'      => isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array(),
				);
			}
		}

		return $events;
	}

	/**
	 * Whether the stored option still contains the schedule that was requested.
	 *
	 * @param mixed                $stored  Value read back from the site option.
	 * @param array<string, mixed> $options Requested schedule.
	 * @return bool True when every requested field matches.
	 */
	private static function stored_schedule_matches( $stored, array $options ): bool {
		if ( ! is_array( $stored ) ) {
			return false;
		}

		foreach ( $options as $field => $value ) {
			if ( ! is_string( $field ) || ! array_key_exists( $field, $stored ) ) {
				return false;
			}

			if ( 'days_list' === $field && is_array( $value ) && is_array( $stored[ $field ] ) ) {
				$left  = array_values( $value );
				$right = array_values( $stored[ $field ] );
				sort( $left );
				sort( $right );
				if ( $left !== $right ) {
					return false;
				}
				continue;
			}

			if ( $stored[ $field ] !== $value ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the hook has one event on the requested recurrence.
	 *
	 * @param string               $hook      Cron hook.
	 * @param array<string, mixed> $options   Requested schedule.
	 * @param int|null             $timestamp Timestamp passed to WordPress, when this save has one.
	 * @return bool True when that single event is queued.
	 */
	private static function hook_has_single_event( string $hook, array $options, ?int $timestamp = null ): bool {
		$schedule = isset( $options['schedule'] ) ? (string) $options['schedule'] : 'twelve-hours';
		$events   = self::snapshot_hook_events( $hook );
		if ( 1 !== count( $events ) ) {
			return false;
		}

		if ( 'updatebee-' . $schedule !== $events[0]['schedule'] ) {
			return false;
		}

		if ( null !== $timestamp && $events[0]['timestamp'] !== $timestamp ) {
			return false;
		}

		return true;
	}

	/**
	 * Put the previous schedule option back.
	 *
	 * @param string $key      Site option key.
	 * @param mixed  $previous Previous value, or false when nothing was stored.
	 * @return bool True when the previous value is what is stored.
	 */
	private static function restore_cron_option( string $key, $previous ): bool {
		$stored = get_site_option( $key, false );
		if ( $stored === $previous ) {
			return true;
		}

		if ( false === $previous || null === $previous ) {
			delete_site_option( $key );
			$after = get_site_option( $key, false );

			return false === $after || null === $after;
		}

		update_site_option( $key, $previous );

		return get_site_option( $key, false ) === $previous;
	}

	/**
	 * Restore a failed save without clearing a queue that is already unchanged.
	 *
	 * @param string            $key             Site option key.
	 * @param mixed             $previous_option Previous option value.
	 * @param string            $hook            Cron hook.
	 * @param array<int, mixed> $previous_events Snapshotted events.
	 * @return true|\WP_Error True when the snapshot is stored again.
	 */
	private static function rollback_save( string $key, $previous_option, string $hook, array $previous_events ) {
		$option_ok = self::restore_cron_option( $key, $previous_option );
		$queue_ok  = self::events_match( self::snapshot_hook_events( $hook ), $previous_events );
		if ( ! $queue_ok ) {
			self::restore_hook_events( $hook, $previous_events );
			$queue_ok = self::events_match( self::snapshot_hook_events( $hook ), $previous_events );
		}

		if ( ! $option_ok || ! $queue_ok ) {
			return self::schedule_needs_repair();
		}

		return true;
	}

	/**
	 * Whether two hook snapshots contain the same events.
	 *
	 * @param array<int, mixed> $left  Current events.
	 * @param array<int, mixed> $right Expected events.
	 * @return bool True when every timestamp, schedule, and argument list matches.
	 */
	private static function events_match( array $left, array $right ): bool {
		return self::normalized_events( $left ) === self::normalized_events( $right );
	}

	/**
	 * Sortable event rows.
	 *
	 * @param array<int, mixed> $events Hook events.
	 * @return array<int, array{timestamp: int, schedule: string, args: array<int, mixed>}> Normalized rows.
	 */
	private static function normalized_events( array $events ): array {
		$rows = array();
		foreach ( $events as $event ) {
			if ( ! is_array( $event ) ) {
				continue;
			}

			$rows[] = array(
				'timestamp' => isset( $event['timestamp'] ) ? (int) $event['timestamp'] : 0,
				'schedule'  => isset( $event['schedule'] ) ? (string) $event['schedule'] : '',
				'args'      => isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array(),
			);
		}

		usort(
			$rows,
			static function ( array $left, array $right ): int {
				if ( $left['timestamp'] === $right['timestamp'] ) {
					return strcmp( $left['schedule'], $right['schedule'] );
				}

				return $left['timestamp'] < $right['timestamp'] ? -1 : 1;
			}
		);

		return $rows;
	}

	/**
	 * Ordinary schedule save failure.
	 *
	 * @return \WP_Error Save error.
	 */
	private static function schedule_failed(): \WP_Error {
		return new \WP_Error( 'updatebee_cron_schedule_failed', __( 'The update schedule could not be saved.', 'updatebee' ) );
	}

	/**
	 * The previous schedule is no longer stored.
	 *
	 * @return \WP_Error Repair error.
	 */
	private static function schedule_needs_repair(): \WP_Error {
		return new \WP_Error( 'updatebee_cron_schedule_needs_repair', __( 'The previous schedule could not be restored. Repair the schedule.', 'updatebee' ) );
	}

	/**
	 * Replace the hook queue with a snapshot.
	 *
	 * @param string            $hook   Cron hook.
	 * @param array<int, mixed> $events Previous events.
	 */
	private static function restore_hook_events( string $hook, array $events ): void {
		wp_unschedule_hook( $hook );
		foreach ( $events as $event ) {
			$timestamp = (int) $event['timestamp'];
			$schedule  = (string) $event['schedule'];
			$args      = $event['args'];
			if ( '' === $schedule ) {
				wp_schedule_single_event( $timestamp, $hook, $args );
				continue;
			}

			wp_schedule_event( $timestamp, $schedule, $hook, $args );
		}
	}

	/**
	 * Apply saved schedule to WordPress cron for one context.
	 *
	 * @param string   $context      plugins|themes|core.
	 * @param int|null $scheduled_at Timestamp passed to WordPress for this save.
	 * @return bool True when the replacement event is scheduled.
	 */
	public static function set_cron_events( string $context, ?int &$scheduled_at = null ): bool {
		$scheduled_at = null;
		$options      = self::get_cron_options( $context );
		$hook         = self::get_cron_hook( $context );
		$saved        = Schedules::set_cron_events( $options, $hook );
		$scheduled_at = Schedules::last_scheduled_timestamp();

		return $saved;
	}

	/**
	 * Replace a drifted recurring event and keep any pending one-off checks.
	 *
	 * A failed replacement restores the previous hook queue, including one-off
	 * checks and the native recurring event WordPress had put back.
	 *
	 * @param string $context plugins|themes|core.
	 */
	private static function repair_saved_schedule( string $context ): void {
		$hook     = self::get_cron_hook( $context );
		$snapshot = self::snapshot_hook_events( $hook );
		$one_offs = array();
		foreach ( $snapshot as $event ) {
			if ( '' === $event['schedule'] ) {
				$one_offs[] = $event;
			}
		}

		$replaced = self::set_cron_events( $context );
		if ( $replaced && self::saved_event_is_queued( $context ) && self::restore_one_off_events( $hook, $one_offs ) ) {
			return;
		}

		self::restore_hook_events( $hook, $snapshot );
	}

	/**
	 * Put pending one-off checks back after a recurring event is replaced.
	 *
	 * @param string                                                                       $hook     Cron hook.
	 * @param array<int, array{timestamp: int, schedule: string, args: array<int, mixed>}> $one_offs Snapshotted one-off events.
	 * @return bool True when every one-off check is queued again.
	 */
	private static function restore_one_off_events( string $hook, array $one_offs ): bool {
		$occupied = array();
		foreach ( self::recurring_hook_events( $hook ) as $event ) {
			$occupied[ $event['timestamp'] ] = true;
		}

		foreach ( $one_offs as $event ) {
			$timestamp = (int) $event['timestamp'];
			if ( isset( $occupied[ $timestamp ] ) ) {
				continue;
			}

			$scheduled = wp_schedule_single_event( $timestamp, $hook, $event['args'] );
			if ( false === $scheduled ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Restore saved update schedules after WordPress fills a missing check.
	 *
	 * Core queues twicedaily when wp_version_check, wp_update_plugins, or
	 * wp_update_themes is missing. A saved UpdateBee schedule is put back
	 * when that native event, or no recurring event, is what remains.
	 */
	public static function sync_saved_schedules(): void {
		if ( function_exists( 'wp_installing' ) && wp_installing() ) {
			return;
		}

		self::on_schedule_site(
			static function (): void {
				foreach ( self::get_contexts() as $context ) {
					if ( ! self::has_saved_schedule( $context ) ) {
						continue;
					}

					if ( self::saved_event_is_queued( $context ) ) {
						continue;
					}

					self::repair_saved_schedule( $context );
				}
			}
		);
	}

	/**
	 * Run one callback on the site that stores update-check cron.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed Callback result.
	 */
	private static function on_schedule_site( callable $callback ) {
		if ( self::is_schedule_site() || ! self::can_switch_to_schedule_site() ) {
			return $callback();
		}

		switch_to_blog( self::main_site_id() );
		try {
			return $callback();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Whether this request is the site that stores update-check cron.
	 *
	 * @return bool True on a single site and on the network's main site.
	 */
	private static function is_schedule_site(): bool {
		if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
			return true;
		}

		$main_site_id = self::main_site_id();
		if ( $main_site_id <= 0 || ! function_exists( 'get_current_blog_id' ) ) {
			return true;
		}

		return get_current_blog_id() === $main_site_id;
	}

	/**
	 * Whether the request can move onto the main site and come back.
	 *
	 * @return bool True when the switch functions and a main site are available.
	 */
	private static function can_switch_to_schedule_site(): bool {
		return self::main_site_id() > 0
			&& function_exists( 'switch_to_blog' )
			&& function_exists( 'restore_current_blog' );
	}

	/**
	 * Main site for the current network.
	 *
	 * @return int Site ID, or 0 when it cannot be resolved.
	 */
	private static function main_site_id(): int {
		if ( ! function_exists( 'get_main_site_id' ) ) {
			return 0;
		}

		return (int) get_main_site_id();
	}

	/**
	 * Clear scheduled events for a context hook.
	 *
	 * @param string $context plugins|themes|core.
	 */
	public static function clear_cron( string $context ): void {
		wp_unschedule_hook( self::get_cron_hook( $context ) );
	}

	/**
	 * Restore WordPress default twicedaily schedule for one context.
	 *
	 * @param string $context plugins|themes|core.
	 */
	public static function set_default_crons( string $context ): void {
		switch ( $context ) {
			case self::CONTEXT_PLUGINS:
				self::clear_cron( $context );
				add_action( 'wp_update_plugins', 'wp_update_plugins' );
				wp_schedule_event( time(), 'twicedaily', 'wp_update_plugins' );
				break;
			case self::CONTEXT_THEMES:
				self::clear_cron( $context );
				add_action( 'wp_update_themes', 'wp_update_themes' );
				wp_schedule_event( time(), 'twicedaily', 'wp_update_themes' );
				break;
			case self::CONTEXT_CORE:
				self::clear_cron( $context );
				add_action( 'wp_version_check', 'wp_version_check' );
				wp_schedule_event( time(), 'twicedaily', 'wp_version_check' );
				break;
		}
	}

	/**
	 * Next timestamp for a context cron hook.
	 *
	 * @param string $context plugins|themes|core.
	 * @return int|false
	 */
	public static function get_next_cron_event( string $context ) {
		$hook = self::get_cron_hook( $context );
		return self::get_next_cron_event_for_hook( $hook );
	}

	/**
	 * Whether the saved schedule already has its queued recurring event.
	 *
	 * Extra one-off checks do not make a saved recurring event look unapplied.
	 *
	 * @param string $context plugins|themes|core.
	 * @return bool True when the hook has the saved updatebee recurrence.
	 */
	public static function saved_event_is_queued( string $context ): bool {
		if ( ! in_array( $context, self::get_contexts(), true ) ) {
			return false;
		}

		return self::hook_has_saved_recurring_event( self::get_cron_hook( $context ), self::get_cron_options( $context ) );
	}

	/**
	 * Whether the hook has the saved recurrence, ignoring one-off checks.
	 *
	 * @param string               $hook    Cron hook.
	 * @param array<string, mixed> $options Saved schedule.
	 * @return bool True when one matching recurring event is queued.
	 */
	private static function hook_has_saved_recurring_event( string $hook, array $options ): bool {
		$schedule  = isset( $options['schedule'] ) ? (string) $options['schedule'] : 'twelve-hours';
		$recurring = self::recurring_hook_events( $hook );
		if ( 1 !== count( $recurring ) ) {
			return false;
		}

		return 'updatebee-' . $schedule === $recurring[0]['schedule'];
	}

	/**
	 * Next timestamp for a cron hook name.
	 *
	 * @param string $hook Cron hook.
	 * @return int|false
	 */
	public static function get_next_cron_event_for_hook( string $hook ) {
		$cron_events = _get_cron_array();
		if ( ! is_array( $cron_events ) ) {
			return false;
		}

		ksort( $cron_events );

		$cron_event = array();
		foreach ( $cron_events as $timestamp => $schedule ) {
			if ( ! is_array( $schedule ) ) {
				continue;
			}
			foreach ( $schedule as $key => $value ) {
				if ( $key === $hook ) {
					$cron_event[ $timestamp ][ $key ] = $value;
				}
			}
		}

		$keys = array_keys( $cron_event );
		if ( ! empty( $keys ) ) {
			return (int) $keys[0];
		}

		return false;
	}

	/**
	 * Recurring events queued for a hook.
	 *
	 * @param string $hook Cron hook.
	 * @return array<int, array{timestamp: int, schedule: string, args: array<int, mixed>}> Recurring events.
	 */
	private static function recurring_hook_events( string $hook ): array {
		$events = array();
		foreach ( self::snapshot_hook_events( $hook ) as $event ) {
			if ( '' === $event['schedule'] ) {
				continue;
			}

			$events[] = $event;
		}

		return $events;
	}

	/**
	 * One-off checks queued for a hook.
	 *
	 * @param string $hook Cron hook.
	 * @return array<int, array{timestamp: int, schedule: string, args: array<int, mixed>}> One-off events.
	 */
	private static function one_off_hook_events( string $hook ): array {
		$events = array();
		foreach ( self::snapshot_hook_events( $hook ) as $event ) {
			if ( '' !== $event['schedule'] ) {
				continue;
			}

			$events[] = $event;
		}

		return $events;
	}

	/**
	 * Earliest event from a hook snapshot list.
	 *
	 * @param array<int, array{timestamp: int, schedule: string, args: array<int, mixed>}> $events Event rows.
	 * @return array{timestamp: int, schedule: string, args: array<int, mixed>}|null Event row, or null when none are queued.
	 */
	private static function earliest_hook_event( array $events ): ?array {
		if ( array() === $events ) {
			return null;
		}

		usort(
			$events,
			static function ( array $left, array $right ): int {
				if ( $left['timestamp'] === $right['timestamp'] ) {
					return 0;
				}

				return $left['timestamp'] < $right['timestamp'] ? -1 : 1;
			}
		);

		return $events[0];
	}

	/**
	 * Site-local clock for a queued timestamp.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string Clock in H:i form.
	 */
	private static function local_clock( int $timestamp ): string {
		$clock = get_date_from_gmt( gmdate( 'Y-m-d H:i:s', $timestamp ), 'H:i' ); // phpcs:ignore WordPress.DateTime.RestrictedFunctions.date_date

		return is_string( $clock ) && '' !== $clock ? $clock : '00:00';
	}

	/**
	 * Build API payload for admin UI (options + next run).
	 *
	 * @param string $context plugins|themes|core.
	 * @return array<string, mixed>
	 */
	public static function get_schedule_payload( string $context ): array {
		$options         = self::get_cron_options( $context );
		$applied         = self::saved_event_is_queued( $context );
		$cron_hook       = self::get_cron_hook( $context );
		$live_recurring  = self::earliest_hook_event( self::recurring_hook_events( $cron_hook ) );
		$pending_one_off = self::earliest_hook_event( self::one_off_hook_events( $cron_hook ) );

		if ( ! $applied && null !== $live_recurring && ! self::has_saved_schedule( $context ) ) {
			$options['start_time'] = self::local_clock( $live_recurring['timestamp'] );
			if ( 'twicedaily' === $live_recurring['schedule'] ) {
				$options['schedule'] = 'twelve-hours';
			} elseif ( str_starts_with( $live_recurring['schedule'], 'updatebee-' ) ) {
				$options['schedule'] = substr( $live_recurring['schedule'], strlen( 'updatebee-' ) );
			}
		}

		$next_cron = null !== $live_recurring ? $live_recurring['timestamp'] : false;
		if ( false === $next_cron || 0 === $next_cron ) {
			$preview = Schedules::calculate_next_event( $options, true );
			if ( $preview > 0 ) {
				$next_cron = $preview;
			} else {
				$next_cron = 0;
			}
		}

		$payload = $options;
		if ( is_int( $next_cron ) && $next_cron > 0 ) {
			$payload = array_merge( $payload, Schedules::get_format_from_cron( $next_cron ) );
		} else {
			$payload['timestamp'] = 0;
			$payload['datetime']  = '';
		}

		$payload['schedule_applied'] = $applied;

		if ( null !== $pending_one_off && $pending_one_off['timestamp'] > 0 ) {
			$pending_format                     = Schedules::get_format_from_cron( $pending_one_off['timestamp'] );
			$payload['pending_check_timestamp'] = $pending_one_off['timestamp'];
			$payload['pending_check_datetime']  = isset( $pending_format['datetime'] ) ? (string) $pending_format['datetime'] : '';
		} else {
			$payload['pending_check_timestamp'] = 0;
			$payload['pending_check_datetime']  = '';
		}

		$payload['crontab_equivalent'] = Schedules::get_crontab_equivalent(
			$options,
			$cron_hook
		);
		$payload['crontab_commands']   = Schedules::get_crontab_commands(
			$options,
			$cron_hook
		);

		return $payload;
	}

	/**
	 * Sanitize schedule POST fields into an options array.
	 *
	 * @param array<string, mixed> $input Raw input.
	 * @return array<string, mixed>
	 */
	public static function sanitize_schedule_input( array $input ): array {
		$schedule   = isset( $input['schedule'] ) ? sanitize_text_field( (string) $input['schedule'] ) : 'twelve-hours';
		$day        = isset( $input['day'] ) ? sanitize_text_field( (string) $input['day'] ) : 'sunday';
		$week       = isset( $input['week'] ) ? sanitize_text_field( (string) $input['week'] ) : '1';
		$start_time = isset( $input['start_time'] ) ? sanitize_text_field( (string) $input['start_time'] ) : '00:00';
		$day_num    = isset( $input['day_num'] ) ? sanitize_text_field( (string) $input['day_num'] ) : '1';

		$days_list = array();
		if ( isset( $input['days_list'] ) && is_array( $input['days_list'] ) ) {
			foreach ( $input['days_list'] as $day_value ) {
				$day_int = absint( $day_value );
				if ( $day_int >= 1 && $day_int <= 7 ) {
					$days_list[] = $day_int;
				}
			}
		}

		$options = array(
			'schedule'   => $schedule,
			'day'        => $day,
			'week'       => $week,
			'start_time' => $start_time,
			'day_num'    => $day_num,
			'days_list'  => $days_list,
		);

		return self::normalize_days_list_defaults( $schedule, $options );
	}
}
