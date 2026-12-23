<?php
/**
 * Tests for setup wizard security.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Wizard\Security;
use UpdateBee\Cron\Vulnerability_Scan;
use UpdateBee\Options;

/**
 * Wizard security test case.
 */
class WizardSecurityTest extends TestCase {

	/**
	 * Reset the options cache after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		parent::tearDown();
	}

	/**
	 * A wizard with no saved security options starts on plugin defaults.
	 */
	public function test_fresh_wizard_uses_plugin_defaults(): void {
		$this->stub_option_reads( array() );

		$current = Security::current_form();

		$this->assertSame( 0, $current['delayUpdates'] );
		$this->assertFalse( $current['keywordsEnabled'] );
		$this->assertSame( "security\nCSRF\nXSS\nCVE\nSSRF", $current['keywords'] );
		$this->assertFalse( $current['scanEnabled'] );
		$this->assertSame( '00:00', $current['scanStartTime'] );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7 ), $current['scanDaysList'] );
	}

	/**
	 * Saved Advanced settings prefill the wizard form.
	 */
	public function test_saved_security_settings_are_loaded(): void {
		$this->stub_option_reads(
			array(
				'updatebee_options' => array(
					'delay_updates'                   => 3,
					'upgrade_notice_keywords_enabled' => true,
					'upgrade_notice_keywords'         => "hotfix\nCVE",
					'vulnerability_scan_enabled'      => true,
					'vulnerability_scan_start_time'   => '04:30',
					'vulnerability_scan_days_list'    => array( 2, 4, 6 ),
				),
			)
		);

		$current = Security::current_form();

		$this->assertSame( 3, $current['delayUpdates'] );
		$this->assertTrue( $current['keywordsEnabled'] );
		$this->assertSame( "hotfix\nCVE", $current['keywords'] );
		$this->assertTrue( $current['scanEnabled'] );
		$this->assertSame( '04:30', $current['scanStartTime'] );
		$this->assertSame( array( 2, 4, 6 ), $current['scanDaysList'] );
	}

	/**
	 * Saving writes delay, keywords, and scanning, and leaves alert settings alone.
	 */
	public function test_save_writes_delay_keywords_and_scan_settings(): void {
		$options = array(
			'updatebee_options' => array(
				'delay_updates'                          => 0,
				'upgrade_notice_keywords_enabled'        => false,
				'upgrade_notice_keywords'                => "security\nCSRF\nXSS\nCVE\nSSRF",
				'vulnerability_scan_enabled'             => false,
				'vulnerability_scan_start_time'          => '00:00',
				'vulnerability_scan_days_list'           => array( 1, 2, 3, 4, 5, 6, 7 ),
				'vulnerability_scan_alert_emails'        => array( 'alerts@example.com' ),
				'vulnerability_scan_notify_slack'        => true,
				'vulnerability_scan_notify_discord'      => true,
				'vulnerability_scan_trigger_update_cron' => true,
			),
		);
		$events  = array();
		$state   = array(
			'options'       => &$options,
			'events'        => &$events,
			'fail_on_write' => 0,
			'writes'        => 0,
		);
		$this->stub_storage( $state );

		$saved = Security::save(
			array(
				'delay_updates'    => '2',
				'keywords_enabled' => '1',
				'keywords'         => " hotfix \n\nCVE ",
				'scan_enabled'     => '1',
				'scan_start_time'  => '06:15',
				'scan_days_list'   => array( '2', '4', '6' ),
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 2, $saved['delayUpdates'] );
		$this->assertTrue( $saved['keywordsEnabled'] );
		$this->assertSame( "hotfix\nCVE", $saved['keywords'] );
		$this->assertTrue( $saved['scanEnabled'] );
		$this->assertSame( '06:15', $saved['scanStartTime'] );
		$this->assertSame( array( 2, 4, 6 ), $saved['scanDaysList'] );

		$this->assertSame( 2, $options['updatebee_options']['delay_updates'] );
		$this->assertTrue( $options['updatebee_options']['upgrade_notice_keywords_enabled'] );
		$this->assertSame( "hotfix\nCVE", $options['updatebee_options']['upgrade_notice_keywords'] );
		$this->assertTrue( $options['updatebee_options']['vulnerability_scan_enabled'] );
		$this->assertSame( '06:15', $options['updatebee_options']['vulnerability_scan_start_time'] );
		$this->assertSame( array( 2, 4, 6 ), $options['updatebee_options']['vulnerability_scan_days_list'] );
		$this->assertSame( array( 'alerts@example.com' ), $options['updatebee_options']['vulnerability_scan_alert_emails'] );
		$this->assertTrue( $options['updatebee_options']['vulnerability_scan_notify_slack'] );
		$this->assertTrue( $options['updatebee_options']['vulnerability_scan_notify_discord'] );
		$this->assertTrue( $options['updatebee_options']['vulnerability_scan_trigger_update_cron'] );
		$this->assertCount( 1, $this->hook_events( $events, Vulnerability_Scan::HOOK ) );
	}

	/**
	 * Finish requires a keyword when matching is on.
	 */
	public function test_enabled_keywords_require_a_keyword(): void {
		$this->stub_sanitize_helpers();

		$invalid = Security::sanitize_input(
			array(
				'keywords_enabled' => '1',
				'keywords'         => "  \n",
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $invalid );
	}

	/**
	 * Finish requires a weekday when scanning is on.
	 */
	public function test_enabled_scan_requires_a_weekday(): void {
		$this->stub_sanitize_helpers();

		$invalid = Security::sanitize_input(
			array(
				'scan_enabled'   => '1',
				'scan_days_list' => array(),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $invalid );
	}

	/**
	 * A failed later write restores the earlier security saves.
	 */
	public function test_save_rolls_back_when_one_write_fails(): void {
		$previous = array(
			'delay_updates'                   => 1,
			'upgrade_notice_keywords_enabled' => false,
			'upgrade_notice_keywords'         => "security\nCSRF",
			'vulnerability_scan_enabled'      => false,
			'vulnerability_scan_start_time'   => '00:00',
			'vulnerability_scan_days_list'    => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$options  = array(
			'updatebee_options' => $previous,
		);
		$events   = array();
		$state    = array(
			'options'       => &$options,
			'events'        => &$events,
			'fail_on_write' => 3,
			'writes'        => 0,
		);
		$this->stub_storage( $state );

		$saved = Security::save(
			array(
				'delay_updates'    => '5',
				'keywords_enabled' => '1',
				'keywords'         => 'CVE',
				'scan_enabled'     => '1',
				'scan_start_time'  => '08:00',
				'scan_days_list'   => array( 1, 3, 5 ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( $previous, $options['updatebee_options'] );
		$this->assertCount( 0, $this->hook_events( $events, Vulnerability_Scan::HOOK ) );
	}

	/**
	 * Stub option reads used by current_form().
	 *
	 * @param array<string, mixed> $options Stored site options.
	 */
	private function stub_option_reads( array $options ): void {
		$this->stub_sanitize_helpers();
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				if ( ! is_array( $args ) ) {
					$args = array();
				}
				if ( ! is_array( $defaults ) ) {
					$defaults = array();
				}
				return array_merge( $defaults, $args );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) use ( $options ) {
				return array_key_exists( $key, $options ) ? $options[ $key ] : $default_value;
			}
		);
	}

	/**
	 * Shared sanitizers.
	 */
	private function stub_sanitize_helpers(): void {
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'sanitize_textarea_field' )->alias(
			static function ( $value ) {
				return is_string( $value ) ? $value : '';
			}
		);
	}

	/**
	 * Events queued for one hook.
	 *
	 * @param array<int, mixed> $events Cron array.
	 * @param string            $hook   Cron hook.
	 * @return array<int, array{schedule: string, args: array<int, mixed>}> Hook events.
	 */
	private function hook_events( array $events, string $hook ): array {
		$queued = array();
		foreach ( $events as $hooks ) {
			if ( ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
				continue;
			}

			foreach ( $hooks[ $hook ] as $event ) {
				if ( ! is_array( $event ) ) {
					continue;
				}

				$queued[] = array(
					'schedule' => isset( $event['schedule'] ) ? (string) $event['schedule'] : '',
					'args'     => isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array(),
				);
			}
		}

		return $queued;
	}

	/**
	 * Stub the site option and cron queue used by save().
	 *
	 * @param array<string, mixed> $state Mutable option and queue state.
	 */
	private function stub_storage( array &$state ): void {
		$this->stub_sanitize_helpers();
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( true );
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $fallback = false ) {
				if ( 'gmt_offset' === $key ) {
					return 0;
				}
				return $fallback;
			}
		);
		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $datetime, $format ) {
				unset( $datetime );
				if ( 'w' === $format ) {
					return '6';
				}
				return '2026-01-03 12:00:00';
			}
		);
		MonkeyFunctions\when( 'wp_parse_args' )->alias(
			static function ( $args, $defaults ) {
				if ( ! is_array( $args ) ) {
					$args = array();
				}
				if ( ! is_array( $defaults ) ) {
					$defaults = array();
				}
				return array_merge( $defaults, $args );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) use ( &$state ) {
				return array_key_exists( $key, $state['options'] ) ? $state['options'][ $key ] : $default_value;
			}
		);
		MonkeyFunctions\when( 'update_site_option' )->alias(
			static function ( $key, $value ) use ( &$state ) {
				if ( 'updatebee_options' === $key ) {
					++$state['writes'];
					if ( ! empty( $state['fail_on_write'] ) && $state['writes'] === (int) $state['fail_on_write'] ) {
						return false;
					}
				}
				$state['options'][ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'delete_site_option' )->alias(
			static function ( $key ) use ( &$state ) {
				unset( $state['options'][ $key ] );
				return true;
			}
		);
		MonkeyFunctions\when( '_get_cron_array' )->alias(
			static function () use ( &$state ) {
				return $state['events'];
			}
		);
		MonkeyFunctions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( $hook ) use ( &$state ) {
				foreach ( $state['events'] as $timestamp => $hooks ) {
					if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) ) {
						unset( $state['events'][ $timestamp ][ $hook ] );
						if ( array() === $state['events'][ $timestamp ] ) {
							unset( $state['events'][ $timestamp ] );
						}
					}
				}
				return 1;
			}
		);
		MonkeyFunctions\when( 'wp_unschedule_hook' )->alias(
			static function ( $hook ) use ( &$state ) {
				$cleared = 0;
				foreach ( $state['events'] as $timestamp => $hooks ) {
					if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) ) {
						unset( $state['events'][ $timestamp ][ $hook ] );
						if ( array() === $state['events'][ $timestamp ] ) {
							unset( $state['events'][ $timestamp ] );
						}
						++$cleared;
					}
				}
				return $cleared;
			}
		);
		MonkeyFunctions\when( 'wp_schedule_event' )->alias(
			static function ( $timestamp, $schedule, $hook, $args = array() ) use ( &$state ) {
				if ( ! is_array( $args ) ) {
					$args = array();
				}
				$signature = array() === $args ? 'event' : md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				$state['events'][ (int) $timestamp ][ $hook ][ $signature ] = array(
					'schedule' => (string) $schedule,
					'args'     => $args,
				);
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_schedule_single_event' )->alias(
			static function ( $timestamp, $hook, $args = array() ) use ( &$state ) {
				if ( ! is_array( $args ) ) {
					$args = array();
				}
				$signature = array() === $args ? 'event' : md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				$state['events'][ (int) $timestamp ][ $hook ][ $signature ] = array(
					'schedule' => '',
					'args'     => $args,
				);
				return true;
			}
		);
	}
}
