<?php
/**
 * Opt-in email and chat alerts for a finished URL-check pass.
 *
 * @package updatebee
 */

namespace UpdateBee\UrlChecks;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

use UpdateBee\Discord\Discord_Webhook;
use UpdateBee\Slack\Slack_Webhook;
use UpdateBee\Tables\Table_Url_Check_Results;

/**
 * Send the success and failure cards after a follow-up pass.
 *
 * Healthy and recovered rows use the success card. Regressed, already failing,
 * and incomplete rows use the failure card. Mail sends only when that card has
 * a recipient. Slack and Discord post on their own switches, including when the
 * recipient list is empty. One run can send both cards.
 */
class Alerts {

	/**
	 * Outcomes that belong on the success card.
	 *
	 * @var array<int, string>
	 */
	private const SUCCESS_OUTCOMES = array(
		'healthy',
		'recovered',
	);

	/**
	 * Outcomes that belong on the failure card.
	 *
	 * @var array<int, string>
	 */
	private const FAILURE_OUTCOMES = array(
		'regressed',
		'already_failing',
		'incomplete',
	);

	/**
	 * Chat messages stay under Discord's content limit.
	 *
	 * @var int
	 */
	private const CHAT_LIMIT = 1900;

	/**
	 * Load the stored rows for a run and send whatever the cards allow.
	 *
	 * @param string                           $batch_id Version 4 UUID.
	 * @param array<int, array<string, mixed>> $extra    Rows that could not be stored.
	 */
	public static function send_for_batch( string $batch_id, array $extra = array() ): void {
		$rows = Table_Url_Check_Results::rows_for_batch( $batch_id );
		if ( array() !== $extra ) {
			$rows = array_merge( $rows, $extra );
		}

		self::send( $rows );
	}

	/**
	 * Split finished rows and deliver each side that has somewhere to go.
	 *
	 * @param array<int, array<string, mixed>> $rows Result rows for one run.
	 */
	public static function send( array $rows ): void {
		$parts = self::partition( $rows );
		if ( array() === $parts['success'] && array() === $parts['failure'] ) {
			return;
		}

		$policy = Notices::get();
		self::deliver( 'success', $parts['success'], $policy );
		self::deliver( 'failure', $parts['failure'], $policy );
	}

	/**
	 * Group rows by the card that should report them.
	 *
	 * @param array<int, array<string, mixed>> $rows Result rows.
	 * @return array{success: array<int, array<string, mixed>>, failure: array<int, array<string, mixed>>}
	 */
	public static function partition( array $rows ): array {
		$success = array();
		$failure = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$outcome = isset( $row['outcome'] ) ? (string) $row['outcome'] : '';
			if ( in_array( $outcome, self::SUCCESS_OUTCOMES, true ) ) {
				$success[] = $row;
			} elseif ( in_array( $outcome, self::FAILURE_OUTCOMES, true ) ) {
				$failure[] = $row;
			}
		}

		return array(
			'success' => $success,
			'failure' => $failure,
		);
	}

	/**
	 * Send one card when it has rows and a destination.
	 *
	 * @param string                           $side   success or failure.
	 * @param array<int, array<string, mixed>> $rows   Rows for this card.
	 * @param array<string, mixed>             $policy Stored notice policy.
	 */
	private static function deliver( string $side, array $rows, array $policy ): void {
		if ( array() === $rows ) {
			return;
		}

		$prefix     = 'success' === $side ? 'success' : 'failure';
		$recipients = isset( $policy[ $prefix . '_recipients' ] ) && is_array( $policy[ $prefix . '_recipients' ] )
			? $policy[ $prefix . '_recipients' ]
			: array();
		$slack      = ! empty( $policy[ $prefix . '_slack' ] );
		$discord    = ! empty( $policy[ $prefix . '_discord' ] );

		if ( array() === $recipients && ! $slack && ! $discord ) {
			return;
		}

		if ( array() !== $recipients ) {
			self::try_delivery(
				static function () use ( $side, $rows, $recipients ) {
					self::send_email( $side, $rows, $recipients );
				}
			);
		}

		if ( $slack && Slack_Webhook::is_configured() ) {
			self::try_delivery(
				static function () use ( $side, $rows ) {
					Slack_Webhook::post(
						array(
							'text' => self::chat_text( $side, $rows ),
						)
					);
				}
			);
		}

		if ( $discord && Discord_Webhook::is_configured() ) {
			self::try_delivery(
				static function () use ( $side, $rows ) {
					Discord_Webhook::post(
						array(
							'content' => self::chat_text( $side, $rows ),
						)
					);
				}
			);
		}
	}

	/**
	 * Run one notification channel without letting it stop the others.
	 *
	 * A mail or chat failure must not replace the update result or skip a later channel.
	 *
	 * @param callable $send Channel delivery.
	 */
	private static function try_delivery( callable $send ): void {
		try {
			$send();
		} catch ( \Throwable $thrown ) {
			unset( $thrown );
		}
	}

	/**
	 * Mail one card's HTML report.
	 *
	 * @param string                           $side       success or failure.
	 * @param array<int, array<string, mixed>> $rows       Rows for this card.
	 * @param array<int, string>               $recipients To addresses.
	 */
	private static function send_email( string $side, array $rows, array $recipients ): void {
		if ( ! function_exists( 'wp_mail' ) || ! function_exists( 'get_bloginfo' ) ) {
			return;
		}

		$site = sanitize_text_field( (string) get_bloginfo( 'name' ) );
		if ( 'success' === $side ) {
			$subject = sprintf(
				/* translators: %s: site name. */
				__( 'Page checks passed on %s', 'updatebee' ),
				$site
			);
		} else {
			$subject = sprintf(
				/* translators: %s: site name. */
				__( 'Page checks need attention on %s', 'updatebee' ),
				$site
			);
		}

		$headers = array(
			sprintf(
				'From: %s <%s>',
				$site,
				sanitize_text_field( (string) get_bloginfo( 'admin_email' ) )
			),
			'Content-Type: text/html; charset=UTF-8',
		);

		wp_mail( $recipients, $subject, self::email_body( $side, $rows ), $headers );
	}

	/**
	 * HTML body for one card. Page text and body hashes are not included.
	 *
	 * @param string                           $side success or failure.
	 * @param array<int, array<string, mixed>> $rows Rows for this card.
	 * @return string
	 */
	private static function email_body( string $side, array $rows ): string {
		$title = 'success' === $side
			? __( 'Page checks passed', 'updatebee' )
			: __( 'Page checks need attention', 'updatebee' );
		$intro = 'success' === $side
			? __( 'These pages were healthy after the update, or they had been failing and came back.', 'updatebee' )
			: __( 'These pages regressed, were already failing, or the check did not finish.', 'updatebee' );

		$html = '<h2>' . esc_html( $title ) . '</h2><p>' . esc_html( $intro ) . '</p>';
		foreach ( $rows as $row ) {
			$html .= '<ul>';
			foreach ( self::row_lines( $row ) as $line ) {
				$html .= '<li>' . esc_html( $line ) . '</li>';
			}
			$html .= '</ul>';
		}

		return $html;
	}

	/**
	 * Plain-text chat body, clipped to the Discord content limit.
	 *
	 * @param string                           $side success or failure.
	 * @param array<int, array<string, mixed>> $rows Rows for this card.
	 * @return string
	 */
	private static function chat_text( string $side, array $rows ): string {
		$site = function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '';
		if ( 'success' === $side ) {
			$heading = sprintf(
				/* translators: %s: site name. */
				__( 'Page checks passed on %s', 'updatebee' ),
				$site
			);
		} else {
			$heading = sprintf(
				/* translators: %s: site name. */
				__( 'Page checks need attention on %s', 'updatebee' ),
				$site
			);
		}

		$blocks = array( $heading );
		foreach ( $rows as $row ) {
			$blocks[] = implode( "\n", self::row_lines( $row ) );
		}

		$text = implode( "\n\n", $blocks );
		if ( strlen( $text ) <= self::CHAT_LIMIT ) {
			return $text;
		}

		$note = "\n" . __( 'Additional page checks were left out of this message.', 'updatebee' );
		$room = self::CHAT_LIMIT - strlen( $note );
		if ( $room < 1 ) {
			return __( 'Additional page checks were left out of this message.', 'updatebee' );
		}

		return substr( $text, 0, $room ) . $note;
	}

	/**
	 * Lines for one URL. Stored page text and body hashes are not read.
	 *
	 * @param array<string, mixed> $row Result row.
	 * @return array<int, string>
	 */
	private static function row_lines( array $row ): array {
		$label = isset( $row['label'] ) && is_string( $row['label'] ) ? $row['label'] : '';
		$url   = isset( $row['url'] ) && is_string( $row['url'] ) ? $row['url'] : '';
		$name  = '' !== $label ? $label : $url;
		$lines = array( $name );

		if ( '' !== $label && '' !== $url ) {
			$lines[] = $url;
		}

		$outcome = isset( $row['outcome'] ) ? (string) $row['outcome'] : '';
		$lines[] = sprintf(
			/* translators: %s: page-check outcome. */
			__( 'Outcome: %s', 'updatebee' ),
			self::outcome_label( $outcome )
		);
		$lines[] = sprintf(
			/* translators: %s: HTTP status, or a note that it was not recorded. */
			__( 'Starting status: %s', 'updatebee' ),
			self::status_label( $row['before_status'] ?? null )
		);
		$lines[] = sprintf(
			/* translators: %s: HTTP status, or a note that it was not recorded. */
			__( 'Finishing status: %s', 'updatebee' ),
			self::status_label( $row['after_status'] ?? null )
		);

		$final = isset( $row['after_final_url'] ) && is_string( $row['after_final_url'] ) ? $row['after_final_url'] : '';
		if ( '' !== $final ) {
			$lines[] = sprintf(
				/* translators: %s: URL after redirects. */
				__( 'Final URL: %s', 'updatebee' ),
				$final
			);
		}

		$changed = true === ( $row['final_url_changed'] ?? false ) || 1 === ( $row['final_url_changed'] ?? null ) || '1' === ( $row['final_url_changed'] ?? null );
		$lines[] = sprintf(
			/* translators: %s: Yes or No. */
			__( 'Final URL changed: %s', 'updatebee' ),
			$changed ? __( 'Yes', 'updatebee' ) : __( 'No', 'updatebee' )
		);

		$phrase = isset( $row['required_phrase'] ) && is_string( $row['required_phrase'] ) ? $row['required_phrase'] : '';
		if ( '' !== $phrase ) {
			$lines[] = sprintf(
				/* translators: %s: whether the configured phrase was found. */
				__( 'Phrase: %s', 'updatebee' ),
				self::presence_label( $row['after_phrase_present'] ?? null )
			);
		}

		$selector = isset( $row['css_selector'] ) && is_string( $row['css_selector'] ) ? $row['css_selector'] : '';
		if ( '' !== $selector ) {
			$lines[] = sprintf(
				/* translators: %s: whether the configured selector was found. */
				__( 'Selector: %s', 'updatebee' ),
				self::presence_label( $row['after_selector_present'] ?? null )
			);
		}

		if ( 'recovered' === $outcome ) {
			$lines[] = __( 'This page was already failing and came back.', 'updatebee' );
		}

		$error = isset( $row['after_error'] ) && is_string( $row['after_error'] ) ? $row['after_error'] : '';
		if ( '' !== $error ) {
			$lines[] = sprintf(
				/* translators: %s: why the check did not finish. */
				__( 'Error: %s', 'updatebee' ),
				$error
			);
		}

		return $lines;
	}

	/**
	 * Translated outcome name.
	 *
	 * @param string $outcome Stored outcome.
	 * @return string
	 */
	private static function outcome_label( string $outcome ): string {
		switch ( $outcome ) {
			case 'healthy':
				return __( 'Healthy', 'updatebee' );
			case 'already_failing':
				return __( 'Already failing', 'updatebee' );
			case 'recovered':
				return __( 'Recovered', 'updatebee' );
			case 'regressed':
				return __( 'Regressed', 'updatebee' );
			default:
				return __( 'Incomplete', 'updatebee' );
		}
	}

	/**
	 * Status text for a stored code.
	 *
	 * @param mixed $status HTTP status.
	 * @return string
	 */
	private static function status_label( $status ): string {
		if ( is_int( $status ) ) {
			return (string) $status;
		}

		if ( is_string( $status ) && preg_match( '/^\d+$/', $status ) ) {
			return $status;
		}

		return __( 'Not recorded', 'updatebee' );
	}

	/**
	 * Presence text for a configured phrase or selector.
	 *
	 * @param mixed $flag Follow-up flag.
	 * @return string
	 */
	private static function presence_label( $flag ): string {
		if ( true === $flag || 1 === $flag || '1' === $flag ) {
			return __( 'Present', 'updatebee' );
		}

		if ( false === $flag || 0 === $flag || '0' === $flag ) {
			return __( 'Missing', 'updatebee' );
		}

		return __( 'Not confirmed', 'updatebee' );
	}
}
