<?php
/**
 * Tests for setup wizard progress.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Wizard\State;
use UpdateBee\Options;

/**
 * Wizard state test case.
 */
class WizardStateTest extends TestCase {

	/**
	 * In-memory site options.
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = array();

	/**
	 * Reset wizard and options caches.
	 */
	protected function tearDown(): void {
		State::flush_cache();
		Options::flush_cache();
		parent::tearDown();
	}

	/**
	 * A missing options row is treated as a fresh install.
	 */
	public function test_fresh_install_when_options_have_never_been_saved(): void {
		$this->stub_state_helpers();

		$this->assertTrue( State::is_fresh_install() );
		$this->assertTrue( State::should_force_wizard() );
		$this->assertFalse( State::started_fresh() );
	}

	/**
	 * Starting the wizard on a fresh install records that first run.
	 */
	public function test_start_records_a_fresh_install_run(): void {
		$this->stub_state_helpers();

		State::start( 'policy' );

		$this->assertTrue( State::started_fresh() );
		$this->assertTrue( State::get()['fresh'] );

		$this->site_options['updatebee_options'] = array(
			'major_auto_updates' => 'on',
		);
		State::set_step( 'notifications' );

		$this->assertFalse( State::is_fresh_install() );
		$this->assertTrue( State::started_fresh() );
		$this->assertTrue( $this->site_options['updatebee_wizard']['fresh'] );
		$this->assertTrue( State::should_force_wizard() );
	}

	/**
	 * Relaunching the wizard on an existing site does not mark a first run.
	 */
	public function test_start_on_existing_settings_is_not_a_fresh_run(): void {
		$this->stub_state_helpers();
		$this->site_options['updatebee_options'] = array(
			'enable_core_emails' => true,
		);

		State::start( 'policy' );

		$this->assertFalse( State::started_fresh() );
		$this->assertFalse( State::get()['fresh'] );
		$this->assertTrue( State::is_in_progress() );
		$this->assertFalse( State::should_force_wizard() );
	}

	/**
	 * Stored rows without a fresh flag are treated as relaunched sites.
	 */
	public function test_missing_fresh_flag_defaults_to_false(): void {
		$this->stub_state_helpers();
		$this->site_options['updatebee_wizard'] = array(
			'status' => 'in_progress',
			'step'   => 'notifications',
		);

		$this->assertFalse( State::started_fresh() );
		$this->assertFalse( State::get()['fresh'] );
		$this->assertTrue( State::is_in_progress() );
		$this->assertFalse( State::should_force_wizard() );
	}

	/**
	 * Saved settings keep the wizard closed on existing sites.
	 */
	public function test_existing_settings_do_not_force_the_wizard(): void {
		$this->stub_state_helpers();
		$this->site_options['updatebee_options'] = array(
			'major_auto_updates' => 'off',
		);

		$this->assertFalse( State::is_fresh_install() );
		$this->assertFalse( State::should_force_wizard() );
	}

	/**
	 * Resetting options writes defaults and does not reopen the wizard.
	 */
	public function test_reset_options_does_not_reopen_the_wizard(): void {
		$this->stub_state_helpers();
		$this->site_options['updatebee_options'] = array(
			'major_auto_updates' => 'on',
		);
		State::complete();

		// Reset All Options writes defaults into updatebee_options and leaves wizard state alone.
		$this->site_options['updatebee_options'] = array(
			'major_auto_updates' => 'off',
		);
		State::flush_cache();

		$this->assertArrayHasKey( 'updatebee_wizard', $this->site_options );
		$this->assertFalse( State::is_fresh_install() );
		$this->assertTrue( State::is_finished() );
		$this->assertFalse( State::should_force_wizard() );
	}

	/**
	 * Skip and complete both finish the wizard.
	 */
	public function test_skip_and_complete_finish_the_wizard(): void {
		$this->stub_state_helpers();

		State::start( 'policy' );
		$this->assertTrue( State::is_in_progress() );
		$this->assertTrue( State::should_force_wizard() );

		State::skip();
		$this->assertTrue( State::is_finished() );
		$this->assertFalse( State::should_force_wizard() );

		State::start( 'scheduling' );
		State::complete();
		$this->assertSame( 'completed', State::get()['status'] );
		$this->assertSame( 'security', State::get()['step'] );
	}

	/**
	 * Going back keeps the furthest unlocked step.
	 */
	public function test_set_step_keeps_furthest_when_going_back(): void {
		$this->stub_state_helpers();

		State::start( 'policy' );
		State::set_step( 'scheduling' );
		State::set_step( 'notifications' );
		State::set_step( 'security' );

		$state = State::set_step( 'notifications' );

		$this->assertIsArray( $state );
		$this->assertSame( 'notifications', $state['step'] );
		$this->assertSame( 'security', $state['furthest'] );
		$this->assertSame( 'notifications', State::get()['step'] );
		$this->assertSame( 'security', State::get()['furthest'] );
	}

	/**
	 * Stored rows without a furthest step fall back to the current step.
	 */
	public function test_missing_furthest_falls_back_to_the_current_step(): void {
		$this->stub_state_helpers();
		$this->site_options['updatebee_wizard'] = array(
			'status' => 'in_progress',
			'step'   => 'notifications',
		);

		$state = State::get();

		$this->assertSame( 'notifications', $state['step'] );
		$this->assertSame( 'notifications', $state['furthest'] );
	}

	/**
	 * Starting the wizard resets the furthest unlocked step.
	 */
	public function test_start_resets_furthest_step(): void {
		$this->stub_state_helpers();

		State::start( 'policy' );
		State::set_step( 'security' );
		State::complete();
		State::start( 'policy' );

		$this->assertSame( 'policy', State::get()['step'] );
		$this->assertSame( 'policy', State::get()['furthest'] );
	}

	/**
	 * The next step follows the four-step order.
	 */
	public function test_next_step_stops_after_security(): void {
		$this->stub_state_helpers();
		$this->assertSame( 'scheduling', State::next_step( 'policy' ) );
		$this->assertSame( 'notifications', State::next_step( 'scheduling' ) );
		$this->assertSame( 'security', State::next_step( 'notifications' ) );
		$this->assertNull( State::next_step( 'security' ) );
	}

	/**
	 * Stub option storage and sanitizers.
	 */
	private function stub_state_helpers(): void {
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
		MonkeyFunctions\when( 'delete_site_option' )->justReturn( true );
	}
}
