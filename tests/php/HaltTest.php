<?php
/**
 * Tests for the temporary update halt.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use ReflectionClass;
use UpdateBee\Admin\Ajax;
use UpdateBee\Options;
use UpdateBee\Updates\Halt;
use UpdateBee\Updates\Translations;
use UpdateBee\Updates\Upcoming;
use UpdateBee\Updates\Update_Plan;

/**
 * Halt storage and update gates.
 */
class HaltTest extends TestCase {

	/**
	 * In-memory site options.
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = array();

	/**
	 * Reset option storage.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->site_options = array(
			'updatebee_options' => array(
				'plugin_auto_updates' => 'on',
			),
		);
		Options::flush_cache();
		Halt::flush_cache();
		$this->stub_helpers();
	}

	/**
	 * A future end time pauses installs, and a passed end time removes itself.
	 */
	public function test_active_before_the_end_time_and_inactive_after_it(): void {
		$expires = time() + HOUR_IN_SECONDS;
		$this->assertTrue( Halt::start( $expires ) );
		$this->assertTrue( Halt::is_active() );
		$this->assertSame( $expires, Halt::expires_at() );
		$this->assertSame( 'on', $this->site_options['updatebee_options']['plugin_auto_updates'] );

		$this->site_options[ Halt::OPTION ] = array(
			'expires_at' => time() - 60,
		);
		Halt::flush_cache();

		$this->assertFalse( Halt::is_active() );
		$this->assertArrayNotHasKey( Halt::OPTION, $this->site_options );
	}

	/**
	 * Clearing the halt and rejecting an end time outside the window leave settings alone.
	 */
	public function test_clear_and_rejected_windows_do_not_change_saved_settings(): void {
		$this->assertTrue( Halt::start( time() + DAY_IN_SECONDS ) );
		Halt::clear();
		$this->assertFalse( Halt::is_active() );
		$this->assertSame( 'on', $this->site_options['updatebee_options']['plugin_auto_updates'] );

		$this->assertFalse( Halt::start( time() - 10 ) );
		$this->assertFalse( Halt::start( time() + Halt::MAX_DURATION + HOUR_IN_SECONDS ) );
		$this->assertFalse( Halt::is_active() );
		$this->assertSame( 'on', $this->site_options['updatebee_options']['plugin_auto_updates'] );
	}

	/**
	 * Clearing a halt that is already gone is success.
	 */
	public function test_clear_succeeds_when_the_option_is_already_absent(): void {
		$this->assertArrayNotHasKey( Halt::OPTION, $this->site_options );

		$this->assertTrue( Halt::clear() );
		$this->assertFalse( Halt::is_active() );
		$this->assertArrayNotHasKey( Halt::OPTION, $this->site_options );
	}

	/**
	 * A delete that leaves the option stored does not mark the halt inactive.
	 */
	public function test_clear_fails_when_the_option_remains_stored(): void {
		$expires = time() + HOUR_IN_SECONDS;
		$this->assertTrue( Halt::start( $expires ) );
		MonkeyFunctions\when( 'delete_site_option' )->justReturn( false );

		$this->assertFalse( Halt::clear() );
		$this->assertTrue( Halt::is_active() );
		$this->assertSame( $expires, Halt::expires_at() );
		$this->assertSame(
			array(
				'expires_at' => $expires,
			),
			$this->site_options[ Halt::OPTION ]
		);
	}

	/**
	 * Ajax reports a failed clear instead of saying updates are back on.
	 */
	public function test_clear_updates_halt_reports_failure_when_the_option_remains(): void {
		$this->assertTrue( Halt::start( time() + HOUR_IN_SECONDS ) );
		MonkeyFunctions\when( 'delete_site_option' )->justReturn( false );
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );

		$sent = null;
		MonkeyFunctions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null ) use ( &$sent ) {
				$sent = $data;

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( 'error' );
			}
		);

		$_POST = array(
			'nonce' => 'test',
		);

		try {
			( new Ajax() )->clear_updates_halt();
			$this->fail( 'A failed clear should stop the request.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'error', $exception->getMessage() );
		}

		$this->assertIsArray( $sent );
		$this->assertSame( 'Updates could not be turned back on.', $sent['message'] );
		$this->assertTrue( Halt::is_active() );
	}

	/**
	 * The admin-post clear stops when the option is still stored.
	 */
	public function test_clear_from_request_stops_when_the_option_remains(): void {
		$this->assertTrue( Halt::start( time() + HOUR_IN_SECONDS ) );
		MonkeyFunctions\when( 'delete_site_option' )->justReturn( false );
		MonkeyFunctions\when( 'check_admin_referer' )->justReturn( true );

		$died = null;
		MonkeyFunctions\when( 'wp_die' )->alias(
			static function ( $message = '', $title = '', $args = array() ) use ( &$died ) {
				unset( $title );
				$died = array(
					'message' => $message,
					'args'    => $args,
				);

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( 'died' );
			}
		);

		try {
			Halt::clear_from_request();
			$this->fail( 'A failed clear should stop the request.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'died', $exception->getMessage() );
		}

		$this->assertIsArray( $died );
		$this->assertSame( 'Updates could not be turned back on.', $died['message'] );
		$this->assertSame( 500, $died['args']['response'] );
		$this->assertTrue( Halt::is_active() );
	}

	/**
	 * A preset and a site-timezone datetime become end times inside the window.
	 */
	public function test_preset_and_custom_datetime_are_accepted(): void {
		$preset = Halt::expires_from_preset( '6-hours' );
		$this->assertGreaterThan( time() + ( 5 * HOUR_IN_SECONDS ), $preset );
		$this->assertLessThan( time() + ( 7 * HOUR_IN_SECONDS ), $preset );
		$this->assertSame( 0, Halt::expires_from_preset( 'forever' ) );

		$stamp = Halt::timestamp_from_local( '2026-12-05T15:00' );
		$this->assertSame( gmmktime( 15, 0, 0, 12, 5, 2026 ), $stamp );
		$this->assertSame( 0, Halt::timestamp_from_local( 'next tuesday' ) );
	}

	/**
	 * Automatic plugin and translation updates stay off while the halt is active.
	 */
	public function test_auto_update_filters_return_false_while_active(): void {
		Halt::start( time() + HOUR_IN_SECONDS );

		$this->assertFalse( Update_Plan::auto_updates_enabled( 'hello.php', 'plugin' ) );
		$this->assertFalse( Halt::filter_allow_auto_core_update( true ) );

		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		$translations = Translations::get_instance();
		$item         = (object) array(
			'language' => 'fr_FR',
		);

		$this->assertFalse( $translations->maybe_auto_update_translation( true, $item ) );

		Halt::clear();
		$this->assertTrue( Halt::filter_allow_auto_core_update( true ) );
	}

	/**
	 * The plan names the resume time and manual installs stay off.
	 */
	public function test_plan_and_manual_updates_are_halted(): void {
		$expires = time() + ( 2 * HOUR_IN_SECONDS );
		Halt::start( $expires );

		$decision = Update_Plan::decide(
			'plugin',
			'hello.php',
			'1.0',
			array(
				'new_version' => '1.1',
				'has_package' => true,
			),
			false,
			false,
			$expires
		);

		$this->assertSame( 'skip', $decision['action'] );
		$this->assertSame( 'halted', $decision['reason'] );
		$this->assertSame( 'halted', $decision['bucket'] );
		$this->assertStringContainsString( 'Halted until', $decision['label'] );
		$this->assertFalse( Upcoming::allows_manual_update( true, false, false, true, false ) );
	}

	/**
	 * Force Updates reports the halt instead of installing.
	 */
	public function test_force_updates_is_refused_while_halted(): void {
		Halt::start( time() + HOUR_IN_SECONDS );
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );

		$sent = null;
		MonkeyFunctions\when( 'wp_send_json_success' )->alias(
			static function ( $data = null ) use ( &$sent ) {
				$sent = $data;

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( 'sent' );
			}
		);

		$_POST = array(
			'nonce' => 'test',
		);

		try {
			( new Ajax() )->force_updates();
			$this->fail( 'Force updates should stop before installing.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'sent', $exception->getMessage() );
		}

		$this->assertIsArray( $sent );
		$this->assertSame( 'blocked', $sent['status'] );
		$this->assertStringContainsString( 'Updates are halted until', $sent['message'] );
	}

	/**
	 * Stub WordPress helpers used by the halt option.
	 */
	private function stub_helpers(): void {
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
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
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'current_user_can' )->justReturn( true );
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key ) {
				if ( 'date_format' === $key ) {
					return 'Y-m-d';
				}
				if ( 'time_format' === $key ) {
					return 'H:i';
				}

				return false;
			}
		);
		MonkeyFunctions\when( 'wp_date' )->alias(
			static function ( $format, $timestamp ) {
				return gmdate( (string) $format, (int) $timestamp );
			}
		);
		MonkeyFunctions\when( 'wp_timezone' )->alias(
			static function () {
				return new \DateTimeZone( 'UTC' );
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			function ( $key, $default_value = false ) {
				return array_key_exists( $key, $this->site_options ) ? $this->site_options[ $key ] : $default_value;
			}
		);
		MonkeyFunctions\when( 'update_site_option' )->alias(
			function ( $key, $value ) {
				$this->site_options[ $key ] = $value;

				return true;
			}
		);
		MonkeyFunctions\when( 'delete_site_option' )->alias(
			function ( $key ) {
				unset( $this->site_options[ $key ] );

				return true;
			}
		);
	}

	/**
	 * The WordPress notice stays on the Updates screen. UpdateBee screens use the header banner.
	 */
	public function test_admin_notice_shows_on_updates_and_plugin_settings_only(): void {
		$expires = time() + HOUR_IN_SECONDS;
		$this->assertTrue( Halt::start( $expires ) );
		MonkeyFunctions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/admin-post.php' );
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_url' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_attr' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_html_e' )->alias(
			static function ( $text ) {
				echo esc_html( $text );
			}
		);
		MonkeyFunctions\when( 'wp_nonce_field' )->alias(
			static function () {
				echo '<input type="hidden" name="_wpnonce" value="nonce" />';
			}
		);
		MonkeyFunctions\when( 'sanitize_key' )->returnArg( 1 );

		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- The test chooses the admin screen.
		$previous_page = $GLOBALS['pagenow'] ?? null;
		$previous_get  = $_GET['page'] ?? null;

		$GLOBALS['pagenow'] = 'index.php';
		unset( $_GET['page'] );
		$this->assertSame( '', $this->capture_admin_notice() );

		$GLOBALS['pagenow'] = 'plugins.php';
		$this->assertSame( '', $this->capture_admin_notice() );

		$GLOBALS['pagenow'] = 'update-core.php';
		$core_notice        = $this->capture_admin_notice();
		$this->assertStringContainsString( 'updatebee-updates-halt-notice', $core_notice );
		$this->assertStringContainsString( 'Turn updates back on', $core_notice );

		$GLOBALS['pagenow'] = 'tools.php';
		$_GET['page']       = 'updatebee';
		$this->assertSame( '', $this->capture_admin_notice() );
		$banner = $this->capture_settings_banner();
		$this->assertStringContainsString( 'updatebee-updates-halt-banner', $banner );
		$this->assertStringContainsString( 'data-expires-at="' . $expires . '"', $banner );
		$this->assertStringNotContainsString( 'notice notice-warning', $banner );
		$this->assertStringContainsString( 'Turn updates back on', $banner );

		$_GET['page'] = 'other-plugin';
		$this->assertSame( '', $this->capture_admin_notice() );

		Halt::clear();
		$this->assertSame( '', $this->capture_settings_banner() );

		if ( null === $previous_page ) {
			unset( $GLOBALS['pagenow'] );
		} else {
			$GLOBALS['pagenow'] = $previous_page;
		}

		if ( null === $previous_get ) {
			unset( $_GET['page'] );
		} else {
			$_GET['page'] = $previous_get;
		}
		// phpcs:enable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	}

	/**
	 * Render the halt admin notice.
	 *
	 * @return string Notice markup.
	 */
	private function capture_admin_notice(): string {
		ob_start();
		Halt::render_admin_notice();

		return (string) ob_get_clean();
	}

	/**
	 * Render the halt banner used on UpdateBee screens.
	 *
	 * @return string Banner markup.
	 */
	private function capture_settings_banner(): string {
		ob_start();
		Halt::render_settings_banner();

		return (string) ob_get_clean();
	}

	/**
	 * Drop a translations singleton left by this process.
	 */
	protected function tearDown(): void {
		$reflection = new ReflectionClass( Translations::class );
		$instance   = $reflection->getProperty( 'instance' );
		$instance->setValue( null, null );
		$_POST = array();
		parent::tearDown();
	}
}
