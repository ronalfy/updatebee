<?php
/**
 * Tests for the Plugins screen security-update row.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use ReflectionClass;
use UpdateBee\Admin\Security_Update_Notice;
use UpdateBee\Options;
use UpdateBee\Updates\Halt;
use UpdateBee\Updates\Hide_Blocked_Updates;
use UpdateBee\Updates\Vulnerability;

/**
 * Security_Update_Notice test case.
 */
class SecurityUpdateNoticeTest extends TestCase {

	/**
	 * Clear cached options and the hide-blocked singleton.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		Halt::flush_cache();
		$this->reset_hide_blocked_singleton();
		parent::tearDown();
	}

	/**
	 * A fixing offer is listed for the red row.
	 */
	public function test_security_files_include_a_fixing_offer(): void {
		$this->stub_plugin_offer( true, $this->fixing_cache() );

		$files = ( new Security_Update_Notice() )->security_plugin_files();

		$this->assertSame( array( 'akismet/akismet.php' ), $files );
	}

	/**
	 * The scan switch keeps a fixing range off the Plugins screen.
	 */
	public function test_security_files_stay_empty_while_the_scan_is_off(): void {
		$this->stub_plugin_offer( false, $this->fixing_cache() );

		$this->assertSame( array(), ( new Security_Update_Notice() )->security_plugin_files() );
	}

	/**
	 * An offer that stays inside the vulnerable range is not a security update.
	 */
	public function test_security_files_stay_empty_when_the_offer_stays_in_range(): void {
		$this->stub_plugin_offer( true, $this->open_cache() );

		$this->assertSame( array(), ( new Security_Update_Notice() )->security_plugin_files() );
	}

	/**
	 * A blocked plugin loses the yellow update row and still gets the red banner.
	 */
	public function test_hidden_update_row_still_prints_the_red_banner(): void {
		$this->stub_plugin_offer( true, $this->fixing_cache(), array( 'akismet' ) );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_attr' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );
		MonkeyFunctions\when( 'is_network_admin' )->justReturn( false );
		MonkeyFunctions\when( 'is_plugin_active' )->justReturn( true );

		$plugins = $this->plugin_transient();
		$hidden  = Hide_Blocked_Updates::get_instance()->filter_plugins( $plugins );

		$this->assertIsObject( $hidden );
		$this->assertArrayNotHasKey( 'akismet/akismet.php', $hidden->response );
		$this->assertSame( array( 'akismet/akismet.php' ), ( new Security_Update_Notice() )->security_plugin_files() );

		ob_start();
		( new Security_Update_Notice() )->render_row( 'akismet/akismet.php', array( 'Name' => 'Akismet' ) );
		$html = ob_get_clean();

		$this->assertIsString( $html );
		$this->assertStringContainsString( 'plugin-update-tr active', $html );
		$this->assertStringContainsString( 'notice inline notice-error notice-alt', $html );
		$this->assertStringContainsString( 'Version 2.0 fixes a known security issue: CVE-1.', $html );
		$this->assertStringNotContainsString( 'notice-warning', $html );
		$this->assertStringContainsString( 'data-plugin="akismet/akismet.php"', $html );
	}

	/**
	 * A fixing theme offer is listed for the red row.
	 */
	public function test_security_themes_include_a_fixing_offer(): void {
		$this->stub_theme_offer( true, $this->theme_fixing_cache() );

		$this->assertSame( array( 'twentytwentyfour' ), ( new Security_Update_Notice() )->security_theme_stylesheets() );
	}

	/**
	 * The scan switch keeps a fixing theme off the Themes screen.
	 */
	public function test_security_themes_stay_empty_while_the_scan_is_off(): void {
		$this->stub_theme_offer( false, $this->theme_fixing_cache() );

		$this->assertSame( array(), ( new Security_Update_Notice() )->security_theme_stylesheets() );
	}

	/**
	 * A blocked theme loses the yellow update row and still gets the red banner.
	 */
	public function test_hidden_theme_update_row_still_prints_the_red_banner(): void {
		$this->stub_theme_offer( true, $this->theme_fixing_cache(), array( 'twentytwentyfour' ) );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_attr' )->returnArg( 1 );
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );

		$themes = $this->theme_transient();
		$hidden = Hide_Blocked_Updates::get_instance()->filter_themes( $themes );

		$this->assertIsObject( $hidden );
		$this->assertArrayNotHasKey( 'twentytwentyfour', $hidden->response );
		$this->assertSame( array( 'twentytwentyfour' ), ( new Security_Update_Notice() )->security_theme_stylesheets() );

		$theme = new class() {
			/**
			 * Whether the theme is allowed on the network.
			 *
			 * @param string $context Network or site.
			 * @return bool
			 */
			public function is_allowed( $context ) {
				unset( $context );

				return true;
			}
		};

		ob_start();
		( new Security_Update_Notice() )->render_theme_row( 'twentytwentyfour', $theme );
		$html = ob_get_clean();

		$this->assertIsString( $html );
		$this->assertStringContainsString( 'plugin-update-tr active', $html );
		$this->assertStringContainsString( 'notice inline notice-error notice-alt', $html );
		$this->assertStringContainsString( 'Version 2.0 fixes a known security issue: CVE-1.', $html );
		$this->assertStringContainsString( 'id="twentytwentyfour-security-update"', $html );
	}

	/**
	 * The network Themes screen hooks the banner after WordPress's update row.
	 */
	public function test_register_rows_hooks_the_network_themes_screen(): void {
		$this->stub_theme_offer( true, $this->theme_fixing_cache() );
		MonkeyFunctions\when( 'is_admin' )->justReturn( true );

		$screen = 'themes-network';
		MonkeyFunctions\when( 'get_current_screen' )->alias(
			static function () use ( &$screen ) {
				return (object) array(
					'id' => $screen,
				);
			}
		);

		$added = array();
		MonkeyFunctions\when( 'add_action' )->alias(
			static function ( $hook, $callback = null, $priority = 10 ) use ( &$added ) {
				unset( $callback );
				$added[] = array( $hook, $priority );

				return true;
			}
		);

		( new Security_Update_Notice() )->register_rows();
		$this->assertSame(
			array(
				array( 'after_theme_row_twentytwentyfour', 11 ),
			),
			$added
		);

		$screen = 'plugins';
		$added  = array();
		( new Security_Update_Notice() )->register_rows();
		$this->assertSame( array(), $added );
	}

	/**
	 * The single-site theme browser keeps the security sentence with the update notice.
	 */
	public function test_prepare_themes_for_js_appends_the_security_notice(): void {
		$this->stub_theme_offer( true, $this->theme_fixing_cache() );
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );

		$prepared = ( new Security_Update_Notice() )->prepare_themes_for_js(
			array(
				'twentytwentyfour' => array(
					'id'        => 'twentytwentyfour',
					'hasUpdate' => true,
					'update'    => '<p>There is a new version.</p>',
				),
				'twentytwentyfive' => array(
					'id'        => 'twentytwentyfive',
					'hasUpdate' => false,
					'update'    => '',
				),
			)
		);

		$this->assertIsArray( $prepared );
		$this->assertStringContainsString( 'There is a new version.', $prepared['twentytwentyfour']['update'] );
		$this->assertStringContainsString( 'notice notice-error notice-alt inline', $prepared['twentytwentyfour']['update'] );
		$this->assertStringContainsString( 'Version 2.0 fixes a known security issue: CVE-1.', $prepared['twentytwentyfour']['update'] );
		$this->assertSame( '', $prepared['twentytwentyfive']['update'] );
	}

	/**
	 * Several fixed issues are named, and the rest are counted.
	 */
	public function test_security_message_names_three_issues_and_counts_the_rest(): void {
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );

		$this->assertSame(
			'Version 2.0 fixes known security issues: CVE-1, CVE-2, CVE-3, and 2 more.',
			Vulnerability::security_update_message( '2.0', array( 'CVE-1', 'CVE-2', 'CVE-3', 'CVE-4', 'CVE-5' ) )
		);
	}

	/**
	 * Plugin screens hook the banner after WordPress's update row. Other screens do not.
	 */
	public function test_register_rows_hooks_only_the_plugins_screens(): void {
		$this->stub_plugin_offer( true, $this->fixing_cache() );
		MonkeyFunctions\when( 'is_admin' )->justReturn( true );

		$screen = 'plugins';
		MonkeyFunctions\when( 'get_current_screen' )->alias(
			static function () use ( &$screen ) {
				return (object) array(
					'id' => $screen,
				);
			}
		);

		$added = array();
		MonkeyFunctions\when( 'add_action' )->alias(
			static function ( $hook, $callback = null, $priority = 10 ) use ( &$added ) {
				unset( $callback );
				$added[] = array( $hook, $priority );

				return true;
			}
		);

		( new Security_Update_Notice() )->register_rows();
		$this->assertSame(
			array(
				array( 'after_plugin_row_akismet/akismet.php', 11 ),
			),
			$added
		);

		$screen = 'plugins-network';
		$added  = array();
		( new Security_Update_Notice() )->register_rows();
		$this->assertSame(
			array(
				array( 'after_plugin_row_akismet/akismet.php', 11 ),
			),
			$added
		);

		$screen = 'dashboard';
		$added  = array();
		( new Security_Update_Notice() )->register_rows();
		$this->assertSame( array(), $added );
	}

	/**
	 * Stub one installed plugin, its update, and the vulnerability cache.
	 *
	 * @param bool                 $enabled Whether the scan is on.
	 * @param array<string, mixed> $cache   Plugin vulnerability map.
	 * @param array<int, string>   $blocked Blocked plugin directory slugs.
	 */
	private function stub_plugin_offer( bool $enabled, array $cache, array $blocked = array() ): void {
		if ( ! defined( 'WP_PLUGIN_DIR' ) ) {
			define( 'WP_PLUGIN_DIR', ABSPATH . 'wp-content/plugins' );
		}

		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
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
		MonkeyFunctions\when( 'get_plugin_data' )->justReturn(
			array(
				'Version' => '1.0',
			)
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) use ( $enabled, $blocked ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'vulnerability_scan_enabled' => $enabled,
						'blocked_plugins'            => $blocked,
					);
				}

				return $default_value;
			}
		);
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $default_value = false ) use ( $cache ) {
				if ( Vulnerability::PLUGIN_CACHE === $key ) {
					return $cache;
				}

				return $default_value;
			}
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			function ( $key ) {
				if ( 'update_plugins' !== $key ) {
					return false;
				}

				return $this->plugin_transient();
			}
		);
		Options::flush_cache();
	}

	/**
	 * Pending plugin update used by the notice.
	 *
	 * @return object
	 */
	private function plugin_transient(): object {
		return (object) array(
			'response' => array(
				'akismet/akismet.php' => (object) array(
					'slug'        => 'akismet',
					'new_version' => '2.0',
				),
			),
		);
	}

	/**
	 * Cache entry where 1.0 is affected and 2.0 is not.
	 *
	 * @return array<string, mixed>
	 */
	private function fixing_cache(): array {
		return array(
			'akismet' => array(
				'fetched_at'      => 1,
				'known'           => true,
				'vulnerabilities' => array(
					array(
						'min_version'  => '',
						'min_operator' => '',
						'max_version'  => '2.0',
						'max_operator' => 'lt',
						'unfixed'      => false,
						'name'         => 'Old issue',
						'cve'          => 'CVE-1',
					),
				),
			),
		);
	}

	/**
	 * Cache entry that still contains both the installed and offered versions.
	 *
	 * @return array<string, mixed>
	 */
	private function open_cache(): array {
		return array(
			'akismet' => array(
				'fetched_at'      => 1,
				'known'           => true,
				'vulnerabilities' => array(
					array(
						'min_version'  => '',
						'min_operator' => '',
						'max_version'  => '9.0',
						'max_operator' => 'lt',
						'unfixed'      => false,
					),
				),
			),
		);
	}

	/**
	 * Stub one installed theme, its update, and the vulnerability cache.
	 *
	 * @param bool                 $enabled Whether the scan is on.
	 * @param array<string, mixed> $cache   Theme vulnerability map.
	 * @param array<int, string>   $blocked Blocked theme stylesheets.
	 */
	private function stub_theme_offer( bool $enabled, array $cache, array $blocked = array() ): void {
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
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
		MonkeyFunctions\when( 'wp_get_theme' )->alias(
			static function () {
				return new class() {
					/**
					 * Theme header value.
					 *
					 * @param string $key Header key.
					 * @return string
					 */
					public function get( $key ) {
						return 'Version' === $key ? '1.0' : '';
					}
				};
			}
		);
		MonkeyFunctions\when( 'get_site_option' )->alias(
			static function ( $key, $default_value = false ) use ( $enabled, $blocked ) {
				if ( 'updatebee_options' === $key ) {
					return array(
						'vulnerability_scan_enabled' => $enabled,
						'blocked_themes'             => $blocked,
					);
				}

				return $default_value;
			}
		);
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $key, $default_value = false ) use ( $cache ) {
				if ( Vulnerability::THEME_CACHE === $key ) {
					return $cache;
				}

				return $default_value;
			}
		);
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			function ( $key ) {
				if ( 'update_themes' !== $key ) {
					return false;
				}

				return $this->theme_transient();
			}
		);
		Options::flush_cache();
	}

	/**
	 * Pending theme update used by the notice.
	 *
	 * @return object
	 */
	private function theme_transient(): object {
		return (object) array(
			'response' => array(
				'twentytwentyfour' => array(
					'new_version' => '2.0',
				),
			),
		);
	}

	/**
	 * Cache entry where theme 1.0 is affected and 2.0 is not.
	 *
	 * @return array<string, mixed>
	 */
	private function theme_fixing_cache(): array {
		return array(
			'twentytwentyfour' => array(
				'fetched_at'      => 1,
				'known'           => true,
				'vulnerabilities' => array(
					array(
						'min_version'  => '',
						'min_operator' => '',
						'max_version'  => '2.0',
						'max_operator' => 'lt',
						'unfixed'      => false,
						'name'         => 'Old issue',
						'cve'          => 'CVE-1',
					),
				),
			),
		);
	}

	/**
	 * Clear the hide-blocked singleton and its suspend flag.
	 */
	private function reset_hide_blocked_singleton(): void {
		$reflection = new ReflectionClass( Hide_Blocked_Updates::class );

		$instance = $reflection->getProperty( 'instance' );
		$instance->setValue( null, null );

		$suspended = $reflection->getProperty( 'suspended' );
		$suspended->setValue( null, false );
	}
}
