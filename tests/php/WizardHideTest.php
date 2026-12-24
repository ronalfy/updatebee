<?php
/**
 * Tests for hiding the Setup Wizard card on Tools.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Ajax;
use UpdateBee\Admin\Templates\Tools;
use UpdateBee\Admin\Wizard\Init as Wizard_Init;
use UpdateBee\Admin\Wizard\State;
use UpdateBee\Options;

/**
 * Setup Wizard card hide test case.
 */
class WizardHideTest extends TestCase {

	/**
	 * In-memory site options.
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = array();

	/**
	 * Reset caches after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		State::flush_cache();
		parent::tearDown();
	}

	/**
	 * Hide flag suppresses the Setup Wizard card in the Tools UI payload.
	 */
	public function test_hide_flag_suppresses_tools_payload(): void {
		$this->stub_helpers();

		$this->assertTrue( Wizard_Init::should_show_card() );
		$this->assertTrue( Tools::get_script_data()['showSetupWizard'] );

		$this->assertTrue( Wizard_Init::hide() );
		$this->assertSame( 1, $this->site_options[ Wizard_Init::HIDE_OPTION ] );
		$this->assertTrue( Wizard_Init::is_hidden() );
		$this->assertFalse( Wizard_Init::should_show_card() );
		$this->assertFalse( Tools::get_script_data()['showSetupWizard'] );
	}

	/**
	 * Unhiding the Setup Wizard restores the card and leaves settings and wizard state alone.
	 */
	public function test_unhide_setup_wizard_clears_hide_flag_without_wiping_options(): void {
		$this->stub_helpers();

		$stored_options = array(
			'major_auto_updates' => 'on',
			'delay_updates'      => 7,
		);
		$wizard_state   = array(
			'status'   => 'completed',
			'step'     => 'security',
			'furthest' => 'security',
			'fresh'    => false,
		);

		$this->site_options['updatebee_options']        = $stored_options;
		$this->site_options['updatebee_wizard']         = $wizard_state;
		$this->site_options[ Wizard_Init::HIDE_OPTION ] = 1;

		$this->assertFalse( Wizard_Init::should_show_card() );

		Options::unhide_setup_wizard();

		$this->assertArrayNotHasKey( Wizard_Init::HIDE_OPTION, $this->site_options );
		$this->assertFalse( Wizard_Init::is_hidden() );
		$this->assertSame( $stored_options, $this->site_options['updatebee_options'] );
		$this->assertSame( $wizard_state, $this->site_options['updatebee_wizard'] );
		$this->assertTrue( Wizard_Init::should_show_card() );
		$this->assertTrue( Tools::get_script_data()['showSetupWizard'] );
	}

	/**
	 * Resetting UpdateBee options clears the hide flag so the card can return.
	 */
	public function test_reset_options_clears_setup_wizard_hide_flag(): void {
		$this->stub_helpers();

		$this->site_options[ Wizard_Init::HIDE_OPTION ] = 1;

		$this->assertFalse( Wizard_Init::should_show_card() );

		Options::reset_options();

		$this->assertArrayNotHasKey( Wizard_Init::HIDE_OPTION, $this->site_options );
		$this->assertFalse( Wizard_Init::is_hidden() );
		$this->assertTrue( Wizard_Init::should_show_card() );
		$this->assertTrue( Tools::get_script_data()['showSetupWizard'] );
	}

	/**
	 * Resetting importers does not restore the Setup Wizard card.
	 */
	public function test_reset_importer_options_leaves_setup_wizard_hidden(): void {
		$this->stub_helpers();

		$this->site_options[ Wizard_Init::HIDE_OPTION ] = 1;

		Options::reset_importer_options();

		$this->assertSame( 1, $this->site_options[ Wizard_Init::HIDE_OPTION ] );
		$this->assertTrue( Wizard_Init::is_hidden() );
		$this->assertFalse( Wizard_Init::should_show_card() );
	}

	/**
	 * Hiding the card skips an in-progress wizard so later visits stay in admin.
	 */
	public function test_hide_skips_in_progress_wizard_and_blocks_force(): void {
		$this->stub_helpers();

		$this->site_options['updatebee_options'] = array(
			'major_auto_updates' => 'on',
		);
		State::start( 'policy' );

		$this->assertTrue( State::is_in_progress() );
		$this->assertFalse( State::should_force_wizard() );

		$this->assertTrue( Wizard_Init::hide() );
		State::flush_cache();

		$this->assertTrue( Wizard_Init::is_hidden() );
		$this->assertTrue( State::is_finished() );
		$this->assertSame( 'skipped', State::get()['status'] );
		$this->assertFalse( State::should_force_wizard() );
		$this->assertFalse( Wizard_Init::should_show_card() );
	}

	/**
	 * Hiding during a first-run also skips the wizard and stops auto-open.
	 */
	public function test_hide_skips_first_run_in_progress_wizard(): void {
		$this->stub_helpers();

		State::start( 'policy' );

		$this->assertTrue( State::started_fresh() );
		$this->assertTrue( State::should_force_wizard() );

		$this->assertTrue( Wizard_Init::hide() );
		State::flush_cache();

		$this->assertTrue( Wizard_Init::is_hidden() );
		$this->assertSame( 'skipped', State::get()['status'] );
		$this->assertFalse( State::should_force_wizard() );
	}

	/**
	 * Unhiding restores the card and does not start the wizard.
	 */
	public function test_unhide_does_not_start_the_wizard(): void {
		$this->stub_helpers();

		$wizard_state = array(
			'status'   => 'skipped',
			'step'     => 'policy',
			'furthest' => 'policy',
			'fresh'    => false,
		);

		$this->site_options['updatebee_options']        = array(
			'major_auto_updates' => 'on',
		);
		$this->site_options['updatebee_wizard']         = $wizard_state;
		$this->site_options[ Wizard_Init::HIDE_OPTION ] = 1;

		Options::unhide_setup_wizard();
		State::flush_cache();

		$this->assertTrue( Wizard_Init::should_show_card() );
		$this->assertSame( $wizard_state, $this->site_options['updatebee_wizard'] );
		$this->assertTrue( State::is_finished() );
		$this->assertFalse( State::is_in_progress() );
		$this->assertFalse( State::should_force_wizard() );
	}

	/**
	 * A failed hide write leaves the card visible.
	 */
	public function test_hide_returns_false_when_the_write_fails(): void {
		$this->stub_helpers();
		MonkeyFunctions\when( 'update_site_option' )->justReturn( false );

		$this->assertFalse( Wizard_Init::hide() );
		$this->assertFalse( Wizard_Init::is_hidden() );
		$this->assertTrue( Wizard_Init::should_show_card() );
		$this->assertTrue( Tools::get_script_data()['showSetupWizard'] );
	}

	/**
	 * Hiding an already-hidden card is success even when the option is unchanged.
	 */
	public function test_hide_succeeds_when_the_card_is_already_hidden(): void {
		$this->stub_helpers();
		$this->site_options[ Wizard_Init::HIDE_OPTION ] = 1;
		MonkeyFunctions\when( 'update_site_option' )->justReturn( false );

		$this->assertTrue( Wizard_Init::hide() );
		$this->assertTrue( Wizard_Init::is_hidden() );
		$this->assertFalse( Wizard_Init::should_show_card() );
	}

	/**
	 * Ajax reports a failed hide instead of removing the card.
	 */
	public function test_hide_setup_wizard_reports_failure_when_the_write_fails(): void {
		$this->stub_helpers();
		$this->stub_ajax_helpers();
		MonkeyFunctions\when( 'update_site_option' )->justReturn( false );

		$sent = null;
		MonkeyFunctions\when( 'wp_send_json_error' )->alias(
			static function ( $data = null ) use ( &$sent ) {
				$sent = $data;

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( 'error' );
			}
		);
		MonkeyFunctions\when( 'wp_send_json_success' )->alias(
			static function (): void {
				throw new \RuntimeException( 'success' );
			}
		);

		$_POST = array(
			'nonce' => 'test',
		);

		try {
			( new Ajax() )->hide_setup_wizard();
			$this->fail( 'A failed hide should stop the request.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'error', $exception->getMessage() );
		}

		$this->assertIsArray( $sent );
		$this->assertSame( 'The setup wizard could not be hidden.', $sent['message'] );
		$this->assertFalse( Wizard_Init::is_hidden() );
		$this->assertTrue( Wizard_Init::should_show_card() );
	}

	/**
	 * Ajax treats an already-hidden card as success.
	 */
	public function test_hide_setup_wizard_succeeds_when_the_card_is_already_hidden(): void {
		$this->stub_helpers();
		$this->stub_ajax_helpers();
		$this->site_options[ Wizard_Init::HIDE_OPTION ] = 1;
		MonkeyFunctions\when( 'update_site_option' )->justReturn( false );

		$sent = null;
		MonkeyFunctions\when( 'wp_send_json_success' )->alias(
			static function ( $data = null ) use ( &$sent ) {
				$sent = $data;

				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Test double, not rendered output.
				throw new \RuntimeException( 'success' );
			}
		);
		MonkeyFunctions\when( 'wp_send_json_error' )->alias(
			static function (): void {
				throw new \RuntimeException( 'error' );
			}
		);

		$_POST = array(
			'nonce' => 'test',
		);

		try {
			( new Ajax() )->hide_setup_wizard();
			$this->fail( 'A successful hide should stop the request.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'success', $exception->getMessage() );
		}

		$this->assertIsArray( $sent );
		$this->assertSame( 'The setup wizard will no longer be shown.', $sent['message'] );
		$this->assertTrue( Wizard_Init::is_hidden() );
	}

	/**
	 * Stub option storage and helpers used by the Tools payload.
	 */
	private function stub_helpers(): void {
		$this->site_options = array();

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
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $default_value = false ) {
				if ( 'gmt_offset' === $key ) {
					return 0;
				}
				return $default_value;
			}
		);
		MonkeyFunctions\when( 'sanitize_key' )->alias(
			static function ( $value ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ?? '' );
			}
		);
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
		MonkeyFunctions\when( 'wp_create_nonce' )->alias(
			static function ( $action ) {
				return $action . '-nonce';
			}
		);
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'admin_url' )->alias(
			static function ( $path = '' ) {
				return 'https://example.com/wp-admin/' . ltrim( (string) $path, '/' );
			}
		);
		MonkeyFunctions\when( 'sanitize_title' )->returnArg();
		MonkeyFunctions\when( 'add_query_arg' )->alias(
			static function ( $args, $url ) {
				if ( ! is_array( $args ) ) {
					return $url;
				}
				return $url . '&' . http_build_query( $args );
			}
		);
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'is_plugin_active' )->justReturn( false );
		MonkeyFunctions\when( 'wp_timezone_string' )->justReturn( 'UTC' );
	}

	/**
	 * Stub capability and nonce checks used by the hide Ajax handler.
	 */
	private function stub_ajax_helpers(): void {
		MonkeyFunctions\when( 'current_user_can' )->justReturn( true );
		MonkeyFunctions\when( 'check_ajax_referer' )->justReturn( true );
	}
}
