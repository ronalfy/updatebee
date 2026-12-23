<?php
/**
 * Tests for translation auto-updates, deferral, and pack helpers.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Options;
use UpdateBee\Updates\Halt;
use UpdateBee\Updates\Translations;

/**
 * Translation pack policy and WordPress 7.2 deferral.
 */
class TranslationsTest extends TestCase {

	/**
	 * Deferred packs stored by the test doubles.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $deferred = array();

	/**
	 * In-memory site options.
	 *
	 * @var array<string, mixed>
	 */
	private array $site_options = array();

	/**
	 * Stub WordPress helpers used by translation packs.
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->deferred     = array();
		$this->site_options = array(
			'updatebee_options' => array(
				'translation_auto_updates'        => 'on',
				'translation_auto_updates_custom' => 'off',
				'blocked_translations'            => array(),
			),
		);
		Options::flush_cache();
		Halt::flush_cache();
		$this->stub_helpers();
	}

	/**
	 * Clear option caches after each test.
	 */
	protected function tearDown(): void {
		Options::flush_cache();
		Halt::flush_cache();
		parent::tearDown();
	}

	/**
	 * A false WordPress decision stays false even when the locale would auto-update.
	 */
	public function test_auto_update_filter_keeps_a_false_decision(): void {
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		$translations = Translations::get_instance();
		$item         = (object) array(
			'type'     => 'core',
			'slug'     => 'default',
			'language' => 'de_DE',
			'version'  => '7.2',
		);

		$this->assertFalse( $translations->maybe_auto_update_translation( false, $item ) );
		$this->assertTrue( $translations->maybe_auto_update_translation( true, $item ) );
	}

	/**
	 * A deferred pack is not auto-updated.
	 */
	public function test_auto_update_filter_skips_a_deferred_pack(): void {
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		$item = (object) array(
			'type'     => 'plugin',
			'slug'     => 'akismet',
			'language' => 'de_DE',
			'version'  => '5.0.1',
		);
		$this->deferred[ wp_get_translation_update_id( $item ) ] = array(
			'type'     => 'plugin',
			'slug'     => 'akismet',
			'language' => 'de_DE',
			'version'  => '5.0.1',
		);

		$translations = Translations::get_instance();

		$this->assertTrue( Translations::is_deferred( $item ) );
		$this->assertFalse( $translations->maybe_auto_update_translation( true, $item ) );
	}

	/**
	 * Deferring one pack leaves other deferred packs in place.
	 */
	public function test_set_deferred_adds_and_removes_one_pack(): void {
		$german = array(
			'type'     => 'core',
			'slug'     => 'default',
			'language' => 'de_DE',
			'version'  => '7.2',
		);
		$french = array(
			'type'     => 'core',
			'slug'     => 'default',
			'language' => 'fr_FR',
			'version'  => '7.2',
		);
		$this->deferred[ wp_get_translation_update_id( $french ) ] = $french;

		$this->assertTrue( Translations::set_deferred( $german, true ) );
		$this->assertTrue( Translations::is_deferred( $german ) );
		$this->assertTrue( Translations::is_deferred( $french ) );

		$this->assertTrue( Translations::set_deferred( $german, false ) );
		$this->assertFalse( Translations::is_deferred( $german ) );
		$this->assertTrue( Translations::is_deferred( $french ) );
	}

	/**
	 * The automatic fallback keeps only packs the locale policy would install.
	 */
	public function test_automatic_fallback_skips_deferred_and_disabled_locales(): void {
		$this->site_options['updatebee_options']['translation_auto_updates_custom'] = 'on';
		$this->site_options['updatebee_options']['auto_update_translations']        = array( 'de_DE' );
		Options::flush_cache();

		$german = (object) array(
			'type'     => 'core',
			'slug'     => 'default',
			'language' => 'de_DE',
			'version'  => '7.2',
		);
		$french = (object) array(
			'type'     => 'core',
			'slug'     => 'default',
			'language' => 'fr_FR',
			'version'  => '7.2',
		);
		$held   = (object) array(
			'type'     => 'plugin',
			'slug'     => 'akismet',
			'language' => 'de_DE',
			'version'  => '5.0.1',
		);
		$this->deferred[ wp_get_translation_update_id( $held ) ] = array(
			'type'     => 'plugin',
			'slug'     => 'akismet',
			'language' => 'de_DE',
			'version'  => '5.0.1',
		);

		$kept = Translations::packs_for_automatic_fallback( array( $german, $french, $held ) );

		$this->assertCount( 1, $kept );
		$this->assertSame( 'de_DE', $kept[0]->language );
		$this->assertSame( 'default', $kept[0]->slug );
	}

	/**
	 * Pending packs are read from the stored transients.
	 */
	public function test_pending_packs_are_normalized_from_transients(): void {
		MonkeyFunctions\when( 'get_site_transient' )->alias(
			static function ( $key ) {
				if ( 'update_plugins' !== $key ) {
					return false;
				}

				return (object) array(
					'translations' => array(
						array(
							'type'     => 'plugin',
							'slug'     => 'akismet',
							'language' => 'de_DE',
							'version'  => '5.0.1',
							'package'  => 'https://downloads.example.com/akismet-de_DE.zip',
						),
					),
				);
			}
		);

		$packs = Translations::pending_packs();

		$this->assertCount( 1, $packs );
		$this->assertSame( 'plugin|akismet|de_DE', Translations::pack_key( $packs[0] ) );
		$this->assertTrue( $packs[0]['has_package'] );
		$this->assertSame( $packs[0], Translations::find_pending_pack( 'plugin', 'akismet', 'de_DE', '5.0.1' ) );
		$this->assertNull( Translations::find_pending_pack( 'plugin', 'akismet', 'de_DE', '5.0.2' ) );
	}

	/**
	 * WordPress helpers used by translation packs.
	 */
	private function stub_helpers(): void {
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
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
			function ( $key, $default_value = false ) {
				if ( array_key_exists( $key, $this->site_options ) ) {
					return $this->site_options[ $key ];
				}

				return $default_value;
			}
		);
		MonkeyFunctions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit tests run without WordPress loaded.
				$encoded = json_encode( $data );
				return is_string( $encoded ) ? $encoded : false;
			}
		);
		MonkeyFunctions\when( 'wp_get_translation_update_id' )->alias(
			static function ( $update ) {
				$update = (object) $update;

				return md5(
					(string) wp_json_encode(
						array(
							'type'     => $update->type ?? '',
							'slug'     => $update->slug ?? '',
							'language' => $update->language ?? '',
							'version'  => $update->version ?? '',
						)
					)
				);
			}
		);
		MonkeyFunctions\when( 'wp_is_translation_update_deferred' )->alias(
			function ( $update ) {
				return isset( $this->deferred[ wp_get_translation_update_id( $update ) ] );
			}
		);
		MonkeyFunctions\when( 'wp_get_deferred_translation_updates' )->alias(
			function () {
				return $this->deferred;
			}
		);
		MonkeyFunctions\when( 'wp_set_deferred_translation_updates' )->alias(
			function ( $updates ) {
				$this->deferred = array();
				foreach ( (array) $updates as $update ) {
					$update = (array) $update;
					$this->deferred[ wp_get_translation_update_id( $update ) ] = array(
						'type'     => $update['type'] ?? '',
						'slug'     => $update['slug'] ?? '',
						'language' => $update['language'] ?? '',
						'version'  => $update['version'] ?? '',
					);
				}
			}
		);
	}
}
