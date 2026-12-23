<?php
/**
 * Tests for setup wizard notifications.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Wizard\Notifications;
use UpdateBee\Admin\Wizard\State;
use UpdateBee\Emails\Email_Failures;
use UpdateBee\Emails\Email_Successes;
use UpdateBee\Emails\Email_Updates_Available;
use UpdateBee\Options;

/**
 * Wizard notifications test case.
 */
class WizardNotificationsTest extends TestCase {

	/**
	 * Reset the options cache after each test.
	 */
	protected function tearDown(): void {
		State::flush_cache();
		Options::flush_cache();
		parent::tearDown();
	}

	/**
	 * A wizard with no saved report options starts on plugin defaults, with core emails Off.
	 */
	public function test_fresh_wizard_uses_plugin_defaults_and_core_emails_off(): void {
		$this->stub_option_reads(
			array(
				'admin_email' => 'admin@example.com',
			)
		);

		$current = Notifications::current_form();

		$this->assertFalse( $current['recipientsDiffer'] );
		$this->assertFalse( $current['form']['coreEmails'] );
		$this->assertSame( array( 'admin@example.com' ), $current['form']['recipients'] );
		$this->assertFalse( $current['form']['successes'] );
		$this->assertFalse( $current['form']['failures'] );
		$this->assertTrue( $current['form']['fatals'] );
		$this->assertFalse( $current['form']['available'] );
		$this->assertSame( 'immediately', $current['form']['failureDelivery'] );
		$this->assertSame( 'weekly', $current['form']['availableDelivery'] );
	}

	/**
	 * Saving Policy must not flip first-run notification defaults after a reload.
	 */
	public function test_first_run_keeps_core_emails_off_after_policy_save(): void {
		$this->stub_option_reads(
			array(
				'admin_email'       => 'admin@example.com',
				'updatebee_options' => array(
					'enable_core_emails'    => true,
					'fatal_error_detection' => true,
				),
				'updatebee_wizard'  => array(
					'status'   => 'in_progress',
					'step'     => 'notifications',
					'furthest' => 'notifications',
					'fresh'    => true,
				),
			)
		);

		$current = Notifications::current_form();

		$this->assertFalse( $current['form']['coreEmails'] );
		$this->assertTrue( $current['form']['fatals'] );
		$this->assertFalse( $current['form']['successes'] );
		$this->assertFalse( $current['form']['failures'] );
		$this->assertFalse( $current['form']['available'] );
		$this->assertSame( array( 'admin@example.com' ), $current['form']['recipients'] );
	}

	/**
	 * Saved core and fatal settings load even when no report rows exist.
	 */
	public function test_saved_core_and_fatal_settings_load_without_report_rows(): void {
		$this->stub_option_reads(
			array(
				'admin_email'       => 'admin@example.com',
				'updatebee_options' => array(
					'enable_core_emails'     => true,
					'fatal_error_detection'  => false,
					'fatal_email_recipients' => array( 'ops@example.com' ),
				),
			)
		);

		$current = Notifications::current_form();

		$this->assertFalse( $current['recipientsDiffer'] );
		$this->assertTrue( $current['form']['coreEmails'] );
		$this->assertSame( array( 'ops@example.com' ), $current['form']['recipients'] );
		$this->assertFalse( $current['form']['successes'] );
		$this->assertFalse( $current['form']['failures'] );
		$this->assertFalse( $current['form']['fatals'] );
		$this->assertFalse( $current['form']['available'] );
	}

	/**
	 * Relaunching the wizard on an existing site still loads saved core emails.
	 */
	public function test_relaunched_wizard_loads_saved_core_emails_without_report_rows(): void {
		$this->stub_option_reads(
			array(
				'admin_email'       => 'admin@example.com',
				'updatebee_options' => array(
					'enable_core_emails'     => true,
					'fatal_error_detection'  => false,
					'fatal_email_recipients' => array( 'ops@example.com' ),
				),
				'updatebee_wizard'  => array(
					'status'   => 'in_progress',
					'step'     => 'notifications',
					'furthest' => 'notifications',
					'fresh'    => false,
				),
			)
		);

		$current = Notifications::current_form();

		$this->assertTrue( $current['form']['coreEmails'] );
		$this->assertFalse( $current['form']['fatals'] );
		$this->assertSame( array( 'ops@example.com' ), $current['form']['recipients'] );
	}

	/**
	 * Saved report options prefill the wizard form.
	 */
	public function test_saved_reports_are_loaded(): void {
		$this->stub_option_reads(
			array(
				'admin_email'                        => 'admin@example.com',
				'updatebee_options'                  => array(
					'enable_core_emails'     => false,
					'fatal_error_detection'  => true,
					'fatal_email_recipients' => array( 'ops@example.com' ),
				),
				Email_Successes::OPTIONS_KEY         => array(
					'to_field'      => array( 'ops@example.com' ),
					'send_schedule' => 'immediately',
				),
				Email_Failures::OPTIONS_KEY          => array(
					'to_field'      => array( 'ops@example.com' ),
					'send_schedule' => 'custom',
					'schedule'      => 'weekly',
				),
				Email_Updates_Available::OPTIONS_KEY => array(
					'to_field'      => array( 'ops@example.com' ),
					'send_schedule' => 'custom',
					'schedule'      => 'daily',
				),
			)
		);

		$current = Notifications::current_form();

		$this->assertFalse( $current['form']['coreEmails'] );
		$this->assertSame( array( 'ops@example.com' ), $current['form']['recipients'] );
		$this->assertTrue( $current['form']['successes'] );
		$this->assertSame( 'immediately', $current['form']['successDelivery'] );
		$this->assertTrue( $current['form']['failures'] );
		$this->assertSame( 'weekly', $current['form']['failureDelivery'] );
		$this->assertTrue( $current['form']['available'] );
		$this->assertSame( 'daily', $current['form']['availableDelivery'] );
	}

	/**
	 * Differing recipient lists prefill from the first non-empty list.
	 */
	public function test_mismatched_recipients_prefill_from_the_first_list(): void {
		$this->stub_option_reads(
			array(
				'admin_email'                        => 'admin@example.com',
				'updatebee_options'                  => array(
					'fatal_email_recipients' => array( 'fatal@example.com' ),
				),
				Email_Successes::OPTIONS_KEY         => array(
					'to_field'      => array( 'success@example.com' ),
					'send_schedule' => 'none',
				),
				Email_Failures::OPTIONS_KEY          => array(
					'to_field'      => array( 'fail@example.com' ),
					'send_schedule' => 'none',
				),
				Email_Updates_Available::OPTIONS_KEY => array(
					'to_field'      => array( 'success@example.com' ),
					'send_schedule' => 'none',
				),
			)
		);

		$current = Notifications::current_form();

		$this->assertTrue( $current['recipientsDiffer'] );
		$this->assertSame( array( 'success@example.com' ), $current['form']['recipients'] );
	}

	/**
	 * A non-daily, non-weekly digest prefills as a daily digest.
	 */
	public function test_unknown_digest_prefills_as_daily(): void {
		$this->assertSame(
			'daily',
			Notifications::report_delivery_from_options(
				array(
					'send_schedule' => 'custom',
					'schedule'      => 'twelve-hours',
				)
			)
		);
		$this->assertSame(
			'weekly',
			Notifications::available_delivery_from_options(
				array(
					'schedule' => 'monthly',
				)
			)
		);
	}

	/**
	 * Saving writes core emails, shared recipients, and the four notices.
	 */
	public function test_save_writes_shared_recipients_and_delivery_choices(): void {
		$options = array(
			'admin_email'       => 'admin@example.com',
			'updatebee_options' => array(
				'enable_core_emails'     => true,
				'fatal_error_detection'  => true,
				'fatal_email_recipients' => array(),
			),
		);
		$events  = array();
		$state   = array(
			'options'     => &$options,
			'events'      => &$events,
			'write_fails' => '',
		);
		$this->stub_storage( $state );

		$saved = Notifications::save(
			array(
				'core_emails'        => '0',
				'recipients'         => 'admin@example.com, ops@example.com',
				'successes'          => '1',
				'success_delivery'   => 'weekly',
				'failures'           => '1',
				'failure_delivery'   => 'daily',
				'fatals'             => '1',
				'available'          => '1',
				'available_delivery' => 'weekly',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertFalse( $saved['coreEmails'] );
		$this->assertSame( array( 'admin@example.com', 'ops@example.com' ), $saved['recipients'] );
		$this->assertTrue( $saved['successes'] );
		$this->assertSame( 'weekly', $saved['successDelivery'] );
		$this->assertTrue( $saved['failures'] );
		$this->assertSame( 'daily', $saved['failureDelivery'] );
		$this->assertTrue( $saved['available'] );
		$this->assertSame( 'weekly', $saved['availableDelivery'] );

		$this->assertFalse( $options['updatebee_options']['enable_core_emails'] );
		$this->assertSame(
			array( 'admin@example.com', 'ops@example.com' ),
			$options['updatebee_options']['fatal_email_recipients']
		);
		$this->assertSame( 'custom', $options[ Email_Successes::OPTIONS_KEY ]['send_schedule'] );
		$this->assertSame( 'weekly', $options[ Email_Successes::OPTIONS_KEY ]['schedule'] );
		$this->assertSame(
			array( 'admin@example.com', 'ops@example.com' ),
			$options[ Email_Successes::OPTIONS_KEY ]['to_field']
		);
		$this->assertSame( 'custom', $options[ Email_Failures::OPTIONS_KEY ]['send_schedule'] );
		$this->assertSame( 'daily', $options[ Email_Failures::OPTIONS_KEY ]['schedule'] );
		$this->assertSame( 'custom', $options[ Email_Updates_Available::OPTIONS_KEY ]['send_schedule'] );
		$this->assertSame( 'weekly', $options[ Email_Updates_Available::OPTIONS_KEY ]['schedule'] );
		$this->assertCount( 1, $this->hook_events( $events, Email_Successes::CRON_HOOK ) );
		$this->assertCount( 1, $this->hook_events( $events, Email_Failures::CRON_HOOK ) );
		$this->assertCount( 1, $this->hook_events( $events, Email_Updates_Available::CRON_HOOK ) );
	}

	/**
	 * Continue requires a recipient when any UpdateBee notice is on.
	 */
	public function test_enabled_notice_requires_a_recipient(): void {
		$this->stub_sanitize_helpers();

		$invalid = Notifications::sanitize_input(
			array(
				'fatals'     => '1',
				'recipients' => '',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $invalid );

		$bad_email = Notifications::sanitize_input(
			array(
				'fatals'     => '1',
				'recipients' => 'not-an-email',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $bad_email );
	}

	/**
	 * A failed later report write restores the earlier saves.
	 */
	public function test_save_rolls_back_when_one_report_fails(): void {
		$previous_success = array(
			'to_field'      => array( 'old@example.com' ),
			'send_schedule' => 'none',
			'schedule'      => 'twelve-hours',
		);
		$options          = array(
			'admin_email'                => 'admin@example.com',
			'updatebee_options'          => array(
				'enable_core_emails'     => true,
				'fatal_error_detection'  => true,
				'fatal_email_recipients' => array( 'old@example.com' ),
			),
			Email_Successes::OPTIONS_KEY => $previous_success,
		);
		$events           = array();
		$state            = array(
			'options'     => &$options,
			'events'      => &$events,
			'write_fails' => Email_Failures::OPTIONS_KEY,
		);
		$this->stub_storage( $state );

		$saved = Notifications::save(
			array(
				'core_emails'        => '0',
				'recipients'         => 'admin@example.com',
				'successes'          => '1',
				'success_delivery'   => 'immediately',
				'failures'           => '1',
				'failure_delivery'   => 'immediately',
				'fatals'             => '1',
				'available'          => '0',
				'available_delivery' => 'weekly',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertTrue( $options['updatebee_options']['enable_core_emails'] );
		$this->assertSame( array( 'old@example.com' ), $options['updatebee_options']['fatal_email_recipients'] );
		$this->assertSame( $previous_success, $options[ Email_Successes::OPTIONS_KEY ] );
		$this->assertArrayNotHasKey( Email_Failures::OPTIONS_KEY, $options );
	}

	/**
	 * Stub option reads used by current_form().
	 *
	 * @param array<string, mixed> $options Stored site options.
	 */
	private function stub_option_reads( array $options ): void {
		State::flush_cache();
		Options::flush_cache();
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
		MonkeyFunctions\when( 'sanitize_key' )->alias(
			static function ( $value ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ?? '' );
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
		State::flush_cache();
		Options::flush_cache();
		$this->stub_sanitize_helpers();
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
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
				if ( ! empty( $state['write_fails'] ) && $state['write_fails'] === $key ) {
					return false;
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
