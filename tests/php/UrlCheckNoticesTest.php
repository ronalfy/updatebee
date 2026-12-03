<?php
/**
 * Tests for the URL check notice policy.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\UrlChecks\Notices;

/**
 * URL check notice option test case.
 */
class UrlCheckNoticesTest extends TestCase {

	/**
	 * A missing option reads as empty recipients and off switches.
	 */
	public function test_missing_option_uses_empty_defaults(): void {
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $fallback = false ) {
				unset( $key );

				return $fallback;
			}
		);

		$stored = Notices::get();

		$this->assertSame( array(), $stored['success_recipients'] );
		$this->assertSame( array(), $stored['failure_recipients'] );
		$this->assertFalse( $stored['success_slack'] );
		$this->assertFalse( $stored['success_discord'] );
		$this->assertFalse( $stored['failure_slack'] );
		$this->assertFalse( $stored['failure_discord'] );
	}

	/**
	 * A single site saves the option with autoload off.
	 */
	public function test_single_site_save_disables_autoload(): void {
		$calls = array();
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'update_option' )->alias(
			static function ( $key, $value, $autoload = null ) use ( &$calls ) {
				$calls[] = array( $key, $value, $autoload );
				return true;
			}
		);

		$saved = Notices::update(
			array(
				'success_recipients' => array( 'ops@example.com' ),
				'success_slack'      => 'true',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( array( 'ops@example.com' ), $saved['success_recipients'] );
		$this->assertTrue( $saved['success_slack'] );
		$this->assertFalse( $saved['failure_discord'] );
		$this->assertSame( Notices::OPTION_KEY, $calls[0][0] );
		$this->assertFalse( $calls[0][2] );
	}

	/**
	 * Multisite writes the network option and does not autoload a blog option.
	 */
	public function test_multisite_save_uses_the_site_option(): void {
		$site_calls   = array();
		$option_calls = 0;
		MonkeyFunctions\when( 'is_multisite' )->justReturn( true );
		MonkeyFunctions\when( 'update_site_option' )->alias(
			static function ( $key, $value ) use ( &$site_calls ) {
				$site_calls[] = array( $key, $value );
				return true;
			}
		);
		MonkeyFunctions\when( 'update_option' )->alias(
			static function () use ( &$option_calls ) {
				++$option_calls;
				return true;
			}
		);

		$saved = Notices::update(
			array(
				'failure_discord' => true,
			)
		);

		$this->assertIsArray( $saved );
		$this->assertTrue( $saved['failure_discord'] );
		$this->assertSame( Notices::OPTION_KEY, $site_calls[0][0] );
		$this->assertSame( 0, $option_calls );
	}

	/**
	 * An invalid address is rejected and nothing is written.
	 */
	public function test_invalid_email_is_rejected(): void {
		$calls = 0;
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'update_option' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return true;
			}
		);

		$saved = Notices::update(
			array(
				'failure_recipients' => array( 'not-an-email' ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_notice_email', $saved->get_error_code() );
		$this->assertSame( 0, $calls );
	}

	/**
	 * An unchanged option is still a successful save.
	 */
	public function test_unchanged_option_save_succeeds(): void {
		$stored = null;
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'update_option' )->alias(
			static function ( $key, $value, $autoload = null ) use ( &$stored ) {
				unset( $key, $autoload );

				$stored = $value;
				return false;
			}
		);
		MonkeyFunctions\when( 'get_option' )->alias(
			static function () use ( &$stored ) {
				return $stored;
			}
		);

		$saved = Notices::update(
			array(
				'success_slack' => true,
			)
		);

		$this->assertIsArray( $saved );
		$this->assertTrue( $saved['success_slack'] );
	}

	/**
	 * A failed write is not reported as a saved policy.
	 */
	public function test_failed_option_write_is_an_error(): void {
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'update_option' )->justReturn( false );
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $fallback = null ) {
				unset( $key );

				return $fallback;
			}
		);

		$saved = Notices::update(
			array(
				'success_slack' => true,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_notice_save', $saved->get_error_code() );
	}

	/**
	 * A nonempty address that sanitizes to empty is rejected.
	 */
	public function test_nonempty_address_that_sanitizes_empty_is_rejected(): void {
		$calls = 0;
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'update_option' )->alias(
			static function () use ( &$calls ) {
				++$calls;
				return true;
			}
		);

		$saved = Notices::update(
			array(
				'failure_recipients' => array( '!!!' ),
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_notice_email', $saved->get_error_code() );
		$this->assertSame( 0, $calls );
	}

	/**
	 * A stored network option is read back with defaults for the unset card.
	 */
	public function test_multisite_read_fills_defaults(): void {
		MonkeyFunctions\when( 'is_multisite' )->justReturn( true );
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $fallback = array() ) {
				unset( $key, $fallback );

				return array(
					'failure_recipients' => array( 'ops@example.com' ),
					'failure_discord'    => 1,
				);
			}
		);

		$stored = Notices::get();

		$this->assertSame( array( 'ops@example.com' ), $stored['failure_recipients'] );
		$this->assertTrue( $stored['failure_discord'] );
		$this->assertSame( array(), $stored['success_recipients'] );
		$this->assertFalse( $stored['success_slack'] );
	}
}
