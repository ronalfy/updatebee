<?php
/**
 * Temporary site-wide update halt.
 *
 * The saved auto-update settings stay as they are. While the halt is active,
 * installs wait. When the end time passes, those settings apply again.
 *
 * @package updatebee
 */

namespace UpdateBee\Updates;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use UpdateBee\Functions;

/**
 * Store and enforce a timed pause for plugin, theme, translation, and core updates.
 */
class Halt {

	/**
	 * Site option key. Kept out of the settings and policy documents.
	 *
	 * @var string
	 */
	public const OPTION = 'updatebee_updates_halt';

	/**
	 * Ajax nonce for starting a halt.
	 *
	 * @var string
	 */
	public const SET_NONCE = 'updatebee-set-updates-halt';

	/**
	 * Ajax nonce for ending a halt early.
	 *
	 * @var string
	 */
	public const CLEAR_NONCE = 'updatebee-clear-updates-halt';

	/**
	 * Admin-post action that ends a halt.
	 *
	 * @var string
	 */
	public const CLEAR_ACTION = 'updatebee_clear_updates_halt';

	/**
	 * Longest allowed pause, in seconds.
	 *
	 * @var int
	 */
	public const MAX_DURATION = 30 * DAY_IN_SECONDS;

	/**
	 * Named durations, in seconds.
	 *
	 * @var array<string, int>
	 */
	public const PRESETS = array(
		'1-hour'   => HOUR_IN_SECONDS,
		'6-hours'  => 6 * HOUR_IN_SECONDS,
		'12-hours' => 12 * HOUR_IN_SECONDS,
		'1-day'    => DAY_IN_SECONDS,
		'3-days'   => 3 * DAY_IN_SECONDS,
		'7-days'   => 7 * DAY_IN_SECONDS,
	);

	/**
	 * Whether the stored end time has been read this request.
	 *
	 * @var bool
	 */
	private static $loaded = false;

	/**
	 * Stored end time, including one that has already passed.
	 *
	 * @var int|null
	 */
	private static $expires = null;

	/**
	 * Drop the in-request copy of the stored end time.
	 */
	public static function flush_cache(): void {
		self::$loaded  = false;
		self::$expires = null;
	}

	/**
	 * Whether installs are paused right now.
	 *
	 * An end time that has passed is removed, so the saved settings apply again
	 * without waiting for cron.
	 *
	 * @return bool True when the halt is still in effect.
	 */
	public static function is_active(): bool {
		return null !== self::expires_at();
	}

	/**
	 * Unix time when updates resume, or null when they are not halted.
	 *
	 * @return int|null End time.
	 */
	public static function expires_at(): ?int {
		$stored = self::read();
		if ( null === $stored || $stored <= time() ) {
			if ( null !== $stored ) {
				self::clear();
			}

			return null;
		}

		return $stored;
	}

	/**
	 * Pause installs until a future timestamp.
	 *
	 * @param int $expires_at Unix time when updates should resume.
	 * @return bool True when the end time was stored.
	 */
	public static function start( int $expires_at ): bool {
		$now = time();
		if ( $expires_at <= $now || $expires_at > $now + self::MAX_DURATION ) {
			return false;
		}

		update_site_option(
			self::OPTION,
			array(
				'expires_at' => $expires_at,
			)
		);
		self::flush_cache();

		$saved = get_site_option( self::OPTION, array() );
		if ( ! is_array( $saved ) || ! isset( $saved['expires_at'] ) || (int) $saved['expires_at'] !== $expires_at ) {
			return false;
		}

		self::$loaded  = true;
		self::$expires = $expires_at;

		return true;
	}

	/**
	 * End the halt immediately.
	 *
	 * A missing option is already cleared. When the option is still stored
	 * after the delete attempt, the in-request copy is left unchanged.
	 *
	 * @return bool True when the option is absent.
	 */
	public static function clear(): bool {
		delete_site_option( self::OPTION );

		if ( false !== get_site_option( self::OPTION, false ) ) {
			return false;
		}

		self::$loaded  = true;
		self::$expires = null;

		return true;
	}

	/**
	 * End time for a named duration, measured from now.
	 *
	 * @param string $preset Preset key such as `1-hour`.
	 * @return int Unix time, or 0 when the preset is unknown.
	 */
	public static function expires_from_preset( string $preset ): int {
		if ( ! isset( self::PRESETS[ $preset ] ) ) {
			return 0;
		}

		return time() + self::PRESETS[ $preset ];
	}

	/**
	 * Parse a datetime-local value in the site timezone.
	 *
	 * @param string $value Value such as `2026-12-05T15:00`.
	 * @return int Unix time, or 0 when the value is not a date and time.
	 */
	public static function timestamp_from_local( string $value ): int {
		$value = trim( $value );
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2})(?::\d{2})?$/', $value, $matches ) ) {
			return 0;
		}

		$timezone = function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
		$parsed   = \DateTimeImmutable::createFromFormat( 'Y-m-d H:i', $matches[1] . ' ' . $matches[2], $timezone );
		$errors   = \DateTimeImmutable::getLastErrors();
		if ( ! $parsed instanceof \DateTimeImmutable ) {
			return 0;
		}

		if ( is_array( $errors ) && ( $errors['warning_count'] > 0 || $errors['error_count'] > 0 ) ) {
			return 0;
		}

		return $parsed->getTimestamp();
	}

	/**
	 * State for Tools, Upcoming, and the update-plan ability.
	 *
	 * @return array{active: bool, expires_at: int, expires_label: string} Halt payload.
	 */
	public static function payload(): array {
		$expires = self::expires_at();
		if ( null === $expires ) {
			return array(
				'active'        => false,
				'expires_at'    => 0,
				'expires_label' => '',
			);
		}

		return array(
			'active'        => true,
			'expires_at'    => $expires,
			'expires_label' => self::format_time( $expires ),
		);
	}

	/**
	 * Schedule label for one upcoming row.
	 *
	 * @return string Label that includes the resume time when it is known.
	 */
	public static function schedule_label(): string {
		$expires = self::expires_at();
		if ( null === $expires ) {
			return __( 'Halted', 'updatebee' );
		}

		return sprintf(
			/* translators: %s: date and time updates resume. */
			__( 'Halted until %s', 'updatebee' ),
			self::format_time( $expires )
		);
	}

	/**
	 * Notice shown while installs are paused.
	 *
	 * @return string Notice text.
	 */
	public static function blocked_message(): string {
		$expires = self::expires_at();
		if ( null === $expires ) {
			return __( 'Updates are halted.', 'updatebee' );
		}

		return sprintf(
			/* translators: %s: date and time updates resume. */
			__( 'Updates are halted until %s.', 'updatebee' ),
			self::format_time( $expires )
		);
	}

	/**
	 * Keep core auto-updates off while the halt is active.
	 *
	 * When the halt is inactive, the value from the saved major and minor
	 * settings is left in place.
	 *
	 * @param mixed $allow Whether WordPress may install this core update.
	 * @return mixed False while halted, otherwise the incoming value.
	 */
	public static function filter_allow_auto_core_update( $allow ) {
		if ( self::is_active() ) {
			return false;
		}

		return $allow;
	}

	/**
	 * Warning on the WordPress Updates screen while the halt is active.
	 */
	public static function render_admin_notice(): void {
		if ( ! self::should_show_warning() || ! self::is_core_updates_screen() ) {
			return;
		}

		$action = admin_url( 'admin-post.php' );
		?>
		<div class="notice notice-warning updatebee-updates-halt-notice">
			<p><?php echo esc_html( self::blocked_message() ); ?></p>
			<form method="post" action="<?php echo esc_url( $action ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR_ACTION ); ?>" />
				<?php wp_nonce_field( self::CLEAR_ACTION ); ?>
				<p>
					<button type="submit" class="button button-secondary">
						<?php esc_html_e( 'Turn updates back on', 'updatebee' ); ?>
					</button>
				</p>
			</form>
		</div>
		<?php
	}

	/**
	 * Warning above the UpdateBee screen content while the halt is active.
	 */
	public static function render_settings_banner(): void {
		$expires = self::expires_at();
		if ( null === $expires || ! Functions::can_access_options() ) {
			return;
		}

		$action = admin_url( 'admin-post.php' );
		?>
		<div class="updatebee-updates-halt-banner-row" data-expires-at="<?php echo esc_attr( (string) $expires ); ?>">
			<div class="updatebee-updates-halt-banner" role="status">
				<p><?php echo esc_html( self::blocked_message() ); ?></p>
				<form method="post" action="<?php echo esc_url( $action ); ?>">
					<input type="hidden" name="action" value="<?php echo esc_attr( self::CLEAR_ACTION ); ?>" />
					<?php wp_nonce_field( self::CLEAR_ACTION ); ?>
					<button type="submit" class="updatebee-updates-halt-banner__action">
						<?php esc_html_e( 'Turn updates back on', 'updatebee' ); ?>
					</button>
				</form>
			</div>
		</div>
		<?php
	}

	/**
	 * Whether the current user should see a halt warning.
	 *
	 * @return bool True when a halt is active and this user can change it.
	 */
	private static function should_show_warning(): bool {
		return self::is_active() && Functions::can_access_options();
	}

	/**
	 * End the halt from the admin notice and return to the previous screen.
	 */
	public static function clear_from_request(): void {
		if ( ! Functions::can_access_options() ) {
			wp_die( esc_html__( 'You are not allowed to change this setting.', 'updatebee' ), '', array( 'response' => 403 ) );
		}

		check_admin_referer( self::CLEAR_ACTION );
		if ( ! self::clear() ) {
			wp_die( esc_html__( 'Updates could not be turned back on.', 'updatebee' ), '', array( 'response' => 500 ) );
		}

		$redirect = wp_get_referer();
		if ( ! is_string( $redirect ) || '' === $redirect ) {
			$redirect = admin_url();
		}

		wp_safe_redirect( $redirect );
		exit;
	}

	/**
	 * Whether this request is the WordPress Updates screen.
	 *
	 * UpdateBee's own screens render the warning in the page header instead.
	 *
	 * @return bool True on update-core.php.
	 */
	private static function is_core_updates_screen(): bool {
		$page = isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';

		return 'update-core.php' === $page;
	}

	/**
	 * Stored end time, including one that has already passed.
	 *
	 * @return int|null Unix time, or null when nothing is stored.
	 */
	private static function read(): ?int {
		if ( self::$loaded ) {
			return self::$expires;
		}

		self::$loaded = true;
		$stored       = get_site_option( self::OPTION, array() );
		if ( ! is_array( $stored ) || ! isset( $stored['expires_at'] ) ) {
			self::$expires = null;

			return null;
		}

		$expires       = absint( $stored['expires_at'] );
		self::$expires = $expires > 0 ? $expires : null;

		return self::$expires;
	}

	/**
	 * Format a timestamp in the site timezone.
	 *
	 * @param int $timestamp Unix timestamp.
	 * @return string Formatted date and time.
	 */
	private static function format_time( int $timestamp ): string {
		$format = trim( (string) get_option( 'date_format' ) . ' ' . (string) get_option( 'time_format' ) );
		if ( '' === $format ) {
			$format = 'Y-m-d H:i';
		}

		if ( function_exists( 'wp_date' ) ) {
			return wp_date( $format, $timestamp );
		}

		return gmdate( 'Y-m-d H:i', $timestamp );
	}
}
