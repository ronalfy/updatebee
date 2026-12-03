<?php
/**
 * Opt-in notice policy for URL checks.
 *
 * @package updatebee
 */

namespace UpdateBee\UrlChecks;

use UpdateBee\Functions;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Success and failure recipients for URL checks.
 *
 * Stored apart from updatebee_options. Alerts sends this policy after a follow-up pass.
 */
class Notices {

	/**
	 * Site option key.
	 *
	 * @var string
	 */
	public const OPTION_KEY = 'updatebee_url_check_notices';

	/**
	 * Maximum addresses on one card.
	 *
	 * @var int
	 */
	public const MAX_RECIPIENTS = 20;

	/**
	 * Default policy. Both cards start empty and off.
	 *
	 * @return array<string, mixed>
	 */
	public static function defaults(): array {
		return array(
			'success_recipients' => array(),
			'failure_recipients' => array(),
			'success_slack'      => false,
			'success_discord'    => false,
			'failure_slack'      => false,
			'failure_discord'    => false,
		);
	}

	/**
	 * Stored policy with defaults filled in.
	 *
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$stored = is_multisite()
			? get_site_option( self::OPTION_KEY, array() )
			: get_option( self::OPTION_KEY, array() );

		if ( ! is_array( $stored ) ) {
			$stored = array();
		}

		return self::normalize( $stored );
	}

	/**
	 * Replace the stored policy.
	 *
	 * @param array<string, mixed> $input Request fields.
	 * @return array<string, mixed>|\WP_Error Normalized policy, or an error.
	 */
	public static function update( array $input ) {
		$clean = self::sanitize( $input );
		if ( is_wp_error( $clean ) ) {
			return $clean;
		}

		if ( ! self::persist( $clean ) ) {
			return new \WP_Error(
				'url_check_notice_save',
				__( 'URL check notices could not be saved.', 'updatebee' )
			);
		}

		return $clean;
	}

	/**
	 * Camel-case payload for the Settings screen.
	 *
	 * @return array<string, mixed>
	 */
	public static function payload(): array {
		$stored = self::get();

		return array(
			'successRecipients' => $stored['success_recipients'],
			'failureRecipients' => $stored['failure_recipients'],
			'successSlack'      => (bool) $stored['success_slack'],
			'successDiscord'    => (bool) $stored['success_discord'],
			'failureSlack'      => (bool) $stored['failure_slack'],
			'failureDiscord'    => (bool) $stored['failure_discord'],
		);
	}

	/**
	 * Validate a full notice policy.
	 *
	 * @param array<string, mixed> $input Request fields.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function sanitize( array $input ) {
		return self::sanitize_policy( $input, true );
	}

	/**
	 * Validate a notice policy.
	 *
	 * Reads drop invalid addresses. Saves reject them.
	 *
	 * @param array<string, mixed> $input  Request or stored fields.
	 * @param bool                 $strict Whether an invalid address is an error.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function sanitize_policy( array $input, bool $strict ) {
		$success = self::sanitize_recipients( $input['success_recipients'] ?? array(), $strict );
		if ( is_wp_error( $success ) ) {
			return $success;
		}

		$failure = self::sanitize_recipients( $input['failure_recipients'] ?? array(), $strict );
		if ( is_wp_error( $failure ) ) {
			return $failure;
		}

		return array(
			'success_recipients' => $success,
			'failure_recipients' => $failure,
			'success_slack'      => Functions::sanitize_rest_boolean( $input['success_slack'] ?? false ),
			'success_discord'    => Functions::sanitize_rest_boolean( $input['success_discord'] ?? false ),
			'failure_slack'      => Functions::sanitize_rest_boolean( $input['failure_slack'] ?? false ),
			'failure_discord'    => Functions::sanitize_rest_boolean( $input['failure_discord'] ?? false ),
		);
	}

	/**
	 * Write the option without autoloading it on a single site.
	 *
	 * A false return from WordPress is a successful no-op when the stored value
	 * already matches. Any other false return is a failed write.
	 *
	 * @param array<string, mixed> $value Normalized policy.
	 * @return bool True when the policy is stored.
	 */
	private static function persist( array $value ): bool {
		if ( is_multisite() ) {
			if ( update_site_option( self::OPTION_KEY, $value ) ) {
				return true;
			}

			return get_site_option( self::OPTION_KEY, null ) === $value;
		}

		if ( update_option( self::OPTION_KEY, $value, false ) ) {
			return true;
		}

		return get_option( self::OPTION_KEY, null ) === $value;
	}

	/**
	 * Fill missing keys from the defaults.
	 *
	 * @param array<string, mixed> $stored Raw option value.
	 * @return array<string, mixed>
	 */
	private static function normalize( array $stored ): array {
		$defaults = self::defaults();
		$clean    = self::sanitize_policy( array_merge( $defaults, $stored ), false );
		if ( is_wp_error( $clean ) ) {
			return $defaults;
		}

		return $clean;
	}

	/**
	 * Keep a unique list of email addresses.
	 *
	 * @param mixed $value  Raw recipients.
	 * @param bool  $strict Whether an invalid address is an error. Reads drop it instead.
	 * @return string[]|\WP_Error
	 */
	private static function sanitize_recipients( $value, bool $strict ) {
		if ( ! is_array( $value ) ) {
			$value = array();
		}

		$recipients = array();
		foreach ( $value as $recipient ) {
			if ( ! is_scalar( $recipient ) ) {
				continue;
			}

			$raw = trim( (string) $recipient );
			if ( '' === $raw ) {
				continue;
			}

			$email = sanitize_email( $raw );
			if ( '' === $email || ! is_email( $email ) ) {
				if ( ! $strict ) {
					continue;
				}

				return new \WP_Error(
					'url_check_notice_email',
					__( 'Enter a valid email address.', 'updatebee' )
				);
			}

			$recipients[ strtolower( $email ) ] = $email;
		}

		$recipients = array_values( $recipients );
		if ( count( $recipients ) > self::MAX_RECIPIENTS ) {
			if ( ! $strict ) {
				return array_slice( $recipients, 0, self::MAX_RECIPIENTS );
			}

			return new \WP_Error(
				'url_check_notice_limit',
				sprintf(
					/* translators: %d: maximum number of email addresses. */
					__( 'Each notice card can have up to %d email addresses.', 'updatebee' ),
					self::MAX_RECIPIENTS
				)
			);
		}

		return $recipients;
	}
}
