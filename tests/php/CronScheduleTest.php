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
	 * An unsaved twicedaily queue shows the live clock and asks for a save.
	 */
	public function test_unapplied_twicedaily_payload_matches_the_live_event(): void {
		$timestamp = strtotime( '2026-12-23 15:15:00 UTC' );
		$this->assertNotFalse( $timestamp );

		$options = array();
		$events  = array(
			$timestamp => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'twicedaily',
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
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$payload = Updates_Cron::get_schedule_payload( Updates_Cron::CONTEXT_PLUGINS );

		$this->assertFalse( $payload['schedule_applied'] );
		$this->assertSame( 'twelve-hours', $payload['schedule'] );
		$this->assertSame( '15:15', $payload['start_time'] );
		$this->assertSame( $timestamp, $payload['timestamp'] );
		$this->assertSame( 0, $payload['pending_check_timestamp'] );
	}

	/**
	 * An unsaved twicedaily queue keeps the live recurring clock when a one-off check is also queued.
	 */
	public function test_unapplied_twicedaily_payload_ignores_a_one_off_check_clock(): void {
		$one_off   = strtotime( '2026-12-23 14:00:00 UTC' );
		$timestamp = strtotime( '2026-12-23 15:15:00 UTC' );
		$this->assertNotFalse( $one_off );
		$this->assertNotFalse( $timestamp );

		$options = array();
		$events  = array(
			$one_off   => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => '',
						'args'     => array(),
					),
				),
			),
			$timestamp => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'twicedaily',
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
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$payload = Updates_Cron::get_schedule_payload( Updates_Cron::CONTEXT_PLUGINS );

		$this->assertFalse( $payload['schedule_applied'] );
		$this->assertSame( 'twelve-hours', $payload['schedule'] );
		$this->assertSame( '15:15', $payload['start_time'] );
		$this->assertSame( $timestamp, $payload['timestamp'] );
		$this->assertSame( $one_off, $payload['pending_check_timestamp'] );
		$this->assertNotSame( '', $payload['pending_check_datetime'] );
	}

	/**
	 * A saved daily schedule stays on the form when Core has restored twicedaily.
	 */
	public function test_saved_daily_payload_keeps_saved_values_when_live_queue_is_twicedaily(): void {
		$timestamp = strtotime( '2026-12-23 19:34:00 UTC' );
		$this->assertNotFalse( $timestamp );

		$options = array(
			'updatebee_core_cron_schedule' => array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			),
		);
		$events  = array(
			$timestamp => array(
				'wp_version_check' => array(
					'event' => array(
						'schedule' => 'twicedaily',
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
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$payload = Updates_Cron::get_schedule_payload( Updates_Cron::CONTEXT_CORE );

		$this->assertFalse( $payload['schedule_applied'] );
		$this->assertSame( 'daily', $payload['schedule'] );
		$this->assertSame( '03:00', $payload['start_time'] );
		$this->assertSame( $timestamp, $payload['timestamp'] );
	}

	/**
	 * A saved daily schedule replaces a native twicedaily Core check.
	 */
	public function test_sync_saved_schedules_restores_daily_core_over_twicedaily(): void {
		$timestamp = 2000000000;
		$options   = array(
			'updatebee_core_cron_schedule' => array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			),
		);
		$events    = array(
			$timestamp => array(
				'wp_version_check' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$state     = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'wp_installing' )->justReturn( false );

		Updates_Cron::sync_saved_schedules();

		$queued = $this->hook_events( $events, 'wp_version_check' );
		$this->assertCount( 1, $queued );
		$this->assertSame( 'updatebee-daily', $queued[0]['schedule'] );
		$this->assertTrue( Updates_Cron::saved_event_is_queued( Updates_Cron::CONTEXT_CORE ) );
		$this->assertSame( 'daily', $options['updatebee_core_cron_schedule']['schedule'] );
		$this->assertSame( '03:00', $options['updatebee_core_cron_schedule']['start_time'] );
	}

	/**
	 * An already matching saved event is left on its current timestamp.
	 */
	public function test_sync_saved_schedules_leaves_a_matching_event_unchanged(): void {
		$timestamp = 2000000000;
		$options   = array(
			'updatebee_core_cron_schedule' => array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			),
		);
		$events    = array(
			$timestamp => array(
				'wp_version_check' => array(
					'event' => array(
						'schedule' => 'updatebee-daily',
						'args'     => array(),
					),
				),
			),
		);
		$state     = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'wp_installing' )->justReturn( false );

		Updates_Cron::sync_saved_schedules();

		$this->assertArrayHasKey( $timestamp, $events );
		$queued = $this->hook_events( $events, 'wp_version_check' );
		$this->assertCount( 1, $queued );
		$this->assertSame( 'updatebee-daily', $queued[0]['schedule'] );
	}

	/**
	 * WordPress keeps its default twicedaily check when no schedule is saved.
	 */
	public function test_sync_saved_schedules_leaves_unsaved_twicedaily_alone(): void {
		$timestamp = 2000000000;
		$options   = array();
		$events    = array(
			$timestamp => array(
				'wp_version_check' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$state     = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'wp_installing' )->justReturn( false );

		Updates_Cron::sync_saved_schedules();

		$this->assertArrayHasKey( $timestamp, $events );
		$queued = $this->hook_events( $events, 'wp_version_check' );
		$this->assertCount( 1, $queued );
		$this->assertSame( 'twicedaily', $queued[0]['schedule'] );
		$this->assertArrayNotHasKey( 'updatebee_core_cron_schedule', $options );
	}

	/**
	 * Repair keeps a pending one-off check beside the restored recurring event.
	 */
	public function test_sync_saved_schedules_keeps_a_pending_one_off_check(): void {
		$one_off   = 1900000000;
		$timestamp = 2000000000;
		$options   = array(
			'updatebee_core_cron_schedule' => array(
				'schedule'   => 'weekly',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			),
		);
		$events    = array(
			$one_off   => array(
				'wp_version_check' => array(
					'one-off' => array(
						'schedule' => '',
						'args'     => array(),
					),
				),
			),
			$timestamp => array(
				'wp_version_check' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$state     = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'wp_installing' )->justReturn( false );

		Updates_Cron::sync_saved_schedules();

		$queued = $this->hook_events( $events, 'wp_version_check' );
		$this->assertCount( 2, $queued );
		$this->assertContains( 'updatebee-weekly', array_column( $queued, 'schedule' ) );
		$this->assertContains( '', array_column( $queued, 'schedule' ) );
		$this->assertArrayHasKey( $one_off, $events );
		$this->assertSame( '', $events[ $one_off ]['wp_version_check']['event']['schedule'] );
		$this->assertTrue( Updates_Cron::saved_event_is_queued( Updates_Cron::CONTEXT_CORE ) );
	}

	/**
	 * A failed replacement restores the previous recurring event and one-off check.
	 */
	public function test_sync_saved_schedules_restores_the_queue_when_replacement_fails(): void {
		$one_off   = 1900000000;
		$timestamp = 2000000000;
		$options   = array(
			'updatebee_core_cron_schedule' => array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			),
		);
		$events    = array(
			$one_off   => array(
				'wp_version_check' => array(
					'one-off' => array(
						'schedule' => '',
						'args'     => array(),
					),
				),
			),
			$timestamp => array(
				'wp_version_check' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$state     = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => 1,
		);
		$this->stub_cron_storage( $state );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'wp_installing' )->justReturn( false );

		Updates_Cron::sync_saved_schedules();

		$queued = $this->hook_events( $events, 'wp_version_check' );
		$this->assertCount( 2, $queued );
		$this->assertContains( 'twicedaily', array_column( $queued, 'schedule' ) );
		$this->assertContains( '', array_column( $queued, 'schedule' ) );
		$this->assertSame( 'twicedaily', $events[ $timestamp ]['wp_version_check']['event']['schedule'] );
		$this->assertSame( '', $events[ $one_off ]['wp_version_check']['event']['schedule'] );
		$this->assertFalse( Updates_Cron::saved_event_is_queued( Updates_Cron::CONTEXT_CORE ) );
	}

	/**
	 * Repair on a subsite request changes only the main-site queue.
	 */
	public function test_sync_saved_schedules_repairs_only_the_main_site_queue(): void {
		$blog_id        = 4;
		$main_timestamp = 2000000000;
		$sub_timestamp  = 2000003600;
		$options        = array(
			'updatebee_core_cron_schedule' => array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			),
		);
		$queues         = array(
			1 => array(
				$main_timestamp => array(
					'wp_version_check' => array(
						'event' => array(
							'schedule' => 'twicedaily',
							'args'     => array(),
						),
					),
				),
			),
			4 => array(
				$sub_timestamp => array(
					'wp_version_check' => array(
						'event' => array(
							'schedule' => 'twicedaily',
							'args'     => array(),
						),
					),
				),
			),
		);
		$state          = array(
			'options'        => &$options,
			'queues'         => &$queues,
			'blog_id'        => &$blog_id,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_multisite_cron_storage( $state );

		Updates_Cron::sync_saved_schedules();

		$this->assertSame( 4, $blog_id );
		$main_queued = $this->hook_events( $queues[1], 'wp_version_check' );
		$this->assertCount( 1, $main_queued );
		$this->assertSame( 'updatebee-daily', $main_queued[0]['schedule'] );
		$sub_queued = $this->hook_events( $queues[4], 'wp_version_check' );
		$this->assertCount( 1, $sub_queued );
		$this->assertSame( 'twicedaily', $sub_queued[0]['schedule'] );
		$this->assertArrayHasKey( $sub_timestamp, $queues[4] );
	}

	/**
	 * A throw during repair still restores the subsite request.
	 */
	public function test_sync_saved_schedules_restores_the_subsite_when_repair_throws(): void {
		$blog_id        = 4;
		$main_timestamp = 2000000000;
		$options        = array(
			'updatebee_core_cron_schedule' => array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:00',
				'day_num'    => '1',
				'days_list'  => array(),
			),
		);
		$queues         = array(
			1 => array(
				$main_timestamp => array(
					'wp_version_check' => array(
						'event' => array(
							'schedule' => 'twicedaily',
							'args'     => array(),
						),
					),
				),
			),
			4 => array(),
		);
		$state          = array(
			'options'        => &$options,
			'queues'         => &$queues,
			'blog_id'        => &$blog_id,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
			'throw_on_main'  => true,
		);
		$this->stub_multisite_cron_storage( $state );

		try {
			Updates_Cron::sync_saved_schedules();
			$this->fail( 'Repair should throw from the main-site queue read.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Main-site cron queue could not be read.', $exception->getMessage() );
		}

		$this->assertSame( 4, $blog_id );
		$this->assertSame( 'twicedaily', $queues[1][ $main_timestamp ]['wp_version_check']['event']['schedule'] );
	}

	/**
	 * A saved weekly schedule stays editable when an immediate check is queued beside it.
	 */
	public function test_saved_weekly_payload_keeps_saved_values_when_one_off_check_is_queued(): void {
		$one_off = strtotime( '2026-12-23 15:15:00 UTC' );
		$this->assertNotFalse( $one_off );

		$options = array();
		$events  = array();
		$state   = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$saved = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_PLUGINS,
			array(
				'schedule'   => 'weekly',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '03:30',
				'day_num'    => '1',
				'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
			)
		);
		$this->assertTrue( $saved );

		$events[ $one_off ]['wp_update_plugins']['one-off'] = array(
			'schedule' => '',
			'args'     => array(),
		);

		$payload = Updates_Cron::get_schedule_payload( Updates_Cron::CONTEXT_PLUGINS );

		$this->assertTrue( $payload['schedule_applied'] );
		$this->assertSame( 'weekly', $payload['schedule'] );
		$this->assertSame( '03:30', $payload['start_time'] );
		$this->assertSame( 'sunday', $payload['day'] );
		$this->assertNotSame( $one_off, $payload['timestamp'] );
		$this->assertSame( $one_off, $payload['pending_check_timestamp'] );
		$this->assertTrue( Updates_Cron::saved_event_is_queued( Updates_Cron::CONTEXT_PLUGINS ) );
	}

	/**
	 * A saved daily except-list stays a daily except-list when an immediate check is queued.
	 */
	public function test_saved_daily_payload_keeps_except_list_when_one_off_check_is_queued(): void {
		$one_off = strtotime( '2026-12-23 15:15:00 UTC' );
		$this->assertNotFalse( $one_off );

		$options = array();
		$events  = array();
		$state   = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$saved = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_PLUGINS,
			array(
				'schedule'   => 'daily',
				'day'        => 'sunday',
				'week'       => '1',
				'start_time' => '04:00',
				'day_num'    => '1',
				'days_list'  => array( 7 ),
			)
		);
		$this->assertTrue( $saved );

		$events[ $one_off ]['wp_update_plugins']['one-off'] = array(
			'schedule' => '',
			'args'     => array(),
		);

		$payload = Updates_Cron::get_schedule_payload( Updates_Cron::CONTEXT_PLUGINS );

		$this->assertTrue( $payload['schedule_applied'] );
		$this->assertSame( 'daily', $payload['schedule'] );
		$this->assertSame( '04:00', $payload['start_time'] );
		$this->assertSame( array( 7 ), $payload['days_list'] );
		$this->assertNotSame( $one_off, $payload['timestamp'] );
		$this->assertSame( $one_off, $payload['pending_check_timestamp'] );
	}

	/**
	 * A saved twelve-hour midnight schedule queues midnight or noon.
	 */
	public function test_saved_twelve_hour_midnight_payload_stays_on_the_grid(): void {
		$options = array();
		$events  = array();
		$state   = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$saved = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_PLUGINS,
			Updates_Cron::get_cron_defaults()
		);
		$this->assertTrue( $saved );

		$payload = Updates_Cron::get_schedule_payload( Updates_Cron::CONTEXT_PLUGINS );
		$clock   = gmdate( 'H:i', (int) $payload['timestamp'] );

		$this->assertTrue( $payload['schedule_applied'] );
		$this->assertSame( '00:00', $payload['start_time'] );
		$this->assertContains( $clock, array( '00:00', '12:00' ) );
		$this->assertSame( 'updatebee-twelve-hours', $events[ (int) $payload['timestamp'] ]['wp_update_plugins']['event']['schedule'] );
	}

	/**
	 * Reset stores the UpdateBee defaults and queues the twelve-hour grid.
	 */
	public function test_reset_queues_updatebee_twelve_hours_at_the_default_start(): void {
		$options = array();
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
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$saved = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_PLUGINS,
			Updates_Cron::get_cron_defaults()
		);
		$this->assertTrue( $saved );

		$payload = Updates_Cron::get_schedule_payload( Updates_Cron::CONTEXT_PLUGINS );
		$clock   = gmdate( 'H:i', (int) $payload['timestamp'] );

		$this->assertSame( Updates_Cron::get_cron_defaults()['schedule'], $options['updatebee_plugin_cron_schedule']['schedule'] );
		$this->assertSame( '00:00', $options['updatebee_plugin_cron_schedule']['start_time'] );
		$this->assertTrue( $payload['schedule_applied'] );
		$this->assertContains( $clock, array( '00:00', '12:00' ) );
		$this->assertCount( 1, $this->hook_events( $events, 'wp_update_plugins' ) );
		$this->assertSame( 'updatebee-twelve-hours', $this->hook_events( $events, 'wp_update_plugins' )[0]['schedule'] );
	}

	/**
	 * Saving core succeeds when two wp_version_check argument lists are queued.
	 */
	public function test_core_save_collapses_duplicate_version_check_events(): void {
		$timestamp = 2000000000;
		$forced    = md5( serialize( array( array(), true ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
		$options   = array();
		$events    = array(
			$timestamp => array(
				'wp_version_check' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
					$forced => array(
						'schedule' => 'twicedaily',
						'args'     => array( array(), true ),
					),
				),
			),
		);
		$state     = array(
			'options'        => &$options,
			'events'         => &$events,
			'write_fails'    => false,
			'clear_fails'    => 0,
			'schedule_fails' => false,
		);
		$this->stub_cron_storage( $state );
		$this->stub_payload_helpers();

		$cleared_empty_only = wp_clear_scheduled_hook( 'wp_version_check' );
		$this->assertSame( 1, $cleared_empty_only );
		$this->assertCount( 1, $this->hook_events( $events, 'wp_version_check' ) );
		$this->assertSame( array( array(), true ), $this->hook_events( $events, 'wp_version_check' )[0]['args'] );

		$events[ $timestamp ]['wp_version_check']['event'] = array(
			'schedule' => 'twicedaily',
			'args'     => array(),
		);

		$saved = Updates_Cron::save_cron_options(
			Updates_Cron::CONTEXT_CORE,
			Updates_Cron::get_cron_defaults()
		);
		$this->assertTrue( $saved );

		$queued = $this->hook_events( $events, 'wp_version_check' );
		$this->assertCount( 1, $queued );
		$this->assertSame( 'updatebee-twelve-hours', $queued[0]['schedule'] );
		$this->assertSame( array(), $queued[0]['args'] );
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
	 * Helpers used when a payload includes crontab commands and a formatted clock.
	 */
	private function stub_payload_helpers(): void {
		$this->stub_home_url();
		MonkeyFunctions\when( 'esc_js' )->returnArg();
		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $datetime, $format = 'Y-m-d H:i:s' ) {
				$timestamp = strtotime( (string) $datetime . ' UTC' );
				if ( false === $timestamp ) {
					$timestamp = time();
				}
				if ( 'w' === $format ) {
					return gmdate( 'w', $timestamp );
				}

				return gmdate( (string) $format, $timestamp );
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
	 * Stub the site option and cron queue used by save_cron_options().
	 *
	 * @param array<string, mixed> $state Mutable option and queue state.
	 */
	private function stub_cron_storage( array &$state ): void {
		$this->stub_time_helpers();
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'wp_installing' )->justReturn( false );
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
			static function ( $hook, $args = array() ) use ( &$state ) {
				if ( ! empty( $state['clear_fails'] ) ) {
					--$state['clear_fails'];
					return false;
				}
				if ( ! is_array( $args ) ) {
					$args = array();
				}
				$cleared = 0;
				foreach ( $state['events'] as $timestamp => $hooks ) {
					if ( ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
						continue;
					}

					foreach ( $hooks[ $hook ] as $signature => $event ) {
						$event_args = isset( $event['args'] ) && is_array( $event['args'] ) ? $event['args'] : array();
						if ( $event_args !== $args ) {
							continue;
						}

						unset( $state['events'][ $timestamp ][ $hook ][ $signature ] );
						++$cleared;
					}

					if ( array() === $state['events'][ $timestamp ][ $hook ] ) {
						unset( $state['events'][ $timestamp ][ $hook ] );
					}
					if ( array() === $state['events'][ $timestamp ] ) {
						unset( $state['events'][ $timestamp ] );
					}
				}
				return $cleared;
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
					if ( is_int( $state['schedule_fails'] ) ) {
						--$state['schedule_fails'];
					}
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

	/**
	 * Stub per-site cron queues and blog switching for network repair.
	 *
	 * @param array<string, mixed> $state Mutable option, queue, and blog state.
	 */
	private function stub_multisite_cron_storage( array &$state ): void {
		$this->stub_time_helpers();
		MonkeyFunctions\when( 'wp_installing' )->justReturn( false );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( true );
		MonkeyFunctions\when( 'get_main_site_id' )->justReturn( 1 );
		MonkeyFunctions\when( 'get_current_blog_id' )->alias(
			static function () use ( &$state ) {
				return (int) $state['blog_id'];
			}
		);
		MonkeyFunctions\when( 'switch_to_blog' )->alias(
			static function ( $site_id ) use ( &$state ) {
				$state['blog_id'] = (int) $site_id;
				return true;
			}
		);
		MonkeyFunctions\when( 'restore_current_blog' )->alias(
			static function () use ( &$state ) {
				$state['blog_id'] = 4;
				return true;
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
		MonkeyFunctions\when( '_get_cron_array' )->alias(
			static function () use ( &$state ) {
				$blog_id = (int) $state['blog_id'];
				if ( ! empty( $state['throw_on_main'] ) && 1 === $blog_id ) {
					throw new \RuntimeException( 'Main-site cron queue could not be read.' );
				}

				return isset( $state['queues'][ $blog_id ] ) && is_array( $state['queues'][ $blog_id ] )
					? $state['queues'][ $blog_id ]
					: array();
			}
		);
		MonkeyFunctions\when( 'wp_unschedule_hook' )->alias(
			static function ( $hook ) use ( &$state ) {
				$blog_id = (int) $state['blog_id'];
				$cleared = 0;
				if ( ! isset( $state['queues'][ $blog_id ] ) || ! is_array( $state['queues'][ $blog_id ] ) ) {
					return 0;
				}

				foreach ( $state['queues'][ $blog_id ] as $timestamp => $hooks ) {
					if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) ) {
						unset( $state['queues'][ $blog_id ][ $timestamp ][ $hook ] );
						if ( array() === $state['queues'][ $blog_id ][ $timestamp ] ) {
							unset( $state['queues'][ $blog_id ][ $timestamp ] );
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
				$blog_id   = (int) $state['blog_id'];
				$signature = array() === $args ? 'event' : md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				$state['queues'][ $blog_id ][ (int) $timestamp ][ $hook ][ $signature ] = array(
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
				$blog_id   = (int) $state['blog_id'];
				$signature = array() === $args ? 'event' : md5( serialize( $args ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize
				$state['queues'][ $blog_id ][ (int) $timestamp ][ $hook ][ $signature ] = array(
					'schedule' => '',
					'args'     => $args,
				);
				return true;
			}
		);
	}
}
