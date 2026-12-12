<?php
/**
 * Tests for the Upcoming delay-notice dismissal.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Delay_Notice;

/**
 * Delay_Notice test case.
 */
class DelayNoticeTest extends TestCase {

	/**
	 * Meta value stored for the current user during a test.
	 *
	 * @var mixed
	 */
	private $stored = '';

	/**
	 * How many times update_user_meta ran.
	 *
	 * @var int
	 */
	private $updates = 0;

	/**
	 * Stub user meta for user 1.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->stored  = '';
		$this->updates = 0;

		MonkeyFunctions\when( 'get_user_meta' )->alias(
			function ( $user_id, $key, $single ) {
				unset( $single );

				if ( 1 !== (int) $user_id || Delay_Notice::META_KEY !== $key ) {
					return '';
				}

				return $this->stored;
			}
		);
		MonkeyFunctions\when( 'update_user_meta' )->alias(
			function ( $user_id, $key, $value ) {
				++$this->updates;

				if ( 1 !== (int) $user_id || Delay_Notice::META_KEY !== $key ) {
					return false;
				}

				$this->stored = $value;

				return 10;
			}
		);
	}

	/**
	 * Missing meta means the notice is still showing.
	 */
	public function test_missing_meta_is_not_dismissed(): void {
		$this->assertFalse( Delay_Notice::is_dismissed() );
	}

	/**
	 * Dismissing stores 1 for the current user.
	 */
	public function test_dismiss_saves_the_flag(): void {
		$this->assertTrue( Delay_Notice::dismiss() );
		$this->assertSame( '1', $this->stored );
		$this->assertTrue( Delay_Notice::is_dismissed() );
		$this->assertSame( 1, $this->updates );
	}

	/**
	 * Dismissing a notice that is already hidden still succeeds.
	 */
	public function test_dismiss_again_succeeds_without_writing(): void {
		$this->stored = '1';

		$this->assertTrue( Delay_Notice::dismiss() );
		$this->assertSame( 0, $this->updates );
	}

	/**
	 * No signed-in user means the notice cannot be dismissed.
	 */
	public function test_user_id_zero_is_not_dismissed(): void {
		MonkeyFunctions\when( 'get_current_user_id' )->justReturn( 0 );

		$this->assertFalse( Delay_Notice::is_dismissed() );
		$this->assertFalse( Delay_Notice::dismiss() );
		$this->assertSame( 0, $this->updates );
	}
}
