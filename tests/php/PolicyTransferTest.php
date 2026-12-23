<?php
/**
 * Tests for policy import and export.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Policy_Transfer;
use UpdateBee\Admin\Settings_Transfer;
use UpdateBee\Options;

/**
 * Policy transfer test case.
 */
class PolicyTransferTest extends TestCase {

	/**
	 * Slack webhook stored on the site and omitted from a policy.
	 */
	private const WEBHOOK = 'https://hooks.slack.com/services/T00/B00/secret';

	/**
	 * Plugin files reported as installed.
	 *
	 * @var array<string, array<string, string>>
	 */
	public array $installed_plugins = array();

	/**
	 * Theme stylesheets reported as installed.
	 *
	 * @var array<string, object>
	 */
	public array $installed_themes = array();

	/**
	 * Extra delay rows returned with the notes lookup.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $delay_rows = array();

	/**
	 * Plugin table rows created during an apply.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	public array $plugin_rows = array();

	/**
	 * Table write number that should fail. Zero never fails.
	 *
	 * @var int
	 */
	public int $fail_table_write_number = 0;

	/**
	 * Table write numbers that should fail. Combined with fail_table_write_number.
	 *
	 * @var array<int, int>
	 */
	public array $fail_table_write_numbers = array();

	/**
	 * Delay and untested writes seen during an apply.
	 *
	 * @var int
	 */
	public int $table_write_count = 0;

	/**
	 * Cron events passed to wp_schedule_event().
	 *
	 * @var int
	 */
	public int $scheduled_events = 0;

	/**
	 * When true, wp_schedule_event() reports failure.
	 *
	 * @var bool
	 */
	public bool $schedule_event_fails = false;

	/**
	 * How many hook clears leave the queue unchanged.
	 *
	 * @var int
	 */
	public int $clear_hook_failures_remaining = 0;

	/**
	 * When true, sanitize_title( '.' ) is empty, matching WordPress.
	 *
	 * @var bool
	 */
	public bool $empty_root_plugin_block = false;

	/**
	 * Plugin files removed by the all_plugins filter.
	 *
	 * @var array<int, string>
	 */
	public array $hidden_plugin_files = array();

	/**
	 * 1-based updatebee_options write that should fail. Zero disables the failure.
	 *
	 * @var int
	 */
	public int $fail_option_write_number = 0;

	/**
	 * Option writes seen for updatebee_options in this test.
	 *
	 * @var int
	 */
	public int $option_write_count = 0;

	/**
	 * 1-based cron option write that should fail. Zero disables the failure.
	 *
	 * @var int
	 */
	public int $fail_cron_write_number = 0;

	/**
	 * Cron option writes seen in this test.
	 *
	 * @var int
	 */
	public int $cron_write_count = 0;

	/**
	 * Schedule attempts that should fail before later attempts succeed.
	 *
	 * @var int
	 */
	public int $schedule_event_failures_remaining = 0;

	/**
	 * When true, cron option writes are ignored.
	 *
	 * @var bool
	 */
	public bool $cron_option_write_fails = false;

	/**
	 * Cron array returned by _get_cron_array().
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $cron_events = array();

	/**
	 * Queries that wrote to a custom table.
	 *
	 * @var array<int, string>
	 */
	public array $table_writes = array();

	/**
	 * Whether update_site_option ran.
	 *
	 * @var bool
	 */
	public bool $wrote_option = false;

	/**
	 * Stored main options.
	 *
	 * @var array<string, mixed>
	 */
	public array $stored_options = array();

	/**
	 * Stored cron schedule returned for every context.
	 *
	 * @var array<string, mixed>
	 */
	public array $cron_options = array(
		'schedule'   => 'twelve-hours',
		'day'        => 'sunday',
		'week'       => '1',
		'start_time' => '00:00',
		'day_num'    => '1',
		'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
	);

	/**
	 * Clear cached options before each test.
	 */
	protected function setUp(): void {
		parent::setUp();
		Options::flush_cache();
		$this->installed_plugins                 = array();
		$this->installed_themes                  = array();
		$this->delay_rows                        = array();
		$this->plugin_rows                       = array();
		$this->fail_table_write_number           = 0;
		$this->fail_table_write_numbers          = array();
		$this->table_write_count                 = 0;
		$this->scheduled_events                  = 0;
		$this->schedule_event_fails              = false;
		$this->clear_hook_failures_remaining     = 0;
		$this->empty_root_plugin_block           = false;
		$this->hidden_plugin_files               = array();
		$this->fail_option_write_number          = 0;
		$this->option_write_count                = 0;
		$this->fail_cron_write_number            = 0;
		$this->cron_write_count                  = 0;
		$this->schedule_event_failures_remaining = 0;
		$this->cron_option_write_fails           = false;
		$this->cron_events                       = array();
		$this->table_writes                      = array();
		$this->wrote_option                      = false;
		$this->stored_options                    = array();
		$this->stub_environment();
	}

	/**
	 * Clear cached options after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		parent::tearDown();
	}

	/**
	 * Export keeps update rules and leaves out notifications, branding, notes, and skips.
	 */
	public function test_export_includes_rules_and_omits_site_settings(): void {
		$this->cron_options   = array(
			'schedule'   => 'weekly',
			'day'        => 'tuesday',
			'week'       => '1',
			'start_time' => '02:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$this->stored_options = array(
			'plugin_auto_updates_patches_only' => 'on',
			'delay_updates'                    => 3,
			'auto_update_plugins'              => array( 'akismet/akismet.php' ),
			'auto_update_plugins_patches'      => array( 'akismet/akismet.php' ),
			'slack_webhook_url'                => self::WEBHOOK,
			'discord_webhook_url'              => 'https://discord.com/api/webhooks/123/token',
			'branding_name'                    => 'Stored Agency',
			'core_email_recipients'            => array( 'policy-secret@example.com' ),
			'fatal_email_recipients'           => array( 'fatal-secret@example.com' ),
			'skipped_plugin_versions'          => array( 'akismet/akismet.php' => '9.9.9-skip' ),
			'license_key'                      => 'license-secret-key',
		);

		$document = Policy_Transfer::build_document();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit tests run without WordPress loaded.
		$encoded = (string) json_encode( $document );

		$this->assertSame( 'updatebee-policy', $document['format'] );
		$this->assertSame( 1, $document['version'] );
		$this->assertIsArray( $document['options'] );
		$this->assertSame( 'on', $document['options']['plugin_auto_updates_patches_only'] );
		$this->assertSame( 3, $document['options']['delay_updates'] );
		$this->assertArrayNotHasKey( 'emails', $document );
		$this->assertArrayNotHasKey( 'slack_webhook_url', $document['options'] );
		$this->assertArrayNotHasKey( 'branding_name', $document['options'] );
		$this->assertArrayNotHasKey( 'core_email_recipients', $document['options'] );
		$this->assertArrayNotHasKey( 'skipped_plugin_versions', $document['options'] );
		$this->assertArrayNotHasKey( 'license_key', $document['options'] );
		$this->assertIsArray( $document['plugins'] );
		$this->assertTrue( $document['plugins']['akismet/akismet.php']['auto_update'] );
		$this->assertTrue( $document['plugins']['akismet/akismet.php']['patches_only'] );
		$this->assertArrayNotHasKey( 'notes', $document['plugins']['akismet/akismet.php'] );
		$this->assertSame( 'tuesday', $document['schedules']['plugins']['day'] );
		$this->assertSame( '02:00', $document['schedules']['plugins']['start_time'] );
		$this->assertStringNotContainsString( 'policy-secret@example.com', $encoded );
		$this->assertStringNotContainsString( 'fatal-secret@example.com', $encoded );
		$this->assertStringNotContainsString( 'hooks.slack.com', $encoded );
		$this->assertArrayNotHasKey( 'discord_webhook_url', $document['options'] );
		$this->assertStringNotContainsString( 'discord.com', $encoded );
		$this->assertStringNotContainsString( 'Stored Agency', $encoded );
		$this->assertStringNotContainsString( 'policy-private-note', $encoded );
		$this->assertStringNotContainsString( '9.9.9-skip', $encoded );
		$this->assertStringNotContainsString( 'license-secret-key', $encoded );
		$this->assertFalse( $this->wrote_option );
	}

	/**
	 * Preview reports mode, delay, and schedule labels and does not save.
	 */
	public function test_preview_reports_changes_without_writing(): void {
		$this->stored_options = array(
			'delay_updates' => 0,
		);

		$preview = Policy_Transfer::preview_json( $this->policy_json( $this->example_policy() ) );

		$this->assertIsArray( $preview );
		$this->assertSame( 'America/Chicago', $preview['timezone'] );
		$proposed = array();
		$labels   = array();
		foreach ( $preview['settings'] as $row ) {
			$this->assertIsArray( $row );
			$proposed[] = $row['proposed'];
			$labels[]   = $row['label'] . ':' . $row['proposed'];
		}
		$this->assertContains( 'Plugin patches only:On', $labels );
		$this->assertContains( '3 days', $proposed );
		$schedule = '';
		foreach ( $preview['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'schedule:plugins' === $row['id'] ) {
				$schedule = (string) $row['proposed'];
			}
		}
		$this->assertStringContainsString( 'Tuesday', $schedule );
		$this->assertStringContainsString( '2:00 a.m.', $schedule );
		$this->assertStringContainsString( 'America/Chicago', $schedule );
		$this->assertFalse( $this->wrote_option );
		$this->assertSame( array(), $this->table_writes );
		$this->assertSame( 0, $this->stored_options['delay_updates'] );
	}

	/**
	 * Keeping a conflict leaves that rule, and unmatched plugins are not added.
	 */
	public function test_apply_keeps_conflict_and_skips_unmatched_plugin(): void {
		$this->installed_plugins = array(
			'akismet/akismet.php' => array( 'Name' => 'Akismet' ),
			'hello.php'           => array( 'Name' => 'Hello Dolly' ),
			'keep-me/keep-me.php' => array( 'Name' => 'Keep Me' ),
		);
		$this->stored_options    = array(
			'blocked_plugins'         => array( 'akismet' ),
			'auto_update_plugins'     => array( 'keep-me/keep-me.php' ),
			'skipped_plugin_versions' => array( 'akismet/akismet.php' => '9.9.9-skip' ),
			'slack_webhook_url'       => self::WEBHOOK,
			'core_email_recipients'   => array( 'policy-secret@example.com' ),
		);

		$result = Policy_Transfer::apply_json(
			$this->policy_json( $this->plugin_policy() ),
			array(
				'plugins' => array(
					'akismet/akismet.php' => 'keep',
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertContains( 'akismet/akismet.php', $result['kept'] );
		$this->assertContains( 'missing/missing.php', $result['skipped'] );
		$this->assertContains( 'hello.php', $result['applied'] );
		$this->assertNotContains( 'keep-me/keep-me.php', $result['applied'] );
		$this->assertContains( 'akismet', $this->stored_options['blocked_plugins'] );
		$this->assertNotContains( 'akismet/akismet.php', $this->stored_options['auto_update_plugins'] );
		$this->assertNotContains( 'missing/missing.php', $this->stored_options['auto_update_plugins'] );
		$this->assertContains( 'hello.php', $this->stored_options['auto_update_plugins'] );
		$this->assertContains( 'keep-me/keep-me.php', $this->stored_options['auto_update_plugins'] );
		$this->assertSame( '9.9.9-skip', $this->stored_options['skipped_plugin_versions']['akismet/akismet.php'] );
		$this->assertSame( self::WEBHOOK, $this->stored_options['slack_webhook_url'] );
		$this->assertSame( array( 'policy-secret@example.com' ), $this->stored_options['core_email_recipients'] );
		$this->assertSame( array(), $this->table_writes );
	}

	/**
	 * Accepting a conflict overwrites that rule and still leaves notes and skips alone.
	 */
	public function test_apply_accepts_conflict_without_touching_notes_or_skips(): void {
		$this->installed_plugins = array(
			'akismet/akismet.php' => array( 'Name' => 'Akismet' ),
			'keep-me/keep-me.php' => array( 'Name' => 'Keep Me' ),
		);
		$this->stored_options    = array(
			'blocked_plugins'         => array( 'akismet' ),
			'auto_update_plugins'     => array( 'keep-me/keep-me.php' ),
			'skipped_plugin_versions' => array( 'akismet/akismet.php' => '9.9.9-skip' ),
		);

		$result = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'akismet/akismet.php' => array(
							'auto_update'    => true,
							'patches_only'   => false,
							'blocked'        => false,
							'delay_days'     => null,
							'allow_untested' => null,
						),
					),
				)
			),
			array(
				'plugins' => array(
					'akismet/akismet.php' => 'accept',
				),
			)
		);

		$this->assertIsArray( $result );
		$this->assertContains( 'akismet/akismet.php', $result['applied'] );
		$this->assertNotContains( 'akismet', $this->stored_options['blocked_plugins'] );
		$this->assertContains( 'akismet/akismet.php', $this->stored_options['auto_update_plugins'] );
		$this->assertContains( 'keep-me/keep-me.php', $this->stored_options['auto_update_plugins'] );
		$this->assertSame( '9.9.9-skip', $this->stored_options['skipped_plugin_versions']['akismet/akismet.php'] );
		$this->assertSame( array(), $this->table_writes );
	}

	/**
	 * A full settings file is not a policy, and a policy file is not a settings import.
	 */
	public function test_rejects_the_other_document_format(): void {
		$this->stored_options = array(
			'delay_updates'     => 1,
			'slack_webhook_url' => self::WEBHOOK,
		);
		$before               = $this->stored_options;

		$preview = Policy_Transfer::preview_json(
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit tests run without WordPress loaded.
			(string) json_encode(
				array(
					'format'  => 'updatebee-settings',
					'version' => 1,
					'options' => array(
						'delay_updates' => 9,
					),
				)
			)
		);
		$import = Settings_Transfer::import_json( $this->policy_json( $this->example_policy() ) );

		$this->assertInstanceOf( \WP_Error::class, $preview );
		$this->assertInstanceOf( \WP_Error::class, $import );
		$this->assertSame( $before, $this->stored_options );
		$this->assertFalse( $this->wrote_option );
	}

	/**
	 * An export that import would reject is not offered as a download.
	 */
	public function test_export_stops_when_the_document_exceeds_import_limits(): void {
		$plugins = array();
		for ( $index = 0; $index <= Settings_Transfer::MAX_LIST; $index++ ) {
			$plugins[ 'plugin-' . $index . '/plugin.php' ] = true;
		}
		$this->stored_options = array(
			'auto_update_plugins' => array_keys( $plugins ),
		);

		$too_many = Policy_Transfer::export_json();
		$method   = new \ReflectionMethod( Policy_Transfer::class, 'encode_document' );
		$too_big  = $method->invoke(
			null,
			array(
				'plugins' => array(
					'one/one.php' => str_repeat( 'x', Settings_Transfer::MAX_BYTES ),
				),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $too_many );
		$this->assertSame( 'updatebee_policy_too_large', $too_many->get_error_code() );
		$this->assertInstanceOf( \WP_Error::class, $too_big );
		$this->assertSame( 'updatebee_policy_too_large', $too_big->get_error_code() );
	}

	/**
	 * A nested stylesheet is matched in full, and unsafe stylesheet IDs are still rejected.
	 */
	public function test_nested_theme_stylesheet_matches_the_installed_id(): void {
		$this->assertSame( 'collection/child', Settings_Transfer::parse_theme_stylesheet( 'collection/child' ) );
		$this->assertInstanceOf( \WP_Error::class, Settings_Transfer::parse_theme_stylesheet( 'collection/child/more' ) );
		$this->assertInstanceOf( \WP_Error::class, Settings_Transfer::parse_theme_stylesheet( '../child' ) );
		$this->assertInstanceOf( \WP_Error::class, Settings_Transfer::parse_theme_stylesheet( 'collection\\child' ) );

		$this->installed_themes = array(
			'collection/child' => new \stdClass(),
		);
		$rule                   = array(
			'auto_update' => true,
		);
		$preview                = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'themes' => array(
						'collection/child' => $rule,
						'child'            => $rule,
					),
				)
			)
		);

		$this->assertIsArray( $preview );
		$added = array();
		foreach ( $preview['additions'] as $row ) {
			$this->assertIsArray( $row );
			$added[] = $row['id'];
		}
		$unmatched = array();
		foreach ( $preview['unmatched'] as $row ) {
			$this->assertIsArray( $row );
			$unmatched[] = $row['id'];
		}
		$this->assertSame( array( 'collection/child' ), $added );
		$this->assertSame( array( 'child' ), $unmatched );
	}

	/**
	 * Omitted schedule and rule fields stay on the destination, and explicit null clears a field.
	 */
	public function test_sparse_fields_overlay_the_destination(): void {
		$this->installed_plugins = array(
			'hello.php' => array( 'Name' => 'Hello Dolly' ),
		);
		$this->delay_rows        = array(
			array(
				'plugin_slug'            => 'hello.php',
				'delay_days'             => 4,
				'block_untested_updates' => null,
			),
		);
		$this->stored_options    = array(
			'auto_update_translations' => array( 'fr_FR' ),
		);

		$kept    = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'schedules'    => array(
						'plugins' => array(
							'start_time' => '02:00',
						),
					),
					'plugins'      => array(
						'hello.php' => array(
							'auto_update' => true,
						),
					),
					'translations' => array(
						'fr_FR' => array(
							'blocked' => true,
						),
					),
				)
			)
		);
		$cleared = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'plugins'      => array(
						'hello.php' => array(
							'delay_days' => null,
						),
					),
					'translations' => array(
						'fr_FR' => array(
							'auto_update' => false,
						),
					),
				)
			)
		);

		$this->assertIsArray( $kept );
		$schedule = '';
		foreach ( $kept['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'schedule:plugins' === $row['id'] ) {
				$schedule = (string) $row['proposed'];
			}
		}
		$this->assertStringContainsString( 'Every twelve hours', $schedule );
		$this->assertStringContainsString( '2:00 a.m.', $schedule );
		$this->assertStringNotContainsString( 'Tuesday at', $schedule );
		$plugin = '';
		foreach ( array_merge( $kept['additions'], $kept['conflicts'] ) as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'hello.php' === $row['id'] ) {
				$plugin = (string) $row['proposed'];
			}
		}
		$this->assertStringContainsString( 'Auto-update', $plugin );
		$this->assertStringContainsString( '4 days', $plugin );
		$translation = '';
		foreach ( $kept['conflicts'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'fr_FR' === $row['id'] ) {
				$translation = (string) $row['proposed'];
			}
		}
		$this->assertSame( 'Blocked, auto-update', $translation );

		$this->assertIsArray( $cleared );
		$cleared_plugin = '';
		foreach ( $cleared['conflicts'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'hello.php' === $row['id'] ) {
				$cleared_plugin = (string) $row['proposed'];
			}
		}
		$this->assertSame( 'No rule', $cleared_plugin );
		$cleared_translation = '';
		foreach ( $cleared['conflicts'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'fr_FR' === $row['id'] ) {
				$cleared_translation = (string) $row['proposed'];
			}
		}
		$this->assertSame( 'No rule', $cleared_translation );

		$applied = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'start_time' => '02:00',
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $applied );
		$this->assertSame( 'twelve-hours', $this->cron_options['schedule'] );
		$this->assertSame( 'sunday', $this->cron_options['day'] );
		$this->assertSame( '02:00', $this->cron_options['start_time'] );
	}

	/**
	 * A shared directory block stays until every plugin in that directory is unblocked.
	 */
	public function test_shared_plugin_block_stays_until_every_plugin_is_covered(): void {
		$this->installed_plugins = array(
			'vendor/one.php' => array( 'Name' => 'One' ),
			'vendor/two.php' => array( 'Name' => 'Two' ),
			'solo/solo.php'  => array( 'Name' => 'Solo' ),
		);
		$this->stored_options    = array(
			'blocked_plugins' => array( 'vendor', 'solo' ),
		);
		$unblock                 = array(
			'blocked' => false,
		);

		$preview = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'vendor/one.php' => $unblock,
					),
				)
			)
		);
		$this->assertIsArray( $preview );
		$notes = '';
		foreach ( $preview['settings'] as $row ) {
			$this->assertIsArray( $row );
			$notes .= ' ' . (string) $row['proposed'];
		}
		$this->assertStringContainsString( 'Blocked. This directory block stays until the policy covers every plugin in it.', $notes );
		$this->assertStringContainsString( 'vendor/one.php', $notes );
		$this->assertStringContainsString( 'vendor/two.php', $notes );

		$partial = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'vendor/one.php' => $unblock,
					),
				)
			),
			array()
		);
		$this->assertIsArray( $partial );
		$this->assertContains( 'vendor', $this->stored_options['blocked_plugins'] );
		$this->assertContains( 'solo', $this->stored_options['blocked_plugins'] );
		$this->assertContains( 'vendor/one.php', $partial['kept'] );
		$this->assertContains( 'vendor/two.php', $partial['kept'] );

		$complete = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'vendor/one.php' => $unblock,
						'vendor/two.php' => $unblock,
						'solo/solo.php'  => $unblock,
					),
				)
			),
			array(
				'plugins' => array(
					'vendor/one.php' => 'accept',
					'vendor/two.php' => 'accept',
					'solo/solo.php'  => 'accept',
				),
			)
		);
		$this->assertIsArray( $complete );
		$this->assertNotContains( 'vendor', $this->stored_options['blocked_plugins'] );
		$this->assertNotContains( 'solo', $this->stored_options['blocked_plugins'] );
	}

	/**
	 * Daily labels show skipped days, and sub-daily labels show included days.
	 */
	public function test_schedule_labels_follow_the_weekday_list(): void {
		$daily  = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'daily',
							'start_time' => '02:00',
							'days_list'  => array( 1, 7 ),
						),
					),
				)
			)
		);
		$hourly = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'hourly',
							'start_time' => '02:00',
							'days_list'  => array( 2, 4 ),
						),
					),
				)
			)
		);

		$this->assertIsArray( $daily );
		$this->assertIsArray( $hourly );
		$daily_label  = '';
		$hourly_label = '';
		foreach ( $daily['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'schedule:plugins' === $row['id'] ) {
				$daily_label = (string) $row['proposed'];
			}
		}
		foreach ( $hourly['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'schedule:plugins' === $row['id'] ) {
				$hourly_label = (string) $row['proposed'];
			}
		}
		$this->assertStringContainsString( 'Daily at 2:00 a.m., except Sunday, Saturday', $daily_label );
		$this->assertStringContainsString( 'America/Chicago', $daily_label );
		$this->assertStringContainsString( 'Hourly at 2:00 a.m. on Monday, Wednesday', $hourly_label );
	}

	/**
	 * Choose-per-item mode is shown only when automatic updates are also on.
	 */
	public function test_custom_mode_stays_off_without_the_master_switch(): void {
		$off = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'options' => array(
						'plugin_auto_updates_custom' => 'on',
					),
				)
			)
		);
		$on  = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'options' => array(
						'plugin_auto_updates'        => 'on',
						'plugin_auto_updates_custom' => 'on',
					),
				)
			)
		);

		$this->assertIsArray( $off );
		$this->assertIsArray( $on );
		$off_labels = array();
		$on_labels  = array();
		foreach ( $off['settings'] as $row ) {
			$this->assertIsArray( $row );
			$off_labels[] = $row['label'] . ':' . $row['proposed'];
		}
		foreach ( $on['settings'] as $row ) {
			$this->assertIsArray( $row );
			$on_labels[] = $row['proposed'];
		}
		$this->assertContains( 'Plugin updates per plugin:On', $off_labels );
		foreach ( $off_labels as $label ) {
			$this->assertStringNotContainsString( 'Choose per plugin', (string) $label );
		}
		$this->assertContains( 'Choose per plugin', $on_labels );
	}

	/**
	 * A blocked rule still shows the other flags it sets.
	 */
	public function test_blocked_rule_label_includes_auto_update(): void {
		$this->installed_plugins = array(
			'hello.php' => array( 'Name' => 'Hello Dolly' ),
		);
		$preview                 = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'hello.php' => array(
							'auto_update'  => true,
							'patches_only' => true,
							'blocked'      => true,
						),
					),
				)
			)
		);

		$this->assertIsArray( $preview );
		$label = '';
		foreach ( $preview['additions'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'hello.php' === $row['id'] ) {
				$label = (string) $row['proposed'];
			}
		}
		$this->assertSame( 'Blocked, Patches only, Auto-update', $label );
	}

	/**
	 * A failed untested-update write does not leave the delay behind or report success.
	 */
	public function test_failed_untested_write_rolls_back_and_is_not_success(): void {
		$this->installed_plugins       = array(
			'hello.php' => array( 'Name' => 'Hello Dolly' ),
		);
		$this->fail_table_write_number = 2;

		$result = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'hello.php' => array(
							'auto_update'    => true,
							'delay_days'     => 2,
							'allow_untested' => true,
						),
					),
				)
			),
			array()
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( array(), $this->plugin_rows );
		$this->assertArrayNotHasKey( 'auto_update_plugins', $this->stored_options );
	}

	/**
	 * A conflict without a posted choice cannot be applied by the keep default.
	 */
	public function test_missing_conflict_choice_requires_a_new_preview(): void {
		$this->installed_plugins = array(
			'akismet/akismet.php' => array( 'Name' => 'Akismet' ),
		);
		$this->stored_options    = array(
			'blocked_plugins' => array( 'akismet' ),
		);

		$result = Policy_Transfer::apply_json(
			$this->policy_json( $this->plugin_policy() ),
			array()
		);

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_policy_preview_required', $result->get_error_code() );
		$this->assertSame( array( 'akismet' ), $this->stored_options['blocked_plugins'] );
	}

	/**
	 * A failed replacement event is returned, and a healthy matching hook is left alone.
	 */
	public function test_schedule_failures_and_missing_events(): void {
		$this->schedule_event_fails = true;
		$failed                     = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'weekly',
							'day'        => 'tuesday',
							'start_time' => '02:00',
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $failed );
		$this->assertSame( 'updatebee_cron_schedule_failed', $failed->get_error_code() );
		$this->assertSame( 'twelve-hours', $this->cron_options['schedule'] );
		$this->assertSame( array(), $this->cron_events );

		$this->schedule_event_fails = false;
		$this->cron_events          = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$retried                    = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'weekly',
							'day'        => 'tuesday',
							'start_time' => '02:00',
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $retried );
		$this->assertContains( 'updatebee-weekly', $this->queued_schedules( 'wp_update_plugins' ) );

		$this->schedule_event_fails = false;
		$this->cron_options         = array(
			'schedule'   => 'twelve-hours',
			'day'        => 'sunday',
			'week'       => '1',
			'start_time' => '00:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$this->scheduled_events     = 0;
		$this->cron_events          = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'updatebee-twelve-hours',
						'args'     => array(),
					),
				),
			),
		);
		$healthy                    = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'twelve-hours',
							'day'        => 'sunday',
							'week'       => '1',
							'start_time' => '00:00',
							'day_num'    => '1',
							'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $healthy );
		$this->assertSame( 0, $this->scheduled_events );

		$this->cron_events      = array();
		$this->scheduled_events = 0;
		$repaired               = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'twelve-hours',
							'day'        => 'sunday',
							'week'       => '1',
							'start_time' => '00:00',
							'day_num'    => '1',
							'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $repaired );
		$this->assertSame( 1, $this->scheduled_events );

		$this->cron_options = array(
			'schedule'   => 'weekly',
			'day'        => 'tuesday',
			'week'       => '1',
			'start_time' => '02:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$this->cron_events  = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$replaced           = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'weekly',
							'day'        => 'tuesday',
							'start_time' => '02:00',
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $replaced );
		$this->assertSame( array( 'updatebee-weekly' ), $this->queued_schedules( 'wp_update_plugins' ) );
	}

	/**
	 * A destination change after preview is shown again and is not written.
	 */
	public function test_stale_preview_is_returned_instead_of_writing(): void {
		$this->stored_options = array(
			'delay_updates' => 3,
		);
		$raw                  = $this->policy_json(
			array(
				'options' => array(
					'delay_updates' => 3,
				),
			)
		);
		$preview              = Policy_Transfer::preview_json( $raw );
		$this->assertIsArray( $preview );
		$this->assertIsString( $preview['revision'] );

		$this->stored_options['delay_updates'] = 7;
		Options::flush_cache();
		$stale = Policy_Transfer::apply_json( $raw, array(), $preview['revision'] );
		$this->assertInstanceOf( \WP_Error::class, $stale );
		$this->assertSame( 'updatebee_policy_preview_required', $stale->get_error_code() );
		$this->assertSame( 7, $this->stored_options['delay_updates'] );

		$data = $stale->get_error_data();
		$this->assertIsArray( $data );
		$this->assertIsArray( $data['preview'] );
		$current = '';
		foreach ( $data['preview']['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'delay_updates' === $row['id'] ) {
				$current = (string) $row['current'];
			}
		}
		$this->assertSame( '7 days', $current );

		$applied = Policy_Transfer::apply_json( $raw, array(), $data['preview']['revision'] );
		$this->assertIsArray( $applied );
		$this->assertSame( 3, $this->stored_options['delay_updates'] );
	}

	/**
	 * A directory block names every sibling and does not override Keep local.
	 */
	public function test_shared_block_names_siblings_and_respects_keep_local(): void {
		$this->installed_plugins = array(
			'suite/main.php'  => array( 'Name' => 'Main' ),
			'suite/extra.php' => array( 'Name' => 'Extra' ),
		);
		$raw                     = $this->policy_json(
			array(
				'plugins' => array(
					'suite/main.php' => array(
						'blocked' => true,
					),
				),
			)
		);
		$preview                 = Policy_Transfer::preview_json( $raw );
		$this->assertIsArray( $preview );
		$ids = array();
		foreach ( $preview['conflicts'] as $row ) {
			$this->assertIsArray( $row );
			$ids[] = $row['id'];
		}
		$this->assertContains( 'suite/extra.php', $ids );

		$kept = Policy_Transfer::apply_json(
			$raw,
			array(
				'plugins' => array(
					'suite/extra.php' => 'keep',
				),
			),
			$preview['revision']
		);
		$this->assertIsArray( $kept );
		$this->assertContains( 'suite/extra.php', $kept['kept'] );
		$this->assertNotContains( 'suite', $this->stored_options['blocked_plugins'] ?? array() );

		$accepted = Policy_Transfer::apply_json(
			$raw,
			array(
				'plugins' => array(
					'suite/extra.php' => 'accept',
				),
			),
			$preview['revision']
		);
		$this->assertIsArray( $accepted );
		$this->assertContains( 'suite', $this->stored_options['blocked_plugins'] );
		$this->assertContains( 'suite/main.php', $accepted['applied'] );
		$this->assertContains( 'suite/extra.php', $accepted['applied'] );
	}

	/**
	 * A failed cron write does not reschedule, and a failed clear is not success.
	 */
	public function test_schedule_write_and_clear_failures_restore_the_previous_queue(): void {
		$this->cron_option_write_fails = true;
		$this->scheduled_events        = 0;
		$failed_write                  = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'weekly',
							'day'        => 'tuesday',
							'start_time' => '02:00',
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $failed_write );
		$this->assertSame( 'twelve-hours', $this->cron_options['schedule'] );
		$this->assertSame( 0, $this->scheduled_events );

		$this->cron_option_write_fails       = false;
		$this->clear_hook_failures_remaining = 1;
		$this->cron_events                   = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'updatebee-twelve-hours',
						'args'     => array(),
					),
				),
			),
		);
		$before_clear                        = array(
			'options' => $this->cron_options,
			'events'  => $this->cron_events,
		);
		$failed_clear                        = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'weekly',
							'day'        => 'tuesday',
							'start_time' => '02:00',
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $failed_clear );
		$this->assertSame( 'updatebee_cron_schedule_failed', $failed_clear->get_error_code() );
		$this->assertSame( $before_clear['options'], $this->cron_options );
		$this->assertSame( $before_clear['events'], $this->cron_events );
	}

	/**
	 * An omitted days_list keeps the same weekdays when daily and sub-daily switch.
	 */
	public function test_omitted_days_list_preserves_weekday_intent(): void {
		$this->cron_options = array(
			'schedule'   => 'daily',
			'day'        => 'sunday',
			'week'       => '1',
			'start_time' => '00:00',
			'day_num'    => '1',
			'days_list'  => array(),
		);
		$six_hours          = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'six-hours',
							'start_time' => '00:00',
						),
					),
				)
			)
		);
		$this->assertIsArray( $six_hours );
		$label = '';
		foreach ( $six_hours['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'schedule:plugins' === $row['id'] ) {
				$label = (string) $row['proposed'];
			}
		}
		$this->assertStringContainsString( 'Every six hours', $label );
		$this->assertStringContainsString( 'Sunday', $label );
		$this->assertStringNotContainsString( 'on no weekdays', $label );

		$applied = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'six-hours',
							'start_time' => '00:00',
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $applied );
		$this->assertSame( array( 1, 2, 3, 4, 5, 6, 7 ), $this->cron_options['days_list'] );

		$this->cron_options['schedule']  = 'six-hours';
		$this->cron_options['days_list'] = array( 1, 2, 3, 4, 5, 6, 7 );
		$this->cron_events               = array();
		$daily                           = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'daily',
							'start_time' => '00:00',
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $daily );
		$this->assertSame( array(), $this->cron_options['days_list'] );

		$this->cron_options = array(
			'schedule'   => 'daily',
			'day'        => 'sunday',
			'week'       => '1',
			'start_time' => '00:00',
			'day_num'    => '1',
			'days_list'  => array(),
		);
		$this->cron_events  = array();
		$explicit           = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'six-hours',
							'start_time' => '00:00',
							'days_list'  => array( 2 ),
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $explicit );
		$this->assertSame( array( 2 ), $this->cron_options['days_list'] );

		$empty = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'six-hours',
							'start_time' => '00:00',
							'days_list'  => array(),
						),
					),
				)
			)
		);
		$this->assertIsArray( $empty );
		$empty_label = '';
		foreach ( $empty['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'schedule:plugins' === $row['id'] ) {
				$empty_label = (string) $row['proposed'];
			}
		}
		$this->assertStringContainsString( 'on no weekdays', $empty_label );
	}

	/**
	 * A root plugin file cannot store a block, and its other fields still apply.
	 */
	public function test_unsupported_root_plugin_block_is_skipped_and_other_fields_apply(): void {
		$this->empty_root_plugin_block = true;
		$this->installed_plugins       = array(
			'hello.php' => array( 'Name' => 'Hello Dolly' ),
		);
		$preview                       = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'hello.php' => array(
							'blocked'     => true,
							'auto_update' => true,
						),
					),
				)
			)
		);
		$this->assertIsArray( $preview );
		$unsupported = '';
		$addition    = '';
		foreach ( $preview['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'unsupported-block:hello.php' === $row['id'] ) {
				$unsupported = (string) $row['proposed'];
			}
		}
		foreach ( $preview['additions'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'hello.php' === $row['id'] ) {
				$addition = (string) $row['proposed'];
			}
		}
		$this->assertSame( 'Unsupported', $unsupported );
		$this->assertStringNotContainsString( 'Blocked', $addition );

		$applied = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'hello.php' => array(
							'blocked'     => true,
							'auto_update' => true,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $applied );
		$this->assertContains( 'hello.php', $applied['applied'] );
		$this->assertNotContains( 'hello.php', $applied['skipped'] );
		$this->assertContains( 'hello.php', $this->stored_options['auto_update_plugins'] );
		$this->assertNotContains( '', $this->stored_options['blocked_plugins'] ?? array() );

		$block_only = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'hello.php' => array(
							'blocked' => true,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $block_only );
		$this->assertContains( 'hello.php', $block_only['skipped'] );
		$this->assertNotContains( 'hello.php', $block_only['applied'] );
	}

	/**
	 * A shared theme key changes only when every theme that uses it accepts.
	 */
	public function test_shared_theme_block_names_the_omitted_theme(): void {
		$this->installed_themes = array(
			'ThemeOne' => (object) array( 'Name' => 'One' ),
			'themeone' => (object) array( 'Name' => 'Two' ),
		);
		$raw                    = $this->policy_json(
			array(
				'themes' => array(
					'ThemeOne' => array(
						'blocked' => true,
					),
				),
			)
		);
		$preview                = Policy_Transfer::preview_json( $raw );
		$this->assertIsArray( $preview );
		$ids = array();
		foreach ( $preview['conflicts'] as $row ) {
			$this->assertIsArray( $row );
			$ids[] = $row['id'];
		}
		$this->assertContains( 'themeone', $ids );

		$kept = Policy_Transfer::apply_json(
			$raw,
			array(
				'themes' => array(
					'themeone' => 'keep',
				),
			),
			$preview['revision']
		);
		$this->assertIsArray( $kept );
		$this->assertNotContains( 'themeone', $this->stored_options['blocked_themes'] ?? array() );

		$this->installed_themes = array(
			'OnlyOne' => (object) array( 'Name' => 'Only' ),
		);
		$one                    = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'themes' => array(
						'OnlyOne' => array(
							'blocked' => true,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $one );
		$this->assertContains( 'onlyone', $this->stored_options['blocked_themes'] );
	}

	/**
	 * The mode row stays, and flags it does not describe are still shown.
	 */
	public function test_mode_preview_shows_flags_the_mode_does_not_disclose(): void {
		$both    = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'options' => array(
						'plugin_updates_disabled' => 'on',
						'plugin_auto_updates'     => 'on',
					),
				)
			)
		);
		$patches = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'options' => array(
						'plugin_auto_updates'              => 'on',
						'plugin_auto_updates_patches_only' => 'on',
					),
				)
			)
		);
		$this->assertIsArray( $both );
		$this->assertIsArray( $patches );
		$both_proposed    = array();
		$patches_proposed = array();
		$patches_labels   = array();
		foreach ( $both['settings'] as $row ) {
			$this->assertIsArray( $row );
			$both_proposed[] = $row['proposed'];
			if ( isset( $row['id'] ) && 'plugin_auto_updates' === $row['id'] ) {
				$both_proposed[] = 'auto:' . $row['proposed'];
			}
		}
		foreach ( $patches['settings'] as $row ) {
			$this->assertIsArray( $row );
			$patches_proposed[] = $row['proposed'];
			$patches_labels[]   = $row['label'] . ':' . $row['proposed'];
		}
		$this->assertContains( 'Disabled', $both_proposed );
		$this->assertContains( 'auto:On', $both_proposed );
		$this->assertContains( 'Automatic', $patches_proposed );
		$this->assertContains( 'Plugin patches only:On', $patches_labels );
	}

	/**
	 * A delay above the import maximum is clamped on save and rejected on export.
	 */
	public function test_delay_above_the_maximum_is_rejected_on_export_and_stored_at_the_limit(): void {
		$saved = \UpdateBee\Tables\Table_Plugins::save_delay_settings( 'akismet/akismet.php', 4000 );
		$this->assertIsArray( $saved );
		$this->assertSame( 3650, $saved['delay_days'] );

		$this->delay_rows = array(
			array(
				'plugin_slug'            => 'akismet/akismet.php',
				'delay_days'             => 4000,
				'block_untested_updates' => null,
			),
		);
		$encoded          = Policy_Transfer::export_json();
		$this->assertInstanceOf( \WP_Error::class, $encoded );
		$this->assertStringContainsString( 'akismet/akismet.php', $encoded->get_error_message() );
		$this->assertStringContainsString( '3650', $encoded->get_error_message() );

		$this->delay_rows        = array();
		$this->plugin_rows       = array();
		$this->installed_plugins = array(
			'akismet/akismet.php' => array( 'Name' => 'Akismet' ),
		);
		$imported                = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'akismet/akismet.php' => array(
							'delay_days' => 3650,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $imported );
		$this->assertSame( 3650, $this->plugin_rows['akismet/akismet.php']['delay_days'] );
	}

	/**
	 * A later list write restores the lists that already changed.
	 */
	public function test_list_write_failure_restores_the_lists_already_saved(): void {
		$this->installed_plugins        = array(
			'hello.php' => array( 'Name' => 'Hello Dolly' ),
		);
		$this->stored_options           = array(
			'auto_update_plugins' => array( 'other/plugin.php' ),
		);
		$before                         = $this->stored_options;
		$this->fail_option_write_number = 2;
		$result                         = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'hello.php' => array(
							'auto_update' => true,
							'blocked'     => true,
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $before['auto_update_plugins'], $this->stored_options['auto_update_plugins'] );
		$this->assertNotContains( 'hello.php', $this->stored_options['auto_update_plugins'] );
		$this->assertNotContains( '.', $this->stored_options['blocked_plugins'] ?? array() );
	}

	/**
	 * A failed table restore does not skip the remaining undo rows.
	 */
	public function test_table_rollback_continues_after_a_restore_failure(): void {
		$this->installed_plugins        = array(
			'a/a.php' => array( 'Name' => 'A' ),
			'b/b.php' => array( 'Name' => 'B' ),
			'c/c.php' => array( 'Name' => 'C' ),
		);
		$this->plugin_rows              = array(
			'a/a.php' => array(
				'notes'                  => 'keep',
				'delay_days'             => null,
				'block_untested_updates' => null,
			),
			'b/b.php' => array(
				'notes'                  => 'keep',
				'delay_days'             => null,
				'block_untested_updates' => null,
			),
			'c/c.php' => array(
				'notes'                  => 'keep',
				'delay_days'             => null,
				'block_untested_updates' => null,
			),
		);
		$this->fail_table_write_numbers = array( 3, 4 );
		$result                         = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'a/a.php' => array(
							'delay_days' => 4,
						),
						'b/b.php' => array(
							'delay_days' => 4,
						),
						'c/c.php' => array(
							'delay_days' => 4,
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertNull( $this->plugin_rows['a/a.php']['delay_days'] );
		$this->assertSame( 4, $this->plugin_rows['b/b.php']['delay_days'] );
		$this->assertNull( $this->plugin_rows['c/c.php']['delay_days'] );
	}

	/**
	 * A plugin hidden by all_plugins still keeps a shared directory block from clearing.
	 */
	public function test_hidden_plugin_sibling_keeps_the_shared_block(): void {
		$this->installed_plugins   = array(
			'suite/main.php'  => array( 'Name' => 'Main' ),
			'suite/extra.php' => array( 'Name' => 'Extra' ),
		);
		$this->hidden_plugin_files = array( 'suite/extra.php' );
		$this->stored_options      = array(
			'blocked_plugins' => array( 'suite' ),
		);
		$result                    = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'suite/main.php' => array(
							'blocked' => false,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $result );
		$this->assertContains( 'suite', $this->stored_options['blocked_plugins'] );
	}

	/**
	 * A failed repair of an already saved schedule puts the previous event back.
	 */
	public function test_failed_matching_schedule_repair_keeps_the_previous_event(): void {
		$this->cron_options                      = array(
			'schedule'   => 'weekly',
			'day'        => 'tuesday',
			'week'       => '1',
			'start_time' => '02:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$this->cron_events                       = array(
			2000000000 => array(
				'wp_update_plugins' => array(
					'event' => array(
						'schedule' => 'twicedaily',
						'args'     => array(),
					),
				),
			),
		);
		$before                                  = $this->cron_events;
		$this->schedule_event_failures_remaining = 1;
		$result                                  = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'weekly',
							'day'        => 'tuesday',
							'start_time' => '02:00',
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'updatebee_cron_schedule_failed', $result->get_error_code() );
		$this->assertSame( $before, $this->cron_events );
	}

	/**
	 * A later schedule failure restores options and the earlier schedule.
	 */
	public function test_later_schedule_failure_restores_earlier_writes(): void {
		$this->stored_options         = array(
			'plugin_auto_updates' => 'off',
		);
		$this->fail_cron_write_number = 2;
		$before_options               = $this->stored_options;
		$before_cron                  = $this->cron_options;
		$result                       = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'options'   => array(
						'plugin_auto_updates' => 'on',
					),
					'schedules' => array(
						'plugins' => array(
							'schedule'   => 'weekly',
							'day'        => 'tuesday',
							'start_time' => '02:00',
						),
						'themes'  => array(
							'schedule'   => 'daily',
							'start_time' => '03:00',
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( $before_options, $this->stored_options );
		$this->assertSame( $before_cron, $this->cron_options );
		$this->assertSame( array(), $this->cron_events );
	}

	/**
	 * A delay-only change keeps a numeric directory block id as a string.
	 */
	public function test_numeric_directory_block_stays_a_string_when_only_the_delay_changes(): void {
		$this->installed_plugins = array(
			'123/plugin.php' => array( 'Name' => 'Numbers' ),
		);
		$this->stored_options    = array(
			'blocked_plugins' => array( '123' ),
		);
		$raw                     = $this->policy_json(
			array(
				'plugins' => array(
					'123/plugin.php' => array(
						'delay_days' => 4,
					),
				),
			)
		);
		$preview                 = Policy_Transfer::preview_json( $raw );
		$this->assertIsArray( $preview );
		$choices = array();
		if ( array() !== $preview['conflicts'] ) {
			$choices = array(
				'plugins' => array(
					'123/plugin.php' => 'accept',
				),
			);
		}
		$result = Policy_Transfer::apply_json( $raw, $choices, $preview['revision'] );
		$this->assertIsArray( $result );
		$this->assertSame( array( '123' ), $this->stored_options['blocked_plugins'] );
		$this->assertSame( 4, $this->plugin_rows['123/plugin.php']['delay_days'] );
	}

	/**
	 * A plugin hidden from the filtered list keeps a new shared block from being stored.
	 */
	public function test_hidden_sibling_prevents_a_new_shared_block(): void {
		$this->installed_plugins   = array(
			'suite/main.php'  => array( 'Name' => 'Main' ),
			'suite/extra.php' => array( 'Name' => 'Extra' ),
		);
		$this->hidden_plugin_files = array( 'suite/extra.php' );
		$preview                   = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'suite/main.php' => array(
							'blocked'     => true,
							'auto_update' => true,
						),
					),
				)
			)
		);
		$this->assertIsArray( $preview );
		$proposed = array();
		foreach ( array_merge( $preview['settings'], $preview['additions'] ) as $row ) {
			$this->assertIsArray( $row );
			$proposed[] = ( $row['id'] ?? '' ) . ':' . ( $row['proposed'] ?? '' );
		}
		$this->assertContains( 'unapprovable-block:suite:Cannot be applied', $proposed );
		$this->assertNotContains( 'suite/main.php:Blocked', $proposed );

		$applied = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'suite/main.php' => array(
							'blocked'     => true,
							'auto_update' => true,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $applied );
		$this->assertNotContains( 'suite', $this->stored_options['blocked_plugins'] ?? array() );
		$this->assertContains( 'suite/main.php', $this->stored_options['auto_update_plugins'] );
	}

	/**
	 * A delay-only sibling does not authorize a shared block.
	 */
	public function test_delay_only_sibling_does_not_authorize_a_shared_block(): void {
		$this->installed_plugins = array(
			'suite/main.php'  => array( 'Name' => 'Main' ),
			'suite/extra.php' => array( 'Name' => 'Extra' ),
		);
		$preview                 = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'suite/main.php'  => array(
							'blocked' => true,
						),
						'suite/extra.php' => array(
							'delay_days' => 3,
						),
					),
				)
			)
		);
		$this->assertIsArray( $preview );
		$proposed = array();
		foreach ( $preview['settings'] as $row ) {
			$this->assertIsArray( $row );
			$proposed[] = ( $row['id'] ?? '' ) . ':' . ( $row['proposed'] ?? '' );
		}
		$this->assertContains( 'unapprovable-block:suite:Cannot be applied', $proposed );
		$applied = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'suite/main.php'  => array(
							'blocked' => true,
						),
						'suite/extra.php' => array(
							'delay_days' => 3,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $applied );
		$this->assertNotContains( 'suite', $this->stored_options['blocked_plugins'] ?? array() );
		$this->assertSame( 3, $this->plugin_rows['suite/extra.php']['delay_days'] );
	}

	/**
	 * An unmatched plugin rule cannot create a block conflict for an installed sibling.
	 */
	public function test_unmatched_rule_cannot_block_an_installed_sibling(): void {
		$this->installed_plugins = array(
			'suite/main.php' => array( 'Name' => 'Main' ),
		);
		$preview                 = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'suite/missing.php' => array(
							'blocked' => true,
						),
					),
				)
			)
		);
		$this->assertIsArray( $preview );
		$this->assertSame( array(), $preview['conflicts'] );
		$unmatched = array();
		foreach ( $preview['unmatched'] as $row ) {
			$this->assertIsArray( $row );
			$unmatched[] = $row['id'];
		}
		$this->assertContains( 'suite/missing.php', $unmatched );
		$applied = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'suite/missing.php' => array(
							'blocked' => true,
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $applied );
		$this->assertContains( 'suite/missing.php', $applied['skipped'] );
		$this->assertNotContains( 'suite', $this->stored_options['blocked_plugins'] ?? array() );
	}

	/**
	 * Rollback writes a legacy delay above the save cap back unchanged.
	 */
	public function test_rollback_restores_a_delay_above_the_save_cap(): void {
		$this->installed_plugins       = array(
			'a/a.php' => array( 'Name' => 'A' ),
			'b/b.php' => array( 'Name' => 'B' ),
		);
		$this->plugin_rows             = array(
			'a/a.php' => array(
				'notes'                  => 'keep',
				'delay_days'             => 4000,
				'block_untested_updates' => null,
			),
		);
		$this->delay_rows              = array(
			array(
				'plugin_slug'            => 'a/a.php',
				'delay_days'             => 4000,
				'block_untested_updates' => null,
			),
		);
		$this->fail_table_write_number = 2;
		$result                        = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'plugins' => array(
						'a/a.php' => array(
							'delay_days' => 5,
						),
						'b/b.php' => array(
							'delay_days' => 5,
						),
					),
				)
			),
			array()
		);
		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 4000, $this->plugin_rows['a/a.php']['delay_days'] );
	}

	/**
	 * Weekly to daily without a day list keeps every weekday eligible.
	 */
	public function test_weekly_to_daily_without_days_list_keeps_every_weekday_eligible(): void {
		$this->cron_options = array(
			'schedule'   => 'weekly',
			'day'        => 'tuesday',
			'week'       => '1',
			'start_time' => '02:00',
			'day_num'    => '9',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$raw                = $this->policy_json(
			array(
				'schedules' => array(
					'plugins' => array(
						'schedule' => 'daily',
					),
				),
			)
		);
		$preview            = Policy_Transfer::preview_json( $raw );
		$this->assertIsArray( $preview );
		$label = '';
		foreach ( $preview['settings'] as $row ) {
			if ( is_array( $row ) && isset( $row['id'] ) && 'schedule:plugins' === $row['id'] ) {
				$label = (string) $row['proposed'];
			}
		}
		$this->assertStringNotContainsString( 'except', $label );
		$applied = Policy_Transfer::apply_json( $raw, array() );
		$this->assertIsArray( $applied );
		$this->assertSame( 'daily', $this->cron_options['schedule'] );
		$this->assertSame( array(), $this->cron_options['days_list'] );
	}

	/**
	 * A weekly day number is not written when the frequency does not use it.
	 */
	public function test_weekly_day_num_is_not_written(): void {
		$this->cron_options = array(
			'schedule'   => 'weekly',
			'day'        => 'tuesday',
			'week'       => '1',
			'start_time' => '02:00',
			'day_num'    => '1',
			'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
		);
		$preview            = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule' => 'weekly',
							'day_num'  => '15',
						),
					),
				)
			)
		);
		$this->assertIsArray( $preview );
		$ids = array();
		foreach ( $preview['settings'] as $row ) {
			$this->assertIsArray( $row );
			$ids[] = $row['id'];
		}
		$this->assertNotContains( 'schedule:plugins', $ids );
		$applied = Policy_Transfer::apply_json(
			$this->policy_json(
				array(
					'schedules' => array(
						'plugins' => array(
							'schedule' => 'weekly',
							'day_num'  => '15',
						),
					),
				)
			),
			array()
		);
		$this->assertIsArray( $applied );
		$this->assertSame( '1', $this->cron_options['day_num'] );
	}

	/**
	 * Turning automatic updates off while disabling updates still shows the flag.
	 */
	public function test_disabling_updates_still_shows_the_automatic_flag(): void {
		$this->stored_options = array(
			'plugin_auto_updates' => 'on',
		);
		$preview              = Policy_Transfer::preview_json(
			$this->policy_json(
				array(
					'options' => array(
						'plugin_updates_disabled' => 'on',
						'plugin_auto_updates'     => 'off',
					),
				)
			)
		);
		$this->assertIsArray( $preview );
		$labels = array();
		foreach ( $preview['settings'] as $row ) {
			$this->assertIsArray( $row );
			$labels[] = $row['label'] . ':' . $row['proposed'];
		}
		$this->assertContains( 'Plugin updates:Disabled', $labels );
		$this->assertContains( 'Plugin automatic updates:Off', $labels );
	}

	/**
	 * Schedules currently queued for one hook.
	 *
	 * @param string $hook Cron hook.
	 * @return array<int, string> Recurrence names.
	 */
	private function queued_schedules( string $hook ): array {
		$queued = array();
		foreach ( $this->cron_events as $hooks ) {
			if ( ! is_array( $hooks ) || ! isset( $hooks[ $hook ] ) || ! is_array( $hooks[ $hook ] ) ) {
				continue;
			}
			foreach ( $hooks[ $hook ] as $event ) {
				if ( is_array( $event ) && isset( $event['schedule'] ) ) {
					$queued[] = (string) $event['schedule'];
				}
			}
		}
		return $queued;
	}

	/**
	 * Policy document used by the example in the feature request.
	 *
	 * @return array<string, mixed> Document without the format envelope.
	 */
	private function example_policy(): array {
		return array(
			'options'   => array(
				'plugin_auto_updates_patches_only' => 'on',
				'delay_updates'                    => 3,
			),
			'schedules' => array(
				'plugins' => array(
					'schedule'   => 'weekly',
					'day'        => 'tuesday',
					'week'       => '1',
					'start_time' => '02:00',
					'day_num'    => '1',
					'days_list'  => array( 1, 2, 3, 4, 5, 6, 7 ),
				),
			),
		);
	}

	/**
	 * Policy with one conflict, one new rule, and one plugin that is not installed.
	 *
	 * @return array<string, mixed> Document without the format envelope.
	 */
	private function plugin_policy(): array {
		$rule = array(
			'auto_update'    => true,
			'patches_only'   => false,
			'blocked'        => false,
			'delay_days'     => null,
			'allow_untested' => null,
		);

		return array(
			'plugins' => array(
				'akismet/akismet.php' => $rule,
				'hello.php'           => $rule,
				'missing/missing.php' => $rule,
			),
		);
	}

	/**
	 * Encode a policy body with the required envelope.
	 *
	 * @param array<string, mixed> $body Document sections.
	 * @return string JSON document.
	 */
	private function policy_json( array $body ): string {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit tests run without WordPress loaded.
		return (string) json_encode(
			array_merge(
				array(
					'format'  => 'updatebee-policy',
					'version' => 1,
				),
				$body
			)
		);
	}

	/**
	 * Stub option, cron, plugin, and table reads for one test.
	 */
	private function stub_environment(): void {
		$test = $this;

		MonkeyFunctions\when( 'apply_filters' )->alias(
			static function ( $hook, $value ) use ( $test ) {
				if ( 'all_plugins' === $hook && is_array( $value ) ) {
					foreach ( $test->hidden_plugin_files as $file ) {
						unset( $value[ $file ] );
					}
				}
				return $value;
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
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->alias(
			static function ( $value ) use ( $test ) {
				$value = (string) $value;
				if ( $test->empty_root_plugin_block && '.' === $value ) {
					return '';
				}
				return strtolower( $value );
			}
		);
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $fallback = false ) {
				if ( 'timezone_string' === $key ) {
					return 'America/Chicago';
				}
				if ( 'gmt_offset' === $key ) {
					return -6;
				}
				return $fallback;
			}
		);
		MonkeyFunctions\when( 'get_plugins' )->alias(
			static function () use ( $test ) {
				return $test->installed_plugins;
			}
		);
		MonkeyFunctions\when( 'wp_get_themes' )->alias(
			static function () use ( $test ) {
				return $test->installed_themes;
			}
		);
		MonkeyFunctions\when( 'get_date_from_gmt' )->alias(
			static function ( $date, $format = 'Y-m-d H:i:s' ) {
				$timestamp = strtotime( (string) $date . ' UTC' );
				if ( false === $timestamp ) {
					$timestamp = time();
				}
				return gmdate( (string) $format, $timestamp );
			}
		);
		$clear_hook = static function ( $hook ) use ( $test ) {
			if ( $test->clear_hook_failures_remaining > 0 ) {
				--$test->clear_hook_failures_remaining;
				return false;
			}

			foreach ( $test->cron_events as $timestamp => $hooks ) {
				if ( is_array( $hooks ) && isset( $hooks[ $hook ] ) ) {
					unset( $test->cron_events[ $timestamp ][ $hook ] );
					if ( array() === $test->cron_events[ $timestamp ] ) {
						unset( $test->cron_events[ $timestamp ] );
					}
				}
			}

			return 1;
		};
		MonkeyFunctions\when( 'wp_clear_scheduled_hook' )->alias( $clear_hook );
		MonkeyFunctions\when( 'wp_unschedule_hook' )->alias( $clear_hook );
		MonkeyFunctions\when( '_get_cron_array' )->alias(
			static function () use ( $test ) {
				return $test->cron_events;
			}
		);
		MonkeyFunctions\when( 'wp_schedule_event' )->alias(
			static function ( $timestamp, $schedule, $hook, $args = array() ) use ( $test ) {
				++$test->scheduled_events;
				if ( $test->schedule_event_failures_remaining > 0 ) {
					--$test->schedule_event_failures_remaining;
					return false;
				}
				if ( $test->schedule_event_fails ) {
					return false;
				}

				if ( ! is_array( $args ) ) {
					$args = array();
				}

				$test->cron_events[ (int) $timestamp ][ $hook ]['event'] = array(
					'schedule' => (string) $schedule,
					'args'     => $args,
				);

				return true;
			}
		);
		MonkeyFunctions\when( 'wp_schedule_single_event' )->alias(
			static function ( $timestamp, $hook, $args = array() ) use ( $test ) {
				if ( ! is_array( $args ) ) {
					$args = array();
				}

				$test->cron_events[ (int) $timestamp ][ $hook ]['event'] = array(
					'schedule' => '',
					'args'     => $args,
				);

				return true;
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $fallback = array() ) use ( $test ) {
				if ( 'updatebee_options' === $key ) {
					return $test->stored_options;
				}
				if ( in_array( $key, array( 'updatebee_plugin_cron_schedule', 'updatebee_theme_cron_schedule', 'updatebee_core_cron_schedule' ), true ) ) {
					return $test->cron_options;
				}
				return $fallback;
			}
		);
		MonkeyFunctions\when( 'update_site_option' )->alias(
			static function ( $key, $value ) use ( $test ) {
				$test->wrote_option = true;
				if ( 'updatebee_options' === $key && is_array( $value ) ) {
					++$test->option_write_count;
					if ( $test->fail_option_write_number === $test->option_write_count ) {
						return false;
					}
					$test->stored_options = $value;
				}
				if ( in_array( $key, array( 'updatebee_plugin_cron_schedule', 'updatebee_theme_cron_schedule', 'updatebee_core_cron_schedule' ), true ) && is_array( $value ) ) {
					++$test->cron_write_count;
					if ( $test->cron_option_write_fails || $test->fail_cron_write_number === $test->cron_write_count ) {
						return false;
					}
					$test->cron_options = $value;
				}
				return true;
			}
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double for $wpdb.
		$GLOBALS['wpdb'] = new class( $test ) {
			/**
			 * Table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Owning test, so writes can be recorded.
			 *
			 * @var PolicyTransferTest
			 */
			private PolicyTransferTest $test;

			/**
			 * Remember the test that owns this double.
			 *
			 * @param PolicyTransferTest $test Test case.
			 */
			public function __construct( PolicyTransferTest $test ) {
				$this->test = $test;
			}

			/**
			 * Return a note row and no delay override.
			 *
			 * @param string $query  SQL query.
			 * @param string $output Return format.
			 * @return array<int, array<string, mixed>> Rows.
			 */
			public function get_results( $query, $output = '' ) {
				unset( $query, $output );
				return array_merge(
					array(
						array(
							'plugin_slug'            => 'akismet/akismet.php',
							'notes'                  => 'policy-private-note',
							'delay_days'             => null,
							'block_untested_updates' => null,
						),
					),
					$this->test->delay_rows
				);
			}

			/**
			 * Value bound by the most recent prepare() call.
			 *
			 * @var mixed
			 */
			public $last_prepared = '';

			/**
			 * Remember the bound plugin slug.
			 *
			 * @param string $query SQL query.
			 * @param mixed  ...$args Bound values.
			 * @return string SQL query.
			 */
			public function prepare( $query, ...$args ) {
				$this->last_prepared = $args[0] ?? '';
				return $query;
			}

			/**
			 * Return the in-memory row for the prepared slug.
			 *
			 * @param string $query  SQL query.
			 * @param string $output Return format.
			 * @return array<string, mixed>|null Row, or null when it is missing.
			 */
			public function get_row( $query, $output = '' ) {
				unset( $query, $output );
				$slug = (string) $this->last_prepared;
				return $this->test->plugin_rows[ $slug ] ?? null;
			}

			/**
			 * Record an update and optionally fail one numbered write.
			 *
			 * @param string               $table  Table name.
			 * @param array<string, mixed> $data   Column values.
			 * @param array<string, mixed> $where  Where values.
			 * @return int|false Rows changed, or false on failure.
			 */
			public function update( $table = '', $data = array(), $where = array() ) {
				unset( $table );
				return $this->write_row( (string) ( $where['plugin_slug'] ?? '' ), is_array( $data ) ? $data : array(), 'update' );
			}

			/**
			 * Record an insert and optionally fail one numbered write.
			 *
			 * @param string               $table Table name.
			 * @param array<string, mixed> $data  Column values.
			 * @return int|false Rows inserted, or false on failure.
			 */
			public function insert( $table = '', $data = array() ) {
				unset( $table );
				return $this->write_row( (string) ( $data['plugin_slug'] ?? '' ), is_array( $data ) ? $data : array(), 'insert' );
			}

			/**
			 * Remove an in-memory plugin row.
			 *
			 * @param string               $table Table name.
			 * @param array<string, mixed> $where Where values.
			 * @return int Rows deleted.
			 */
			public function delete( $table = '', $where = array() ) {
				unset( $table );
				$slug = (string) ( $where['plugin_slug'] ?? '' );
				unset( $this->test->plugin_rows[ $slug ] );
				$this->test->table_writes[] = 'delete';
				return 1;
			}

			/**
			 * Store one row unless this write number is the planned failure.
			 *
			 * @param string               $slug Plugin file.
			 * @param array<string, mixed> $data Column values.
			 * @param string               $kind update or insert.
			 * @return int|false Rows changed, or false on failure.
			 */
			private function write_row( string $slug, array $data, string $kind ) {
				++$this->test->table_write_count;
				if ( $this->test->fail_table_write_number === $this->test->table_write_count || in_array( $this->test->table_write_count, $this->test->fail_table_write_numbers, true ) ) {
					return false;
				}

				$existing                         = $this->test->plugin_rows[ $slug ] ?? array();
				$this->test->plugin_rows[ $slug ] = array_merge( $existing, $data );
				$this->test->table_writes[]       = $kind;
				return 1;
			}
		};
	}
}
