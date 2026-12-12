<?php
/**
 * Per-user dismissal of the Upcoming delay warning.
 *
 * @package updatebee
 */

namespace UpdateBee\Admin;

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Remember that the current user closed the delay warning.
 */
class Delay_Notice {

	/**
	 * User meta key. A stored 1 means the warning stays hidden.
	 *
	 * @var string
	 */
	public const META_KEY = 'updatebee_dismissed_delay_notice';

	/**
	 * Whether the current user has dismissed the warning.
	 *
	 * Missing meta means the notice has not been dismissed.
	 */
	public static function is_dismissed(): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}

		$stored = get_user_meta( $user_id, self::META_KEY, true );

		return '1' === $stored || 1 === $stored;
	}

	/**
	 * Hide the warning for the current user.
	 *
	 * Saving the same value again counts as success.
	 */
	public static function dismiss(): bool {
		$user_id = get_current_user_id();
		if ( $user_id <= 0 ) {
			return false;
		}

		if ( self::is_dismissed() ) {
			return true;
		}

		$updated = update_user_meta( $user_id, self::META_KEY, '1' );
		if ( false !== $updated ) {
			return true;
		}

		return self::is_dismissed();
	}

	/**
	 * Remove the dismissal for every user.
	 */
	public static function delete_all(): void {
		delete_metadata( 'user', 0, self::META_KEY, '', true );
	}
}
