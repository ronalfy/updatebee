<?php
/**
 * Tests for URL-check reporting, alerts, and retention.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Options;
use UpdateBee\Tables\Table_Url_Check_Results;
use UpdateBee\UrlChecks\Alerts;

/**
 * Upcoming summaries and opt-in alerts.
 */
class UrlCheckPhase3Test extends TestCase {

	/**
	 * Mail that Alerts handed to wp_mail().
	 *
	 * @var array<int, array{to: mixed, subject: string, body: string}>
	 */
	private array $mail = array();

	/**
	 * Chat posts handed to wp_safe_remote_post().
	 *
	 * @var array<int, array{url: string, body: string}>
	 */
	private array $posts = array();

	/**
	 * Drop option cache and request doubles.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		unset( $GLOBALS['wpdb'] );
		parent::tearDown();
	}

	/**
	 * The Upcoming query does not load page text or body hashes.
	 */
	public function test_summary_leaves_out_stored_page_text(): void {
		MonkeyFunctions\when( 'wp_is_uuid' )->justReturn( true );

		$wpdb = new class() {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Last select.
			 *
			 * @var string
			 */
			public $sql = '';

			/**
			 * Mock prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Placeholder values.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				return $query . ' ' . (string) ( $args[0] ?? '' );
			}

			/**
			 * Mock get_results.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				$this->sql = $query;
				if ( is_string( $query ) && 1 === preg_match( '/SELECT\s+\*/i', $query ) ) {
					return array();
				}

				return array(
					array(
						'url'                    => 'https://example.com/recipe',
						'label'                  => 'Recipe',
						'required_phrase'        => 'recipe',
						'css_selector'           => '',
						'before_status'          => '200',
						'after_status'           => '500',
						'after_final_url'        => 'https://example.com/recipe/',
						'after_phrase_present'   => '0',
						'after_selector_present' => null,
						'after_error'            => 'timeout',
						'outcome'                => 'regressed',
						'final_url_changed'      => '1',
					),
				);
			}
		};
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double for $wpdb.
		$GLOBALS['wpdb'] = $wpdb;

		$rows = Table_Url_Check_Results::summaries_for_batch( '11111111-1111-4111-8111-111111111111' );

		$this->assertDoesNotMatchRegularExpression( '/SELECT\s+\*/i', (string) $wpdb->sql );
		$this->assertStringContainsString( 'before_error', (string) $wpdb->sql );
		$this->assertStringNotContainsString( 'extracted_text', $wpdb->sql );
		$this->assertStringNotContainsString( 'body_hash', $wpdb->sql );
		$this->assertSame( 'timeout', $rows[0]['error'] );
		$this->assertSame( 'regressed', $rows[0]['outcome'] );
		$this->assertSame( 200, $rows[0]['before_status'] );
		$this->assertSame( 500, $rows[0]['after_status'] );
		$this->assertSame( 'absent', $rows[0]['phrase'] );
		$this->assertNull( $rows[0]['selector'] );
		$this->assertTrue( $rows[0]['final_url_changed'] );
		$this->assertArrayNotHasKey( 'before_extracted_text', $rows[0] );
		$this->assertArrayNotHasKey( 'after_body_hash', $rows[0] );
	}

	/**
	 * An empty follow-up error uses the baseline error. Both errors stay labeled.
	 */
	public function test_summary_error_uses_the_baseline_when_the_follow_up_is_empty(): void {
		$baseline = Table_Url_Check_Results::summary(
			array(
				'outcome'      => 'recovered',
				'before_error' => 'timeout',
				'after_error'  => '',
			)
		);
		$both     = Table_Url_Check_Results::summary(
			array(
				'outcome'      => 'incomplete',
				'before_error' => 'timeout',
				'after_error'  => 'empty response',
			)
		);

		$this->assertSame( 'timeout', $baseline['error'] );
		$this->assertSame( 'Before: timeout After: empty response', $both['error'] );
	}

	/**
	 * Healthy and recovered rows are separate from the failure card.
	 */
	public function test_partition_splits_the_two_cards(): void {
		$parts = Alerts::partition(
			array(
				array( 'outcome' => 'healthy' ),
				array( 'outcome' => 'recovered' ),
				array( 'outcome' => 'regressed' ),
				array( 'outcome' => 'already_failing' ),
				array( 'outcome' => 'incomplete' ),
				array( 'outcome' => 'other' ),
			)
		);

		$this->assertSame(
			array( 'healthy', 'recovered' ),
			array_column( $parts['success'], 'outcome' )
		);
		$this->assertSame(
			array( 'regressed', 'already_failing', 'incomplete' ),
			array_column( $parts['failure'], 'outcome' )
		);
	}

	/**
	 * Each card mails its own rows and neither message includes page text.
	 */
	public function test_send_mails_both_cards_without_page_text(): void {
		$this->stub_delivery(
			array(
				'success_recipients' => array( 'ok@example.com' ),
				'failure_recipients' => array( 'ops@example.com' ),
			)
		);

		Alerts::send(
			array(
				$this->row( 'recovered', 'https://example.com/back', 'EXTRACTED-SECRET-TEXT' ),
				$this->row( 'regressed', 'https://example.com/down', 'EXTRACTED-SECRET-TEXT-AFTER' ),
			)
		);

		$this->assertCount( 2, $this->mail );
		$this->assertSame( array( 'ok@example.com' ), $this->mail[0]['to'] );
		$this->assertStringContainsString( 'Page checks passed on Example Site', $this->mail[0]['subject'] );
		$this->assertStringContainsString( 'https://example.com/back', $this->mail[0]['body'] );
		$this->assertStringContainsString( 'Starting status: 500', $this->mail[0]['body'] );
		$this->assertStringContainsString( 'already failing and came back', $this->mail[0]['body'] );
		$this->assertStringNotContainsString( 'EXTRACTED-SECRET-TEXT', $this->mail[0]['body'] );
		$this->assertStringNotContainsString( 'abc123hashsecret', $this->mail[0]['body'] );
		$this->assertSame( array( 'ops@example.com' ), $this->mail[1]['to'] );
		$this->assertStringContainsString( 'https://example.com/down', $this->mail[1]['body'] );
		$this->assertStringContainsString( 'Regressed', $this->mail[1]['body'] );
		$this->assertStringNotContainsString( 'EXTRACTED-SECRET-TEXT', $this->mail[1]['body'] );
		$this->assertSame( array(), $this->posts );
	}

	/**
	 * An empty recipient list still posts Slack and Discord when those switches are on.
	 */
	public function test_empty_recipients_still_post_chat(): void {
		$this->stub_delivery(
			array(
				'failure_slack'       => true,
				'failure_discord'     => true,
				'slack_webhook_url'   => 'https://hooks.slack.com/services/T/B/X',
				'discord_webhook_url' => 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
			)
		);
		$this->stub_site_options(
			array(
				'slack_webhook_url'   => 'https://hooks.slack.com/services/T/B/X',
				'discord_webhook_url' => 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz',
			)
		);

		Alerts::send(
			array(
				$this->row( 'incomplete', 'https://example.com/slow', 'EXTRACTED-SECRET-TEXT' ),
			)
		);

		$this->assertSame( array(), $this->mail );
		$this->assertCount( 2, $this->posts );
		$this->assertStringContainsString( 'hooks.slack.com', $this->posts[0]['url'] );
		$this->assertStringContainsString( 'discord.com', $this->posts[1]['url'] );
		$this->assertStringContainsString( 'example.com/slow', stripslashes( $this->posts[0]['body'] ) );
		$this->assertStringContainsString( 'example.com/slow', stripslashes( $this->posts[1]['body'] ) );
		$this->assertStringNotContainsString( 'EXTRACTED-SECRET-TEXT', $this->posts[0]['body'] );
		$this->assertStringNotContainsString( 'EXTRACTED-SECRET-TEXT', $this->posts[1]['body'] );
	}

	/**
	 * Both cards off leaves the run unsent.
	 */
	public function test_cards_off_send_nothing(): void {
		$this->stub_delivery( array() );

		Alerts::send(
			array(
				$this->row( 'healthy', 'https://example.com/ok', 'EXTRACTED-SECRET-TEXT' ),
			)
		);

		$this->assertSame( array(), $this->mail );
		$this->assertSame( array(), $this->posts );
	}

	/**
	 * Stub the helpers used to read a notice policy and deliver it.
	 *
	 * @param array<string, mixed> $notices Stored notice policy.
	 */
	private function stub_delivery( array $notices ): void {
		$this->mail  = array();
		$this->posts = array();

		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $option, $fallback = false ) use ( $notices ) {
				if ( 'updatebee_url_check_notices' === $option ) {
					return $notices;
				}

				return $fallback;
			}
		);
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'get_bloginfo' )->alias(
			static function ( $show = '' ) {
				return 'admin_email' === $show ? 'admin@example.com' : 'Example Site';
			}
		);
		MonkeyFunctions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test double for wp_json_encode().
				$encoded = json_encode( $data );
				return is_string( $encoded ) ? $encoded : '';
			}
		);
		MonkeyFunctions\when( 'wp_parse_url' )->alias(
			static function ( $url ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Test double for wp_parse_url().
				$parts = parse_url( (string) $url );
				return is_array( $parts ) ? $parts : false;
			}
		);
		MonkeyFunctions\when( 'wp_mail' )->alias(
			function ( $to, $subject, $body ) {
				$this->mail[] = array(
					'to'      => $to,
					'subject' => (string) $subject,
					'body'    => (string) $body,
				);
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_safe_remote_post' )->alias(
			function ( $url, $args = array() ) {
				$body          = is_array( $args ) && isset( $args['body'] ) ? (string) $args['body'] : '';
				$this->posts[] = array(
					'url'  => (string) $url,
					'body' => $body,
				);

				return array(
					'response' => array(
						'code' => 200,
					),
				);
			}
		);
	}

	/**
	 * Stub the site option that holds webhook URLs.
	 *
	 * @param array<string, mixed> $stored Plugin options.
	 */
	private function stub_site_options( array $stored ): void {
		Options::flush_cache();
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				return array_merge( (array) $defaults, (array) $args );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $fallback = false ) use ( $stored ) {
				if ( 'updatebee_options' === $key ) {
					return $stored;
				}

				return $fallback;
			}
		);
	}

	/**
	 * One result row with page text that must not be reported.
	 *
	 * @param string $outcome        Pair outcome.
	 * @param string $url            Checked URL.
	 * @param string $extracted_text Stored text that alerts must ignore.
	 * @return array<string, mixed>
	 */
	private function row( string $outcome, string $url, string $extracted_text ): array {
		return array(
			'label'                 => 'Recipe',
			'url'                   => $url,
			'outcome'               => $outcome,
			'before_status'         => 500,
			'after_status'          => 'recovered' === $outcome ? 200 : 500,
			'after_final_url'       => $url,
			'required_phrase'       => 'recipe',
			'after_phrase_present'  => 'regressed' === $outcome ? false : true,
			'css_selector'          => '',
			'final_url_changed'     => false,
			'after_error'           => '',
			'before_extracted_text' => $extracted_text,
			'after_extracted_text'  => $extracted_text,
			'before_body_hash'      => 'abc123hashsecret',
			'after_body_hash'       => 'def456hashsecret',
		);
	}
}
