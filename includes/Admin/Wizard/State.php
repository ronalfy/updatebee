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
	 * @var array{status: string, step: string}|null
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
	 * @return array{status: string, step: string} Stored or default state.
	 */
	public static function get(): array {
		if ( is_array( self::$state ) ) {
			return self::$state;
		}

		$stored = get_site_option( self::OPTION_KEY, array() );
		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		self::$state = array(
			'status' => self::sanitize_status( $stored['status'] ?? self::STATUS_PENDING ),
			'step'   => self::sanitize_step( $stored['step'] ?? self::STEPS[0] ),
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
	 * Existing sites keep the normal admin. Option resets do not change this.
	 *
	 * @return bool True when the wizard should auto-open or resume.
	 */
	public static function should_force_wizard(): bool {
		if ( self::is_in_progress() ) {
			return true;
		}

		return self::is_fresh_install() && ! self::is_finished();
	}

	/**
	 * Mark the wizard in progress at a given step.
	 *
	 * @param string $step Wizard step.
	 * @return array{status: string, step: string}|null Saved state, or null on failure.
	 */
	public static function start( string $step = 'policy' ) {
		return self::save( self::STATUS_IN_PROGRESS, $step );
	}

	/**
	 * Persist the current step while the wizard stays open.
	 *
	 * @param string $step Wizard step.
	 * @return array{status: string, step: string}|null Saved state, or null on failure.
	 */
	public static function set_step( string $step ) {
		return self::save( self::STATUS_IN_PROGRESS, $step );
	}

	/**
	 * Mark the wizard skipped.
	 *
	 * @return array{status: string, step: string}|null Saved state, or null on failure.
	 */
	public static function skip() {
		return self::save( self::STATUS_SKIPPED, self::get()['step'] );
	}

	/**
	 * Mark the wizard completed.
	 *
	 * @return array{status: string, step: string}|null Saved state, or null on failure.
	 */
	public static function complete() {
		return self::save( self::STATUS_COMPLETED, 'security' );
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
	 * @param string $status Wizard status.
	 * @param string $step   Wizard step.
	 * @return array{status: string, step: string}|null Saved state, or null on failure.
	 */
	private static function save( string $status, string $step ) {
		$state = array(
			'status' => self::sanitize_status( $status ),
			'step'   => self::sanitize_step( $step ),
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
}
