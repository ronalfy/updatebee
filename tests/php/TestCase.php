<?php
/**
 * Base test case.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey;
use Brain\Monkey\Functions as MonkeyFunctions;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use UpdateBee\Updates\Halt;

/**
 * Shared PHPUnit test case with Brain\Monkey.
 */
abstract class TestCase extends PHPUnitTestCase {

	/**
	 * Set up Brain\Monkey.
	 */
	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		MonkeyFunctions\when( 'wp_remote_retrieve_response_code' )->alias(
			static function ( $response ) {
				return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : '';
			}
		);
		MonkeyFunctions\when( 'maybe_serialize' )->alias(
			static function ( $value ) {
				// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Mirrors WordPress serialization.
				return is_array( $value ) || is_object( $value ) ? serialize( $value ) : $value;
			}
		);
		// Patchwork keeps a function defined once any test stubs it, so later tests need a default.
		MonkeyFunctions\when( 'get_theme_root' )->justReturn( defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR . '/themes' : '' );
		MonkeyFunctions\when( 'wp_get_theme' )->justReturn( null );
		MonkeyFunctions\when( 'wp_json_encode' )->alias(
			static function ( $data, $flags = 0, $depth = 512 ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Unit tests run without WordPress loaded.
				$encoded = json_encode( $data, (int) $flags, (int) $depth );
				return is_string( $encoded ) ? $encoded : false;
			}
		);
		// Patchwork keeps a function defined once any test stubs it, so later tests need a default.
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
		MonkeyFunctions\when( 'wp_is_translation_update_deferred' )->justReturn( false );
		MonkeyFunctions\when( 'wp_get_deferred_translation_updates' )->justReturn( array() );
		MonkeyFunctions\when( 'wp_set_deferred_translation_updates' )->justReturn( null );
		MonkeyFunctions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				return is_scalar( $value ) ? trim( (string) $value ) : '';
			}
		);
		MonkeyFunctions\when( 'get_current_user_id' )->justReturn( 1 );
		MonkeyFunctions\when( 'wp_http_validate_url' )->alias(
			static function ( $url ) {
				if ( ! is_string( $url ) ) {
					return false;
				}

				if ( str_starts_with( $url, 'https://' ) || str_starts_with( $url, 'http://' ) ) {
					return $url;
				}

				return false;
			}
		);
	}

	/**
	 * Tear down Brain\Monkey.
	 */
	protected function tearDown(): void {
		Halt::flush_cache();
		Monkey\tearDown();
		parent::tearDown();
	}
}
