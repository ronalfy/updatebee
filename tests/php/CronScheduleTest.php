<?php
/**
 * Tests for update cron scheduling and weekday rules.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Cron\Days_Schedule;
use UpdateBee\Cron\Schedules;
use UpdateBee\Cron\Updates_Cron;

/**
 * Cron schedule test case.
 */
class CronScheduleTest extends TestCase {

	/**
	 * Stub time and timezone helpers.
	 */
	private function stub_time_helpers(): void {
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
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return (int) $value;
			}
		);
	}

	/**
	 * Test daily except-list yields zero when every day is excluded.
	 */
	public function test_calculate_next_event_daily_all_days_excluded_returns_zero(): void {
		$this->stub_time_helpers();

		$timestamp = Schedules::calculate_next_event(
			array(
				'schedule'   => 'daily',
				'start_time' => '00:00',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			),
			true
		);

		$this->assertSame( 0, $timestamp );
	}

	/**
	 * Test sub-daily allow-list returns a positive timestamp when Saturday is allowed.
	 */
	public function test_calculate_next_event_subdaily_with_allowed_saturday(): void {
		$this->stub_time_helpers();

		$timestamp = Schedules::calculate_next_event(
			array(
				'schedule'   => 'twelve-hours',
				'start_time' => '00:00',
				'days_list'  => array( 7 ),
			),
			false
		);

		$this->assertGreaterThan( 0, $timestamp );
	}

	/**
	 * Test weekday gate blocks plugin updates when today is not allowed.
	 */
	public function test_days_schedule_blocks_plugin_on_disallowed_weekday(): void {
		MonkeyFunctions\expect( 'get_site_option' )
			->with( Updates_Cron::get_option_key( Updates_Cron::CONTEXT_PLUGINS ), array() )
			->andReturn(
				array(
					'schedule'   => 'twelve-hours',
					'start_time' => '00:00',
					'days_list'  => array( 1 ),
				)
			);

		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $datetime, $format ) {
				unset( $datetime );
				if ( 'w' === $format ) {
					return '6';
				}
				return '';
			}
		);

		$allowed = Days_Schedule::apply_weekday_rules(
			true,
			array(
				'schedule'  => 'twelve-hours',
				'days_list' => array( 1 ),
			)
		);

		$this->assertFalse( $allowed );
	}

	/**
	 * Test weekday gate allows theme updates when today is in allow-list.
	 */
	public function test_days_schedule_allows_theme_on_allowed_weekday(): void {
		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $datetime, $format ) {
				unset( $datetime );
				if ( 'w' === $format ) {
					return '6';
				}
				return '';
			}
		);

		$allowed = Days_Schedule::apply_weekday_rules(
			true,
			array(
				'schedule'  => 'twelve-hours',
				'days_list' => array( 7 ),
			)
		);

		$this->assertTrue( $allowed );
	}

	/**
	 * Test daily except-list skips updates on listed weekdays.
	 */
	public function test_days_schedule_daily_except_list(): void {
		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $datetime, $format ) {
				unset( $datetime );
				if ( 'w' === $format ) {
					return '6';
				}
				return '';
			}
		);

		$blocked = Days_Schedule::apply_weekday_rules(
			true,
			array(
				'schedule'  => 'daily',
				'days_list' => array( 7 ),
			)
		);

		$this->assertFalse( $blocked );
	}

	/**
	 * Stub home_url for crontab command hints.
	 */
	private function stub_home_url(): void {
		MonkeyFunctions\when( 'home_url' )->justReturn( 'https://example.com/wp-cron.php?doing_wp_cron' );
	}

	/**
	 * Test daily crontab line at configured time.
	 */
	public function test_crontab_equivalent_daily(): void {
		$this->stub_home_url();

		$text = Schedules::get_crontab_equivalent(
			array(
				'schedule'   => 'daily',
				'start_time' => '03:30',
				'days_list'  => array(),
			),
			'wp_update_plugins'
		);

		$this->assertStringContainsString( 'wp cron event run wp_update_plugins', $text );
		$this->assertStringContainsString( '30 3 * * *', $text );
	}

	/**
	 * Test structured crontab commands are full pasteable lines.
	 */
	public function test_crontab_commands_daily(): void {
		$this->stub_home_url();

		$commands = Schedules::get_crontab_commands(
			array(
				'schedule'   => 'daily',
				'start_time' => '03:30',
				'days_list'  => array(),
			),
			'wp_update_plugins'
		);

		$this->assertCount( 3, $commands );
		$this->assertSame(
			'30 3 * * * cd /tmp/wordpress && wp cron event run wp_update_plugins >/dev/null 2>&1',
			$commands[0]['command']
		);
		$this->assertSame(
			'30 3 * * * php -q /tmp/wordpress/wp-cron.php >/dev/null 2>&1',
			$commands[1]['command']
		);
		$this->assertSame(
			'30 3 * * * curl -s "https://example.com/wp-cron.php?doing_wp_cron" >/dev/null 2>&1',
			$commands[2]['command']
		);
	}

	/**
	 * Test the site-wide spawn lines run every five minutes.
	 */
	public function test_wp_cron_spawn_commands(): void {
		$this->stub_home_url();

		$commands = Schedules::get_wp_cron_spawn_commands();

		$this->assertCount( 3, $commands );
		$this->assertSame( 'WP-CLI (preferred)', $commands[0]['label'] );
		$this->assertSame(
			'*/5 * * * * cd /tmp/wordpress && wp cron event run --due-now >/dev/null 2>&1',
			$commands[0]['command']
		);
		$this->assertSame(
			'*/5 * * * * php -q /tmp/wordpress/wp-cron.php >/dev/null 2>&1',
			$commands[1]['command']
		);
		$this->assertSame(
			'*/5 * * * * curl -s "https://example.com/wp-cron.php?doing_wp_cron" >/dev/null 2>&1',
			$commands[2]['command']
		);
		$this->assertStringContainsString( 'wp cron event run --due-now', $commands[0]['command'] );
		$this->assertStringContainsString( 'wp-cron.php', $commands[1]['command'] );
		$this->assertStringContainsString( 'https://example.com/wp-cron.php?doing_wp_cron', $commands[2]['command'] );
	}

	/**
	 * Test twelve-hours crontab uses midnight and noon hours.
	 */
	public function test_crontab_equivalent_twelve_hours(): void {
		$this->stub_home_url();

		$text = Schedules::get_crontab_equivalent(
			array(
				'schedule'   => 'twelve-hours',
				'start_time' => '00:00',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			),
			'wp_update_themes'
		);

		$this->assertStringContainsString( 'wp cron event run wp_update_themes', $text );
		$this->assertStringContainsString( '0 0,12 * * *', $text );
	}

	/**
	 * Test daily except-list maps to weekday DOW field.
	 */
	public function test_crontab_equivalent_daily_with_except_days(): void {
		$this->stub_home_url();

		$text = Schedules::get_crontab_equivalent(
			array(
				'schedule'   => 'daily',
				'start_time' => '01:15',
				'days_list'  => array( 1, 7 ),
			),
			'wp_version_check'
		);

		$this->assertStringContainsString( '15 1 * * 1-5', $text );
	}

	/**
	 * A failed option write does not touch cron, and a failed clear restores the previous event.
	 */
	public function test_save_cron_options_restores_the_previous_schedule_on_failure(): void {
		$options = array(
			'updatebee_plugin_cron_schedule' => array(
				'schedule'   => 'twelve-hours',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '00:00',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			),
		);
		$events  = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'updatebee-twelve-hours',
						'args'     => array(),
					),
				),
			),
		);
		$state   = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => true,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );

		$failed_write = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_PLUGINS,
			array(
				'schedule'   => 'weekly',
				'day'        => 'tuesday',
				'week'       => '1',
				'start_time' => '02:00',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $failed_write );
		$this->assertSame( 'twelve-hours', $options['updatebee_plugin_cron_schedule']['schedule'] );
		$this->assertArrayHasKey( 2000000000, $events );

		$state['write_fails'] = false;
		$state['clear_fails'] = 1;
		$failed_clear         = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_PLUGINS,
			array(
				'schedule'   => 'weekly',
				'day'        => 'tuesday',
				'week'       => '1',
				'start_time' => '02:00',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $failed_clear );
		$this->assertSame( 'updatebee_cron_schedule_failed', $failed_clear->get_error_code() );
		$this->assertSame(
			array(
				'schedule'   => 'twelve-hours',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '00:00',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			),
			$options['updatebee_plugin_cron_schedule']
		);
		$this->assertSame(
			array(
				2000000000 => array(
					'wp_update_plugins' => array(
						'event' => array(
							'schedule' => 'updatebee-twelve-hours',
							'args'     => array(),
						),
					),
				),
			),
			$events
		);
	}

	/**
	 * A replacement that cannot be queued, and cannot be put back, asks for repair.
	 */
	public function test_incomplete_cron_restore_asks_for_repair(): void {
		$options = array(
			'updatebee_plugin_cron_schedule' => array(
				'schedule'   => 'twelve-hours',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '00:00',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			),
		);
		$events  = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'updatebee-twelve-hours',
						'args'     => array(),
					),
				),
			),
		);
		$state   = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => true,
		);
		$this->stub_cron_storage( $state );
		$failed = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_PLUGINS,
			array(
				'schedule'   => 'weekly',
				'day'        => 'tuesday',
				'week'       => '1',
				'start_time' => '02:00',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'updatebee_cron_schedule_needs_repair', $failed->get_error_code() );
	}

	/**
	 * A failed clear does not add a replacement, and an empty hook can still be repaired.
	 */
	public function test_set_cron_events_stops_when_the_clear_fails(): void {
		$options = array(
			'schedule'   => 'weekly',
			'day'        => 'tuesday',
			'week'       => '1',
			'start_time' => '02:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$events  = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$state   = array(
			'options'        => array(),
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 1,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->assertFalse( Schedules::set_cron_events( $options, 'wp_update_plugins' ) );
		$this->assertSame( 'twicedaily', $events[2000000000]['wp_update_plugins']['event']['schedule'] );

		$events               = array();
		$state['events']      = &$events;
		$state['clear_fails'] = 0;
		$this->assertTrue( Schedules::set_cron_events( $options, 'wp_update_plugins' ) );
		$this->assertSame( 'updatebee-weekly', $events[ array_key_first( $events ) ]['wp_update_plugins']['event']['schedule'] );
	}

	/**
	 * Stub the site option and cron queue used by save_cron_options().
	 *
	 * @param array<string, mixed> $state Mutable option and queue state.
	 */
	private function stub_cron_storage( array &$state ): void {
		$this->stub_time_helpers();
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
				if ( ! empty( $state['write_fails'] ) && 'updatebee_plugin_cron_schedule' === $key ) {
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
				$state['events'][ (int) $timestamp ][ $hook ]['event'] = array(
					'schedule' => (string) $schedule,
					'args'     => $args,
				);
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_schedule_single_event' )->justReturn( true );
	}
}
