<?php
/**
 * Tests for Functions helpers.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;
use UpdateBee\Functions;
use UpdateBee\Options;
use UpdateBee\Updates\Hide_Blocked_Updates;

/**
 * Functions test case.
 */
class FunctionsTest extends TestCase {

	/**
	 * Database stub for the directory repair lock.
	 *
	 * @var object|null
	 */
	private $directory_list_lock = null;

	/**
	 * Test camelCase conversion.
	 */
	public function test_to_camelcase_converts_underscore_fields() {
		$this->assertSame( 'majorUpdates', Functions::to_camelcase( 'major_updates' ) );
		$this->assertSame( 'dashboard', Functions::to_camelcase( 'dashboard' ) );
		$this->assertSame( 'autoUpdatePlugins', Functions::to_camelcase( 'auto_update_plugins' ) );
	}

	/**
	 * A forced refresh asks WordPress to check without deleting current offers first.
	 */
	public function test_forced_update_check_keeps_current_offers_until_replaced(): void {
		$calls = array();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'clean' );
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function ( $extra_stats, $force_check ) use ( &$calls ) {
				$calls[] = array( 'version', $extra_stats, $force_check );
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function ( $extra_stats ) use ( &$calls ) {
				$calls[] = array( 'plugins', $extra_stats );
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function ( $extra_stats ) use ( &$calls ) {
				$calls[] = array( 'themes', $extra_stats );
			}
		);

		Functions::clear_update_cache( true );

		$this->assertSame(
			array(
				array( 'version', array(), true ),
				array( 'plugins', array( 'updatebee' => 1 ) ),
				array( 'themes', array( 'updatebee' => 1 ) ),
			),
			$calls
		);
	}

	/**
	 * A timed-out forced check writes the stored plugin transient back, including blocked offers.
	 */
	public function test_forced_update_check_timeout_keeps_blocked_plugin_offer(): void {
		$stored = array(
			'update_plugins' => (object) array(
				'last_checked' => 42,
				'response'     => array(
					'akismet/akismet.php' => (object) array( 'new_version' => '5.1' ),
					'hello.php'           => (object) array( 'new_version' => '1.8' ),
				),
			),
		);
		$hide   = $this->prepare_blocked_plugin_storage( array( 'akismet' ) );

		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) use ( &$stored, $hide ) {
				if ( ! isset( $stored[ $key ] ) || ! is_object( $stored[ $key ] ) ) {
					return false;
				}

				if ( 'update_plugins' === $key ) {
					return $hide->filter_plugins( $stored[ $key ] );
				}

				return $stored[ $key ];
			}
		);
		MonkeyFunctions\when( 'set_site_transient' )->alias(
			static function ( $key, $value ) use ( &$stored ) {
				$stored[ $key ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () {
				$current = get_site_transient( 'update_plugins' );
				if ( ! is_object( $current ) ) {
					$current = new \stdClass();
				}

				$current->last_checked = 99;
				set_site_transient( 'update_plugins', $current );
			}
		);

		Functions::clear_update_cache( true );

		$this->assertIsObject( $stored['update_plugins'] );
		$this->assertArrayHasKey( 'akismet/akismet.php', $stored['update_plugins']->response );
		$this->assertArrayHasKey( 'hello.php', $stored['update_plugins']->response );
		$this->assertSame( 99, $stored['update_plugins']->last_checked );

		$visible = get_site_transient( 'update_plugins' );
		$this->assertIsObject( $visible );
		$this->assertArrayNotHasKey( 'akismet/akismet.php', $visible->response );
		$this->assertArrayHasKey( 'hello.php', $visible->response );
	}

	/**
	 * Refresh deletes the stored lists before the directory check and passes no extra stats.
	 */
	public function test_refresh_update_lists_deletes_before_checking(): void {
		$calls = array();
		$this->stub_refresh_request_filters();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'clean' );
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'plugins', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'themes', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'version', func_get_args() );
			}
		);
		$this->stub_stored_directory_lists( false );

		Functions::refresh_update_lists();

		$this->assertSame(
			array(
				array( 'clean' ),
				array( 'plugins', array() ),
				array( 'themes', array() ),
				array( 'version', array() ),
			),
			$calls
		);
	}

	/**
	 * Other updaters are unhooked while the directory check runs, then restored.
	 */
	public function test_refresh_update_lists_restores_update_save_hooks(): void {
		$plugins_hook = 'pre_set_site_transient_update_plugins';
		$themes_hook  = 'pre_set_site_transient_update_themes';
		$plugins      = new \stdClass();
		$themes       = new \stdClass();
		$this->set_saved_update_filter( $plugins_hook, $plugins );
		$this->set_saved_update_filter( $themes_hook, $themes );

		$seen_plugins = 'missing';
		$seen_themes  = 'missing';
		$this->stub_refresh_request_filters();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->justReturn( null );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$seen_plugins, $plugins_hook ) {
				$seen_plugins = $GLOBALS['wp_filter'][ $plugins_hook ] ?? null;
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$seen_themes, $themes_hook ) {
				$seen_themes = $GLOBALS['wp_filter'][ $themes_hook ] ?? null;
			}
		);
		$this->stub_stored_directory_lists( false );

		Functions::refresh_update_lists();

		$this->assertNull( $seen_plugins );
		$this->assertNull( $seen_themes );
		$this->assertSame( $plugins, $GLOBALS['wp_filter'][ $plugins_hook ] );
		$this->assertSame( $themes, $GLOBALS['wp_filter'][ $themes_hook ] );

		unset( $GLOBALS['wp_filter'][ $plugins_hook ], $GLOBALS['wp_filter'][ $themes_hook ] );
	}

	/**
	 * Directory requests get 30 seconds. Other hosts keep the timeout they were given.
	 */
	public function test_refresh_update_lists_extends_directory_timeout(): void {
		$callback = null;
		MonkeyFunctions\when( 'add_filter' )->alias(
			static function ( $hook, $filter_callback ) use ( &$callback ) {
				if ( 'http_request_args' === $hook ) {
					$callback = $filter_callback;
				}
			}
		);
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'wp_clean_update_cache' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		$this->stub_stored_directory_lists( false );

		Functions::refresh_update_lists();

		$this->assertIsCallable( $callback );
		$directory = $callback( array( 'timeout' => 3 ), 'https://api.wordpress.org/plugins/update-check/1.1/' );
		$other     = $callback( array( 'timeout' => 3 ), 'https://example.com/' );

		$this->assertSame( 30, $directory['timeout'] );
		$this->assertSame( 3, $other['timeout'] );
	}

	/**
	 * Refresh reports success only when both stored lists have directory arrays.
	 *
	 * An external object cache is the only copy while it is in use. A miss does
	 * not fall back to a site option.
	 */
	public function test_refresh_update_lists_requires_stored_directory_lists(): void {
		$this->stub_refresh_request_filters();
		MonkeyFunctions\when( 'wp_clean_update_cache' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );

		$use_cache    = false;
		$cache_miss   = false;
		$option_reads = 0;
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->alias(
			static function () use ( &$use_cache ) {
				return $use_cache;
			}
		);
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( &$cache_miss ) {
				if ( $cache_miss ) {
					return false;
				}

				if ( 'update_plugins' === $key || 'update_themes' === $key ) {
					return (object) array(
						'checked'   => array( 'item' => '1.0' ),
						'response'  => array(),
						'no_update' => array(
							'item' => (object) array( 'new_version' => '1.0' ),
						),
					);
				}

				return false;
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key ) use ( &$option_reads ) {
				++$option_reads;
				if ( '_site_transient_update_plugins' === $key ) {
					return (object) array(
						'checked'   => array( 'akismet/akismet.php' => '5.3' ),
						'no_update' => array(),
					);
				}

				return (object) array(
					'last_checked' => 1,
				);
			}
		);

		$this->assertFalse( Functions::refresh_update_lists() );

		$use_cache    = true;
		$option_reads = 0;

		$this->assertTrue( Functions::refresh_update_lists() );
		$this->assertSame( 0, $option_reads );

		$cache_miss = true;

		$this->assertFalse( Functions::refresh_update_lists() );
		$this->assertSame( 0, $option_reads );
	}

	/**
	 * A checked list with no offers is a failed body, so the directory is checked once.
	 */
	public function test_ensure_directory_update_lists_checks_once_when_offers_are_missing(): void {
		$this->reset_directory_list_check();

		$calls    = array();
		$callback = null;
		$saved    = null;
		MonkeyFunctions\when( 'get_site_transient' )->justReturn( false );
		MonkeyFunctions\when( 'set_site_transient' )->alias(
			static function ( $key, $value, $expiration ) use ( &$saved ) {
				$saved = array( $key, $value, $expiration );
				return true;
			}
		);
		MonkeyFunctions\when( 'add_filter' )->alias(
			static function ( $hook, $filter_callback ) use ( &$callback ) {
				if ( 'http_request_args' === $hook ) {
					$callback = $filter_callback;
				}

				return true;
			}
		);
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		$this->stub_directory_list_lock();
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key ) {
					return (object) array(
						'checked'   => array( 'akismet/akismet.php' => '5.3' ),
						'response'  => array(),
						'no_update' => array(),
					);
				}

				if ( 'update_themes' === $key ) {
					return (object) array(
						'checked'   => array(),
						'response'  => array(),
						'no_update' => array(),
					);
				}

				return false;
			}
		);
		MonkeyFunctions\when( 'wp_clean_update_cache' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'clean' );
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'version', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'plugins', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'themes', func_get_args() );
			}
		);

		Functions::ensure_directory_update_lists();
		Functions::ensure_directory_update_lists();

		$this->assertSame(
			array(
				array( 'version', array( array(), true ) ),
				array( 'plugins', array( array( 'updatebee' => 1 ) ) ),
				array( 'themes', array( array( 'updatebee' => 1 ) ) ),
			),
			$calls
		);
		$this->assertIsCallable( $callback );
		$directory = $callback( array( 'timeout' => 3 ), 'https://api.wordpress.org/plugins/update-check/1.1/' );
		$this->assertSame( 30, $directory['timeout'] );
		$this->assertSame( 'updatebee_directory_list_retry', $saved[0] );
		$this->assertIsInt( $saved[1] );
		$this->assertSame( 15 * MINUTE_IN_SECONDS, $saved[2] );
		$this->assert_directory_list_lock_released();
	}

	/**
	 * A finished list, including one that checked nothing, does not start a directory request.
	 */
	public function test_ensure_directory_update_lists_skips_a_finished_list(): void {
		$this->reset_directory_list_check();

		$calls = 0;
		MonkeyFunctions\when( 'get_site_transient' )->justReturn( false );
		MonkeyFunctions\when( 'set_site_transient' )->alias(
			static function () {
				throw new \RuntimeException( 'A finished list must not start a retry wait.' );
			}
		);
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				++$calls;
			}
		);
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key || 'update_themes' === $key ) {
					return (object) array(
						'checked'   => array( 'item' => '1.0' ),
						'response'  => array(),
						'no_update' => array(
							'item' => (object) array( 'new_version' => '1.0' ),
						),
					);
				}

				return false;
			}
		);

		Functions::ensure_directory_update_lists();
		$this->assertSame( 0, $calls );

		$this->reset_directory_list_check();
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key || 'update_themes' === $key ) {
					return (object) array(
						'checked'   => array(),
						'response'  => array(),
						'no_update' => array(),
					);
				}

				return false;
			}
		);

		Functions::ensure_directory_update_lists();
		$this->assertSame( 0, $calls );
	}

	/**
	 * An updater row added after a failed body does not hide the missing directory offers.
	 */
	public function test_ensure_directory_update_lists_checks_when_only_an_updater_filled_no_update(): void {
		$this->reset_directory_list_check();

		$plugins = (object) array(
			'checked'   => array( 'akismet/akismet.php' => '5.3' ),
			'response'  => array(),
			'no_update' => array(),
		);
		$plugins = Functions::record_plugin_directory_list( $plugins );
		$this->add_updater_no_update_row( $plugins );

		$calls = array();
		$this->stub_directory_repair_calls( $calls );
		$this->stub_plugin_list_beside_finished_themes( $plugins );

		Functions::ensure_directory_update_lists();

		$this->assertSame(
			array(
				array( 'version', array( array(), true ) ),
				array( 'plugins', array( array( 'updatebee' => 1 ) ) ),
				array( 'themes', array( array( 'updatebee' => 1 ) ) ),
			),
			$calls
		);
		$this->assert_directory_list_lock_released();
	}

	/**
	 * An updater row added to the preflight stamp does not count as a finished directory check.
	 */
	public function test_ensure_directory_update_lists_checks_when_an_updater_fills_the_preflight_stamp(): void {
		$this->reset_directory_list_check();

		$plugins = (object) array(
			'last_checked' => 10,
		);
		$plugins = Functions::record_plugin_directory_list( $plugins );
		$this->add_updater_no_update_row( $plugins );

		$calls = array();
		$this->stub_directory_repair_calls( $calls );
		$this->stub_plugin_list_beside_finished_themes( $plugins );

		Functions::ensure_directory_update_lists();

		$this->assertSame(
			array(
				array( 'version', array( array(), true ) ),
				array( 'plugins', array( array( 'updatebee' => 1 ) ) ),
				array( 'themes', array( array( 'updatebee' => 1 ) ) ),
			),
			$calls
		);
		$this->assert_directory_list_lock_released();
	}

	/**
	 * A directory offer stays finished after another updater adds its own row.
	 */
	public function test_ensure_directory_update_lists_skips_a_directory_offer_with_an_updater_row(): void {
		$this->reset_directory_list_check();

		$plugins = (object) array(
			'checked'   => array( 'akismet/akismet.php' => '5.3' ),
			'response'  => array(),
			'no_update' => array(
				'akismet/akismet.php' => (object) array( 'new_version' => '5.3' ),
			),
		);
		$plugins = Functions::record_plugin_directory_list( $plugins );
		$this->add_updater_no_update_row( $plugins );

		$calls = 0;
		MonkeyFunctions\when( 'get_site_transient' )->justReturn( false );
		MonkeyFunctions\when( 'set_site_transient' )->alias(
			static function () {
				throw new \RuntimeException( 'A finished list must not start a retry wait.' );
			}
		);
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				++$calls;
			}
		);
		$this->stub_plugin_list_beside_finished_themes( $plugins );

		Functions::ensure_directory_update_lists();
		$this->assertSame( 0, $calls );
	}

	/**
	 * A stored retry time keeps the next admin request from checking WordPress.org again.
	 */
	public function test_ensure_directory_update_lists_waits_after_a_failed_check(): void {
		$this->reset_directory_list_check();
		$this->stub_unfinished_directory_lists();

		$calls = array();
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				return 'updatebee_directory_list_retry' === $key ? time() : false;
			}
		);
		MonkeyFunctions\when( 'set_site_transient' )->justReturn( true );
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'version';
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'plugins';
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'themes';
			}
		);

		Functions::ensure_directory_update_lists();

		$this->assertSame( array(), $calls );
	}

	/**
	 * Cron retries an unfinished list even while the admin retry wait is still stored.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_ensure_directory_update_lists_retries_from_cron_during_the_wait(): void {
		if ( ! defined( 'DOING_CRON' ) ) {
			define( 'DOING_CRON', true );
		}

		$this->reset_directory_list_check();
		$this->stub_unfinished_directory_lists();
		$this->stub_directory_list_lock();

		$calls = array();
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				return 'updatebee_directory_list_retry' === $key ? time() : false;
			}
		);
		MonkeyFunctions\when( 'set_site_transient' )->justReturn( true );
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'version', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'plugins', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'themes', func_get_args() );
			}
		);

		Functions::ensure_directory_update_lists();

		$this->assertSame(
			array(
				array( 'version', array( array(), true ) ),
				array( 'plugins', array( array( 'updatebee' => 1 ) ) ),
				array( 'themes', array( array( 'updatebee' => 1 ) ) ),
			),
			$calls
		);
		$this->assert_directory_list_lock_released();
	}

	/**
	 * A lock held by another request skips the directory checks.
	 */
	public function test_ensure_directory_update_lists_skips_when_the_lock_is_held(): void {
		$this->reset_directory_list_check();
		$this->stub_unfinished_directory_lists();
		$this->stub_directory_list_lock( false );

		$calls = array();
		$saved = false;
		MonkeyFunctions\when( 'get_site_transient' )->justReturn( false );
		MonkeyFunctions\when( 'set_site_transient' )->alias(
			static function () use ( &$saved ) {
				$saved = true;
				return true;
			}
		);
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'version';
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'plugins';
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$calls ) {
				$calls[] = 'themes';
			}
		);

		Functions::ensure_directory_update_lists();

		$this->assertSame( array(), $calls );
		$this->assertFalse( $saved );
		$this->assertFalse( $this->directory_list_check_started() );
		$this->assertCount( 1, $this->directory_list_lock->queries );
		$name = $this->directory_list_lock_name();
		$this->assertStringContainsString( "GET_LOCK('{$name}', 0)", $this->directory_list_lock->queries[0] );
	}

	/**
	 * Sites that share a MySQL server do not share the directory repair lock.
	 */
	public function test_directory_list_lock_name_distinguishes_databases_and_installs(): void {
		$this->stub_directory_list_lock();
		$this->directory_list_lock->dbname      = 'site_a';
		$this->directory_list_lock->base_prefix = 'wp_';
		$site_a                                 = $this->directory_list_lock_name();

		$this->directory_list_lock->dbname = 'site_b';
		$site_b                            = $this->directory_list_lock_name();

		$this->directory_list_lock->dbname      = 'site_a';
		$this->directory_list_lock->base_prefix = 'other_';
		$other_prefix                           = $this->directory_list_lock_name();

		$this->assertNotSame( $site_a, $site_b );
		$this->assertNotSame( $site_a, $other_prefix );
		$this->assertNotSame( 'updatebee_directory_lists', $site_a );
		$this->assertStringStartsWith( 'updatebee_directory_lists_', $site_a );
		$this->assertLessThanOrEqual( 64, strlen( $site_a ) );
	}

	/**
	 * Networks that share a database and prefix still get different locks.
	 */
	#[RunInSeparateProcess]
	#[PreserveGlobalState( false )]
	public function test_directory_list_lock_name_includes_the_network(): void {
		$this->stub_directory_list_lock();
		$this->directory_list_lock->dbname      = 'shared';
		$this->directory_list_lock->base_prefix = 'wp_';

		$network_id = 1;
		MonkeyFunctions\when( 'get_current_network_id' )->alias(
			static function () use ( &$network_id ) {
				return $network_id;
			}
		);

		$first      = $this->directory_list_lock_name();
		$network_id = 4;
		$second     = $this->directory_list_lock_name();

		$this->assertNotSame( $first, $second );
		$this->assertLessThanOrEqual( 64, strlen( $first ) );
		$this->assertLessThanOrEqual( 64, strlen( $second ) );
	}

	/**
	 * Release frees the lock that was claimed, even if the database identity changes mid-check.
	 */
	public function test_ensure_directory_update_lists_releases_the_claimed_lock_name(): void {
		$this->reset_directory_list_check();
		$this->stub_unfinished_directory_lists();
		$this->stub_directory_list_lock();
		$this->directory_list_lock->dbname      = 'site_a';
		$this->directory_list_lock->base_prefix = 'wp_';
		$claimed                                = $this->directory_list_lock_name();
		$lock                                   = $this->directory_list_lock;

		MonkeyFunctions\when( 'get_site_transient' )->justReturn( false );
		MonkeyFunctions\when( 'set_site_transient' )->justReturn( true );
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'wp_version_check' )->justReturn( null );
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( $lock ) {
				$lock->dbname = 'site_b';
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->justReturn( null );

		Functions::ensure_directory_update_lists();

		$renamed = $this->directory_list_lock_name();
		$queries = $this->directory_list_lock->queries;
		$this->assertNotSame( $claimed, $renamed );
		$this->assertCount( 2, $queries );
		$this->assertStringContainsString( "GET_LOCK('{$claimed}', 0)", $queries[0] );
		$this->assertStringContainsString( "RELEASE_LOCK('{$claimed}')", $queries[1] );
		$this->assertStringNotContainsString( "RELEASE_LOCK('{$renamed}')", $queries[1] );
	}

	/**
	 * A timed-out save does not replace offers that are already stored.
	 */
	public function test_keep_finished_plugin_list_rejects_an_unfinished_save(): void {
		$finished   = (object) array(
			'checked'   => array( 'akismet/akismet.php' => '5.3' ),
			'response'  => array(
				'akismet/akismet.php' => (object) array( 'new_version' => '5.4' ),
			),
			'no_update' => array(),
		);
		$unfinished = (object) array(
			'last_checked' => 10,
			'checked'      => array( 'akismet/akismet.php' => '5.3' ),
			'response'     => array(),
			'no_update'    => array(),
		);
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( $finished ) {
				return 'update_plugins' === $key ? $finished : false;
			}
		);

		$this->assertSame( $finished, Functions::keep_finished_plugin_list( $unfinished ) );

		$replacement = (object) array(
			'checked'   => array( 'akismet/akismet.php' => '5.3' ),
			'response'  => array(),
			'no_update' => array(
				'akismet/akismet.php' => (object) array( 'new_version' => '5.3' ),
			),
		);
		$this->assertSame( $replacement, Functions::keep_finished_plugin_list( $replacement ) );

		MonkeyFunctions\when( 'wp_cache_get' )->justReturn( false );
		$this->assertSame( $unfinished, Functions::keep_finished_plugin_list( $unfinished ) );
	}

	/**
	 * An updater row added after a failed body does not replace offers already stored.
	 */
	public function test_keep_finished_plugin_list_keeps_offers_when_an_updater_fills_no_update(): void {
		$finished = (object) array(
			'checked'   => array( 'akismet/akismet.php' => '5.3' ),
			'response'  => array(
				'akismet/akismet.php' => (object) array( 'new_version' => '5.4' ),
			),
			'no_update' => array(),
		);
		$incoming = (object) array(
			'last_checked' => 10,
			'checked'      => array( 'akismet/akismet.php' => '5.3' ),
			'response'     => array(),
			'no_update'    => array(),
		);
		$incoming = Functions::record_plugin_directory_list( $incoming );
		$this->add_updater_no_update_row( $incoming );

		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( $finished ) {
				return 'update_plugins' === $key ? $finished : false;
			}
		);

		$this->assertSame( $finished, Functions::keep_finished_plugin_list( $incoming ) );
	}

	/**
	 * Test settings URL query args on a single site.
	 */
	public function test_get_settings_url_adds_tab_query_args() {
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( false );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '&' . http_build_query( $args );
			}
		);
		MonkeyFunctions\when( 'plugin_basename' )->alias(
			static function ( $file ) {
				return basename( dirname( $file ) ) . '/' . basename( $file );
			}
		);

		$url = Functions::get_settings_url( 'dashboard', 'status' );

		$this->assertStringContainsString( 'page=updatebee', $url );
		$this->assertStringContainsString( 'tab=dashboard', $url );
		$this->assertStringContainsString( 'subtab=status', $url );
	}

	/**
	 * Test settings URL uses network admin when the plugin is network-active.
	 */
	public function test_get_settings_url_uses_network_admin_when_network_active() {
		MonkeyFunctions\when( 'is_plugin_active_for_network' )->justReturn( true );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( true );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'plugin_basename' )->alias(
			static function ( $file ) {
				return basename( dirname( $file ) ) . '/' . basename( $file );
			}
		);
		MonkeyFunctions\when( 'admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.com/wp-admin/' . ltrim( $path, '/' );
			}
		);
		MonkeyFunctions\when( 'network_admin_url' )->alias(
			static function ( $path ) {
				return 'https://example.com/wp-admin/network/' . ltrim( $path, '/' );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				return $url . '&' . http_build_query( $args );
			}
		);

		$url = Functions::get_settings_url( 'dashboard' );

		$this->assertStringContainsString( 'wp-admin/network/settings.php?page=updatebee', $url );
		$this->assertStringContainsString( 'tab=dashboard', $url );
	}

	/**
	 * Script translations are loaded from the plugin languages directory.
	 */
	public function test_set_script_translations_uses_plugin_languages_directory() {
		MonkeyFunctions\when( 'plugin_dir_path' )->justReturn( '/var/www/wp-content/plugins/updatebee/' );
		MonkeyFunctions\expect( 'wp_set_script_translations' )
			->once()
			->with( 'updatebee-dashboard', 'updatebee', '/var/www/wp-content/plugins/updatebee/languages' );

		Functions::set_script_translations( 'updatebee-dashboard' );

		$this->assertTrue( true );
	}

	/**
	 * Clear the hide-updates singleton so later tests see the filter again.
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$this->reset_hide_blocked_updates();
		parent::tearDown();
	}

	/**
	 * Store blocked plugin slugs and return the hide-updates filter.
	 *
	 * @param array<int, string> $blocked_plugins Blocked plugin directory names.
	 * @return Hide_Blocked_Updates
	 */
	private function prepare_blocked_plugin_storage( array $blocked_plugins ): Hide_Blocked_Updates {
		$this->reset_hide_blocked_updates();
		$site_options = array(
			'updatebee_options' => array(
				'blocked_plugins' => $blocked_plugins,
			),
		);

		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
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
			static function ( $key, $default_value = false ) use ( $site_options ) {
				return array_key_exists( $key, $site_options ) ? $site_options[ $key ] : $default_value;
			}
		);

		return Hide_Blocked_Updates::get_instance();
	}

	/**
	 * Install one updater hook for the refresh test.
	 *
	 * @param string $hook     Update save hook.
	 * @param object $callback Stand-in for the hooked updater.
	 */
	private function set_saved_update_filter( string $hook, object $callback ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double for an updater hooked to the transient save.
		$GLOBALS['wp_filter'][ $hook ] = $callback;
	}

	/**
	 * Ignore the directory timeout filter. These tests call the callback themselves.
	 */
	private function stub_refresh_request_filters(): void {
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
	}

	/**
	 * Stored lists for a refresh that does not assert their contents.
	 *
	 * @param bool $use_cache Whether the object cache is in use.
	 */
	private function stub_stored_directory_lists( bool $use_cache ): void {
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( $use_cache );
		MonkeyFunctions\when( 'wp_cache_get' )->justReturn( false );
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key ) {
				if ( '_site_transient_update_plugins' === $key || '_site_transient_update_themes' === $key ) {
					return (object) array(
						'checked'   => array( 'item' => '1.0' ),
						'response'  => array(),
						'no_update' => array(
							'item' => (object) array( 'new_version' => '1.0' ),
						),
					);
				}

				return false;
			}
		);
	}

	/**
	 * Add the row PluginUpdater writes when UpdateBee has no newer version.
	 *
	 * @param object $updates Update list.
	 */
	private function add_updater_no_update_row( object $updates ): void {
		if ( ! isset( $updates->checked ) || ! is_array( $updates->checked ) ) {
			$updates->checked = array();
		}
		if ( ! isset( $updates->no_update ) || ! is_array( $updates->no_update ) ) {
			$updates->no_update = array();
		}

		$updates->checked['updatebee/updatebee.php']   = '1.6.3';
		$updates->no_update['updatebee/updatebee.php'] = (object) array(
			'new_version' => '1.6.3',
		);
	}

	/**
	 * Record the repair checks ensure_directory_update_lists() starts.
	 *
	 * @param array<int, array<int, mixed>> $calls Recorded calls.
	 */
	private function stub_directory_repair_calls( array &$calls ): void {
		$this->stub_directory_list_lock();
		MonkeyFunctions\when( 'get_site_transient' )->justReturn( false );
		MonkeyFunctions\when( 'set_site_transient' )->justReturn( true );
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'wp_version_check' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'version', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_plugins' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'plugins', func_get_args() );
			}
		);
		MonkeyFunctions\when( 'wp_update_themes' )->alias(
			static function () use ( &$calls ) {
				$calls[] = array( 'themes', func_get_args() );
			}
		);
	}

	/**
	 * Store one plugin list beside a theme list that checked nothing.
	 *
	 * @param object $plugins Plugin update list.
	 */
	private function stub_plugin_list_beside_finished_themes( object $plugins ): void {
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) use ( $plugins ) {
				if ( 'update_plugins' === $key ) {
					return $plugins;
				}

				if ( 'update_themes' === $key ) {
					return (object) array(
						'checked'   => array(),
						'response'  => array(),
						'no_update' => array(),
					);
				}

				return false;
			}
		);
	}

	/**
	 * Stored plugin and theme lists that checked something and received no offers.
	 */
	private function stub_unfinished_directory_lists(): void {
		MonkeyFunctions\when( 'wp_using_ext_object_cache' )->justReturn( true );
		MonkeyFunctions\when( 'wp_cache_get' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' === $key ) {
					return (object) array(
						'checked'   => array( 'akismet/akismet.php' => '5.3' ),
						'response'  => array(),
						'no_update' => array(),
					);
				}

				if ( 'update_themes' === $key ) {
					return (object) array(
						'checked'   => array(),
						'response'  => array(),
						'no_update' => array(),
					);
				}

				return false;
			}
		);
	}

	/**
	 * Install a database stub for the directory repair lock.
	 *
	 * @param bool $acquired Whether GET_LOCK is granted.
	 */
	private function stub_directory_list_lock( bool $acquired = true ): void {
		$wpdb = new class( $acquired ) {
			/**
			 * Lock queries issued by this stub.
			 *
			 * @var array<int, string>
			 */
			public $queries = array();

			/**
			 * Database that owns this install.
			 *
			 * @var string
			 */
			public $dbname = 'example_db';

			/**
			 * Installation prefix shared by the network.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Whether GET_LOCK succeeds.
			 *
			 * @var bool
			 */
			private $acquired;

			/**
			 * Store whether this stub grants the lock.
			 *
			 * @param bool $acquired Whether GET_LOCK succeeds.
			 */
			public function __construct( bool $acquired ) {
				$this->acquired = $acquired;
			}

			/**
			 * Mock prepare.
			 *
			 * @param string $query Query.
			 * @param mixed  ...$args Arguments.
			 * @return string
			 */
			public function prepare( $query, ...$args ) {
				foreach ( $args as $arg ) {
					$replacement = is_int( $arg ) ? (string) $arg : "'" . (string) $arg . "'";
					$query       = (string) preg_replace( '/%[sd]/', $replacement, (string) $query, 1 );
				}

				return (string) $query;
			}

			/**
			 * Record a lock query and return its result.
			 *
			 * @param string $query Query.
			 * @return string
			 */
			public function get_var( $query ) {
				$this->queries[] = (string) $query;

				if ( str_contains( (string) $query, 'GET_LOCK' ) ) {
					return $this->acquired ? '1' : '0';
				}

				return '1';
			}
		};

		$this->directory_list_lock = $wpdb;
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test mock.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Assert the repair lock was claimed without waiting and then released.
	 */
	private function assert_directory_list_lock_released(): void {
		$this->assertNotNull( $this->directory_list_lock );
		$queries = $this->directory_list_lock->queries;
		$name    = $this->directory_list_lock_name();
		$this->assertCount( 2, $queries );
		$this->assertStringContainsString( "GET_LOCK('{$name}', 0)", $queries[0] );
		$this->assertStringContainsString( "RELEASE_LOCK('{$name}')", $queries[1] );
	}

	/**
	 * Lock name the repair code builds for the current database stub.
	 *
	 * @return string
	 */
	private function directory_list_lock_name(): string {
		$reflection = new ReflectionClass( Functions::class );
		$method     = $reflection->getMethod( 'directory_list_lock_name' );

		return (string) $method->invoke( null );
	}

	/**
	 * Whether this request already started a directory repair check.
	 *
	 * @return bool
	 */
	private function directory_list_check_started(): bool {
		$reflection = new ReflectionClass( Functions::class );
		$checked    = $reflection->getProperty( 'directory_lists_checked' );

		return (bool) $checked->getValue();
	}

	/**
	 * Allow another repair check in this process.
	 */
	private function reset_directory_list_check(): void {
		$reflection = new ReflectionClass( Functions::class );
		$checked    = $reflection->getProperty( 'directory_lists_checked' );
		$checked->setValue( null, false );

		$held = $reflection->getProperty( 'directory_list_lock_held' );
		$held->setValue( null, '' );
	}

	/**
	 * Clear the singleton and the suspend flag.
	 */
	private function reset_hide_blocked_updates(): void {
		$reflection = new ReflectionClass( Hide_Blocked_Updates::class );

		$instance = $reflection->getProperty( 'instance' );
		$instance->setValue( null, null );

		$suspended = $reflection->getProperty( 'suspended' );
		$suspended->setValue( null, false );

		Options::flush_cache();
	}
}
