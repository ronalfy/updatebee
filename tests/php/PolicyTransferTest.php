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
		$this->installed_plugins = array();
		$this->table_writes      = array();
		$this->wrote_option      = false;
		$this->stored_options    = array();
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
		$this->assertStringNotContainsString( 'discord.com/api/webhooks', $encoded );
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
		foreach ( $preview['settings'] as $row ) {
			$this->assertIsArray( $row );
			$proposed[] = $row['proposed'];
		}
		$this->assertContains( 'Patches only', $proposed );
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
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->alias(
			static function ( $value ) {
				return strtolower( (string) $value );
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
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn( array() );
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
					$test->stored_options = $value;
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
				return array(
					array(
						'plugin_slug'            => 'akismet/akismet.php',
						'notes'                  => 'policy-private-note',
						'delay_days'             => null,
						'block_untested_updates' => null,
					),
				);
			}

			/**
			 * Record an update. Policy apply must not call this for notes.
			 *
			 * @return int Rows changed.
			 */
			public function update() {
				$this->test->table_writes[] = 'update';
				return 1;
			}

			/**
			 * Record an insert. Policy apply must not call this for notes.
			 *
			 * @return int Rows inserted.
			 */
			public function insert() {
				$this->test->table_writes[] = 'insert';
				return 1;
			}
		};
	}
}
