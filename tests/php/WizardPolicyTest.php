<?php
/**
 * Tests for setup wizard policy mapping.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Admin\Wizard\Policy;
use UpdateBee\Options;

/**
 * Wizard policy mapping test case.
 */
class WizardPolicyTest extends TestCase {

	/**
	 * Reset the options cache.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		parent::tearDown();
	}

	/**
	 * Auto Update All turns on core, plugins, themes, and translations.
	 */
	public function test_all_policy_enables_every_automatic_update(): void {
		$this->stub_policy_helpers();
		$mapped = Policy::map_input( array( 'policy' => 'all' ) );

		$this->assertIsArray( $mapped );
		$this->assertSame( Policy::all_flags(), $mapped['flags'] );
		$this->assertNull( $mapped['plugins'] );
		$this->assertNull( $mapped['themes'] );
	}

	/**
	 * None turns automatic updates off and leaves lists unchanged.
	 */
	public function test_none_policy_sets_manual_updates(): void {
		$this->stub_policy_helpers();
		$mapped = Policy::map_input( array( 'policy' => 'none' ) );

		$this->assertIsArray( $mapped );
		$this->assertSame( Policy::none_flags(), $mapped['flags'] );
		$this->assertSame( 'on', $mapped['flags']['plugin_manual_updates_only'] );
		$this->assertNull( $mapped['plugins'] );
	}

	/**
	 * Selective choices write custom plugin and theme lists.
	 */
	public function test_selective_policy_maps_core_and_selected_assets(): void {
		$this->stub_policy_helpers();

		$mapped = Policy::map_input(
			array(
				'policy'       => 'selective',
				'core'         => 'minor',
				'plugins'      => array( 'akismet/akismet.php', 'missing/missing.php' ),
				'themes'       => array( 'twentytwentyfive' ),
				'translations' => '1',
			)
		);

		$this->assertIsArray( $mapped );
		$this->assertSame( 'off', $mapped['flags']['major_auto_updates'] );
		$this->assertSame( 'on', $mapped['flags']['minor_auto_updates'] );
		$this->assertSame( 'on', $mapped['flags']['plugin_auto_updates'] );
		$this->assertSame( 'on', $mapped['flags']['plugin_auto_updates_custom'] );
		$this->assertSame( array( 'akismet/akismet.php' ), $mapped['plugins'] );
		$this->assertSame( array( 'twentytwentyfive' ), $mapped['themes'] );
		$this->assertSame( 'on', $mapped['flags']['translation_auto_updates'] );
	}

	/**
	 * Selective with no plugins or themes leaves those groups on manual updates.
	 */
	public function test_selective_policy_with_empty_assets_uses_manual_plugin_and_theme_updates(): void {
		$this->stub_policy_helpers();

		$mapped = Policy::map_input(
			array(
				'policy'       => 'selective',
				'core'         => 'none',
				'plugins'      => array(),
				'themes'       => array(),
				'translations' => '0',
			)
		);

		$this->assertIsArray( $mapped );
		$this->assertSame( 'off', $mapped['flags']['major_auto_updates'] );
		$this->assertSame( 'off', $mapped['flags']['minor_auto_updates'] );
		$this->assertSame( 'off', $mapped['flags']['plugin_auto_updates'] );
		$this->assertSame( 'on', $mapped['flags']['plugin_manual_updates_only'] );
		$this->assertSame( 'off', $mapped['flags']['theme_auto_updates'] );
		$this->assertSame( 'off', $mapped['flags']['translation_auto_updates'] );
		$this->assertSame( 'on', $mapped['flags']['translation_manual_updates_only'] );
	}

	/**
	 * Stored all/none flags round-trip to the matching policy.
	 */
	public function test_form_from_options_infers_all_and_none(): void {
		$this->stub_policy_helpers();

		$this->assertSame( 'all', Policy::form_from_options( Policy::all_flags() )['policy'] );
		$this->assertSame( 'none', Policy::form_from_options( Policy::none_flags() )['policy'] );
	}

	/**
	 * Unknown policies are rejected.
	 */
	public function test_invalid_policy_is_rejected(): void {
		$this->stub_policy_helpers();
		$this->assertNull( Policy::map_input( array( 'policy' => 'maybe' ) ) );
	}

	/**
	 * Stub asset lookup helpers used by selective mapping.
	 */
	private function stub_policy_helpers(): void {
		MonkeyFunctions\when( 'sanitize_key' )->alias(
			static function ( $value ) {
				return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $value ) ?? '' );
			}
		);
		MonkeyFunctions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				return is_scalar( $value ) ? trim( (string) $value ) : '';
			}
		);
		MonkeyFunctions\when( 'apply_filters' )->returnArg( 2 );
		MonkeyFunctions\when( 'get_plugins' )->justReturn(
			array(
				'akismet/akismet.php'         => array(
					'Name' => 'Akismet',
				),
				'woocommerce/woocommerce.php' => array(
					'Name' => 'WooCommerce',
				),
			)
		);
		MonkeyFunctions\when( 'wp_get_themes' )->justReturn(
			array(
				'twentytwentyfive' => (object) array(),
			)
		);
		MonkeyFunctions\when( 'get_site_option' )->justReturn( array() );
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
	}
}
