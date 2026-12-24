<?php
/**
 * Setup wizard progress.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin\Wizard;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Options;

/**
 * Read and write wizard status independently of update settings.
 */
class State {

	/**
	 * Site option that stores wizard progress.
	 *
	 * @var string
	 */
	public const OPTION_KEY = 'updatebee_wizard';

	/**
	 * Wizard has not been started, skipped, or completed.
	 *
	 * @var string
	 */
	public const STATUS_PENDING = 'pending';

	/**
	 * Wizard is open and should resume after a refresh.
	 *
	 * @var string
	 */
	public const STATUS_IN_PROGRESS = 'in_progress';

	/**
	 * Wizard was finished.
	 *
	 * @var string
	 */
	public const STATUS_COMPLETED = 'completed';

	/**
	 * Wizard was skipped.
	 *
	 * @var string
	 */
	public const STATUS_SKIPPED = 'skipped';

	/**
	 * Allowed wizard steps, in order.
	 *
	 * @var array<int, string>
	 */
	public const STEPS = array(
		'policy',
		'scheduling',
		'notifications',
		'security',
	);

	/**
	 * Cached wizard state.
	 *
	 * @var array{status: string, step: string, furthest: string, fresh: bool}|null
	 */
	private static $state = null;

	/**
	 * Reset the in-memory cache.
	 */
	public static function flush_cache(): void {
		self::$state = null;
	}

	/**
	 * Current wizard state.
	 *
	 * Existing rows without a furthest step use the current step.
	 * Existing rows without a fresh flag are treated as relaunched sites.
	 *
	 * @return array{status: string, step: string, furthest: string, fresh: bool} Stored or default state.
	 */
	public static function get(): array {
		if ( is_array( self::$state ) ) {
			return self::$state;
		}

		$stored = get_site_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		$step     = self::sanitize_step( $stored['step'] ?? self::STEPS[0] );
		$furthest = self::sanitize_step( $stored['furthest'] ?? $step );

		self::$state = array(
			'status'   => self::sanitize_status( $stored['status'] ?? self::STATUS_PENDING ),
			'step'     => $step,
			'furthest' => self::later_step( $furthest, $step ),
			'fresh'    => ! empty( $stored['fresh'] ),
		);

		return self::$state;
	}

	/**
	 * Whether UpdateBee settings have never been written.
	 *
	 * @return bool True on a fresh install.
	 */
	public static function is_fresh_install(): bool {
		$stored = get_site_option( Options::OPTIONS_KEY, false );

		return false === $stored || null === $stored;
	}

	/**
	 * Whether this wizard run started before UpdateBee settings existed.
	 *
	 * Policy saves create updatebee_options, so later steps cannot rely on
	 * is_fresh_install() alone.
	 *
	 * @return bool True when the current wizard run began on a fresh install.
	 */
	public static function started_fresh(): bool {
		return ! empty( self::get()['fresh'] );
	}

	/**
	 * Whether the wizard was skipped or completed.
	 *
	 * @return bool True when the wizard should stay closed.
	 */
	public static function is_finished(): bool {
		$status = self::get()['status'];

		return in_array( $status, array( self::STATUS_COMPLETED, self::STATUS_SKIPPED ), true );
	}

	/**
	 * Whether the wizard is currently open.
	 *
	 * @return bool True when a refresh should resume the wizard.
	 */
	public static function is_in_progress(): bool {
		return self::STATUS_IN_PROGRESS === self::get()['status'];
	}

	/**
	 * Whether visiting UpdateBee admin should open the wizard.
	 *
	 * First-run visits resume while the fresh flag is set. A Tools relaunch on
	 * a site that already has settings does not hijack the rest of admin.
	 * Option resets do not change this.
	 *
	 * @return bool True when the wizard should auto-open or resume.
	 */
	public static function should_force_wizard(): bool {
		if ( self::is_in_progress() ) {
			return self::started_fresh();
		}

		return self::is_fresh_install() && ! self::is_finished();
	}

	/**
	 * Mark the wizard in progress at a given step.
	 *
	 * Starting resets both the resume step and the furthest unlocked step.
	 *
	 * @param string $step Wizard step.
	 * @return array{status: string, step: string, furthest: string, fresh: bool}|null Saved state, or null on failure.
	 */
	public static function start( string $step = 'policy' ) {
		$step = self::sanitize_step( $step );

		return self::save( self::STATUS_IN_PROGRESS, $step, $step, self::is_fresh_install() );
	}

	/**
	 * Persist the current step while the wizard stays open.
	 *
	 * Visiting an earlier step keeps the furthest unlocked step.
	 *
	 * @param string $step Wizard step.
	 * @return array{status: string, step: string, furthest: string, fresh: bool}|null Saved state, or null on failure.
	 */
	public static function set_step( string $step ) {
		$current = self::get();
		$step    = self::sanitize_step( $step );

		return self::save(
			self::STATUS_IN_PROGRESS,
			$step,
			self::later_step( $current['furthest'], $step ),
			! empty( $current['fresh'] )
		);
	}

	/**
	 * Mark the wizard skipped.
	 *
	 * @return array{status: string, step: string, furthest: string, fresh: bool}|null Saved state, or null on failure.
	 */
	public static function skip() {
		$current = self::get();

		return self::save( self::STATUS_SKIPPED, $current['step'], $current['furthest'], ! empty( $current['fresh'] ) );
	}

	/**
	 * Mark the wizard completed.
	 *
	 * @return array{status: string, step: string, furthest: string, fresh: bool}|null Saved state, or null on failure.
	 */
	public static function complete() {
		$current = self::get();

		return self::save(
			self::STATUS_COMPLETED,
			'security',
			self::later_step( $current['furthest'], 'security' ),
			! empty( $current['fresh'] )
		);
	}

	/**
	 * Next step after the given step, or null on the last step.
	 *
	 * @param string $step Current step.
	 * @return string|null Next step.
	 */
	public static function next_step( string $step ): ?string {
		$step  = self::sanitize_step( $step );
		$index = array_search( $step, self::STEPS, true );
		if ( false === $index ) {
			return self::STEPS[0];
		}

		$next = $index + 1;
		if ( ! isset( self::STEPS[ $next ] ) ) {
			return null;
		}

		return self::STEPS[ $next ];
	}

	/**
	 * Sanitize a stored status.
	 *
	 * @param mixed $status Incoming status.
	 * @return string Allowed status.
	 */
	public static function sanitize_status( $status ): string {
		if ( ! is_string( $status ) ) {
			return self::STATUS_PENDING;
		}

		$status  = sanitize_key( $status );
		$allowed = array(
			self::STATUS_PENDING,
			self::STATUS_IN_PROGRESS,
			self::STATUS_COMPLETED,
			self::STATUS_SKIPPED,
		);

		return in_array( $status, $allowed, true ) ? $status : self::STATUS_PENDING;
	}

	/**
	 * Sanitize a stored step.
	 *
	 * @param mixed $step Incoming step.
	 * @return string Allowed step.
	 */
	public static function sanitize_step( $step ): string {
		if ( ! is_string( $step ) ) {
			return self::STEPS[0];
		}

		$step = sanitize_key( $step );

		return in_array( $step, self::STEPS, true ) ? $step : self::STEPS[0];
	}

	/**
	 * Write wizard state.
	 *
	 * @param string $status   Wizard status.
	 * @param string $step     Current wizard step.
	 * @param string $furthest Furthest unlocked step.
	 * @param bool   $fresh    Whether this run started on a fresh install.
	 * @return array{status: string, step: string, furthest: string, fresh: bool}|null Saved state, or null on failure.
	 */
	private static function save( string $status, string $step, string $furthest, bool $fresh ) {
		$step     = self::sanitize_step( $step );
		$furthest = self::later_step( self::sanitize_step( $furthest ), $step );
		$state    = array(
			'status'   => self::sanitize_status( $status ),
			'step'     => $step,
			'furthest' => $furthest,
			'fresh'    => $fresh,
		);

		$saved = update_site_option( self::OPTION_KEY, $state );
		if ( ! $saved ) {
			$stored = get_site_option( self::OPTION_KEY, array() );
			if ( $stored !== $state ) {
				return null;
			}
		}

		self::$state = $state;

		return $state;
	}

	/**
	 * Later of two wizard steps.
	 *
	 * @param string $left  First step.
	 * @param string $right Second step.
	 * @return string Later step.
	 */
	private static function later_step( string $left, string $right ): string {
		if ( self::step_index( $left ) >= self::step_index( $right ) ) {
			return self::sanitize_step( $left );
		}

		return self::sanitize_step( $right );
	}

	/**
	 * Index of a wizard step.
	 *
	 * @param string $step Wizard step.
	 * @return int Zero-based index.
	 */
	private static function step_index( string $step ): int {
		$index = array_search( self::sanitize_step( $step ), self::STEPS, true );

		return false === $index ? 0 : (int) $index;
	}
}
