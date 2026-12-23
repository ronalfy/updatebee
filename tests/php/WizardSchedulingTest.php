<?php
/**
 * Tests for setup wizard scheduling.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Wizard\Scheduling;
use UpdateBee\Cron\Updates_Cron;
use UpdateBee\Cron\Wp_Cron_Status;

/**
 * Wizard scheduling test case.
 */
class WizardSchedulingTest extends TestCase {

	/**
	 * Reset cron status after each test.
	 */
	protected function tearDown(): void {
		Wp_Cron_Status::reset_state();
		parent::tearDown();
	}

	/**
	 * A wizard with no saved cron options starts on the mockup defaults.
	 */
	public function test_fresh_wizard_uses_daily_three_am_defaults(): void {
		$this->stub_option_reads( array() );

		$current = Scheduling::current_form();

		$this->assertFalse( $current['schedulesDiffer'] );
		$this->assertSame( 'daily', $current['form']['schedule'] );
		$this->assertSame( '03:00', $current['form']['startTime'] );
		$this->assertSame( array(), $current['form']['daysList'] );
	}

	/**
	 * Matching saved schedules are shown as-is.
	 */
	public function test_matching_saved_schedules_are_loaded(): void {
		$shared = array(
			'schedule'   => 'twelve-hours',
			'day'        => 'sunday',
			'week'       => '1',
			'start_time' => '00:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$this->stub_option_reads(
			array(
				'updatebee_plugin_cron_schedule' => $shared,
				'updatebee_theme_cron_schedule'  => $shared,
				'updatebee_core_cron_schedule'   => $shared,
			)
		);

		$current = Scheduling::current_form();

		$this->assertFalse( $current['schedulesDiffer'] );
		$this->assertSame( 'twelve-hours', $current['form']['schedule'] );
		$this->assertSame( '00:00', $current['form']['startTime'] );
	}

	/**
	 * Differing saved schedules prefill from plugins.
	 */
	public function test_mismatched_schedules_prefill_from_plugins(): void {
		$this->stub_option_reads(
			array(
				'updatebee_plugin_cron_schedule' => array(
					'schedule'   => 'daily',
					'day'        => 'sunday',
					'week'       => '1',
					'start_time' => '03:00',
					'day_num'    => '1',
					'days_list'  => array(),
				),
				'updatebee_theme_cron_schedule'  => array(
					'schedule'   => 'weekly',
					'day'        => 'tuesday',
					'week'       => '1',
					'start_time' => '02:00',
					'day_num'    => '1',
					'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
				),
				'updatebee_core_cron_schedule'   => array(
					'schedule'   => 'twelve-hours',
					'day'        => 'sunday',
					'week'       => '1',
					'start_time' => '00:00',
					'day_num'    => '1',
					'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
				),
			)
		);

		$current = Scheduling::current_form();

		$this->assertTrue( $current['schedulesDiffer'] );
		$this->assertSame( 'daily', $current['form']['schedule'] );
		$this->assertSame( '03:00', $current['form']['startTime'] );
	}

	/**
	 * Daily except-list storage maps onto the days updates should run.
	 */
	public function test_daily_except_list_maps_to_run_days(): void {
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return (int) $value;
			}
		);

		$this->assertSame(
			array( 2, 3, 4, 5, 6, 7 ),
			Scheduling::run_days(
				array(
					'schedule'  => 'daily',
					'days_list' => array( 1 ),
				)
			)
		);
		$this->assertSame(
			array( 1, 2, 3, 4, 5, 6, 7 ),
			Scheduling::run_days(
				array(
					'schedule'  => 'daily',
					'days_list' => array(),
				)
			)
		);
	}

	/**
	 * Saving writes the same schedule onto core, plugins, and themes.
	 */
	public function test_save_writes_the_same_schedule_to_all_three_contexts(): void {
		$options = array();
		$events  = array();
		$state   = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => '',
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );

		$saved = Scheduling::save(
			array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'daily', $saved['schedule'] );
		$this->assertSame( '03:00', $saved['startTime'] );

		foreach ( Updates_Cron::get_contexts() as $context ) {
			$key = Updates_Cron::get_option_key( $context );
			$this->assertSame( 'daily', $options[ $key ]['schedule'] );
			$this->assertSame( '03:00', $options[ $key ]['start_time'] );
			$this->assertSame( array(), $options[ $key ]['days_list'] );
			$this->assertCount( 1, $this->hook_events( $events, Updates_Cron::get_cron_hook( $context ) ) );
			$this->assertSame(
				'updatebee-daily',
				$this->hook_events( $events, Updates_Cron::get_cron_hook( $context ) )[0]['schedule']
			);
		}
	}

	/**
	 * A failed later context restores the earlier saves.
	 */
	public function test_save_rolls_back_when_one_context_fails(): void {
		$previous = array(
			'schedule'   => 'twelve-hours',
			'day'        => 'sunday',
			'week'       => '1',
			'start_time' => '00:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$options  = array(
			'updatebee_plugin_cron_schedule' => $previous,
			'updatebee_theme_cron_schedule'  => $previous,
			'updatebee_core_cron_schedule'   => $previous,
		);
		$events   = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'updatebee-twelve-hours',
						'args'     => array(),
					),
				),
				'wp_update_themes'  => array(
					'event' => array(
						'schedule' => 'updatebee-twelve-hours',
						'args'     => array(),
					),
				),
				'wp_version_check'  => array(
					'event' => array(
						'schedule' => 'updatebee-twelve-hours',
						'args'     => array(),
					),
				),
			),
		);
		$state    = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => 'updatebee_theme_cron_schedule',
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );

		$saved = Scheduling::save(
			array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( $previous, $options['updatebee_plugin_cron_schedule'] );
		$this->assertSame( $previous, $options['updatebee_theme_cron_schedule'] );
		$this->assertSame( $previous, $options['updatebee_core_cron_schedule'] );
		$this->assertSame( 'updatebee-twelve-hours', $events[2000000000]['wp_update_plugins']['event']['schedule'] );
		$this->assertSame( 'updatebee-twelve-hours', $events[2000000000]['wp_update_themes']['event']['schedule'] );
		$this->assertSame( 'updatebee-twelve-hours', $events[2000000000]['wp_version_check']['event']['schedule'] );
	}

	/**
	 * A weekday schedule with no run days is rejected.
	 */
	public function test_empty_run_days_are_rejected(): void {
		$this->stub_sanitize_helpers();

		$daily = Scheduling::sanitize_input(
			array(
				'schedule'   => 'daily',
				'start_time' => '03:00',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $daily );

		$hourly = Scheduling::sanitize_input(
			array(
				'schedule'   => 'hourly',
				'start_time' => '03:00',
				'days_list'  => array(),
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $hourly );
	}

	/**
	 * Stub option reads used by current_form().
	 *
	 * @param array<string, mixed> $options Stored site options.
	 */
	private function stub_option_reads( array $options ): void {
		$this->stub_sanitize_helpers();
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
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return (int) $value;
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
	private function stub_cron_storage( array &$state ): void {
		$this->stub_sanitize_helpers();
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
		MonkeyFunctions\when( 'wp_unschedule_hook' )->alias(
			static function ( $hook ) use ( &$state ) {
				if ( ! empty( $state['clear_fails'] ) ) {
					--$state['clear_fails'];
					return false;
				}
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
				if ( ! empty( $state['schedule_fails'] ) ) {
					return false;
				}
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
