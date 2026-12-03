<?php
/**
 * Tests for the URL check list table.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Tables\Table_Url_Checks;

/**
 * Table_Url_Checks test case.
 */
class TableUrlChecksTest extends TestCase {

	/**
	 * Stub WordPress helpers used while saving rows.
	 */
	protected function setUp(): void {
		parent::setUp();

		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'sanitize_text_field' )->alias(
			static function ( $value ) {
				return is_scalar( $value ) ? trim( (string) $value ) : '';
			}
		);
		MonkeyFunctions\when( 'current_time' )->justReturn( '2026-12-02 19:00:00' );
		MonkeyFunctions\when( 'wp_parse_url' )->alias( 'parse_url' );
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
	 * The schema keeps an empty status override null and caps the list in code.
	 */
	public function test_schema_leaves_status_override_nullable(): void {
		$this->set_wpdb( $this->create_wpdb() );

		$method = new \ReflectionMethod( Table_Url_Checks::class, 'get_table_schema' );
		$schema = $method->invoke( null );

		$this->assertSame( '1.0.0', Table_Url_Checks::get_table_version() );
		$this->assertSame( 25, Table_Url_Checks::MAX_ROWS );
		$this->assertIsString( $schema );
		$this->assertStringContainsString( 'wp_updatebee_url_checks', $schema );
		$this->assertStringContainsString( 'status_code SMALLINT UNSIGNED NULL', $schema );
		$this->assertStringContainsString( 'enabled TINYINT(1) NOT NULL DEFAULT 1', $schema );
		$this->assertStringContainsString( 'exact_body TINYINT(1) NOT NULL DEFAULT 0', $schema );
		$this->assertStringNotContainsString( 'DEFAULT 200', $schema );
		$this->assertStringNotContainsString( 'UNIQUE', $schema );
	}

	/**
	 * A new row stores the URL only. Optional fields stay empty and the row starts enabled.
	 */
	public function test_insert_stores_url_with_empty_optional_fields(): void {
		$wpdb = $this->create_wpdb();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::insert( ' https://example.com/health ' );

		$this->assertIsArray( $saved );
		$this->assertSame( 'https://example.com/health', $saved['url'] );
		$this->assertTrue( $saved['enabled'] );
		$this->assertSame( '', $saved['label'] );
		$this->assertSame( '', $saved['required_phrase'] );
		$this->assertSame( '', $saved['css_selector'] );
		$this->assertNull( $saved['status_code'] );
		$this->assertFalse( $saved['exact_body'] );
		$this->assertFalse( $saved['exact_selected_text'] );
		$this->assertIsArray( $wpdb->inserted );
		$this->assertNull( $wpdb->inserted['status_code'] );
		$this->assertSame( 1, $wpdb->inserted['enabled'] );
		$this->assertSame( 0, $wpdb->inserted['exact_body'] );
		$this->assertSame( 0, $wpdb->inserted['exact_selected_text'] );
	}

	/**
	 * The 26th URL is rejected before an insert.
	 */
	public function test_insert_rejects_the_row_past_the_limit(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->count = 25;
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::insert( 'https://example.com/one-more' );

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_limit', $saved->get_error_code() );
		$this->assertNull( $wpdb->inserted );
	}

	/**
	 * A second row with the same absolute URL is rejected.
	 */
	public function test_insert_rejects_a_duplicate_url(): void {
		$wpdb               = $this->create_wpdb();
		$wpdb->duplicate_id = '4';
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::insert( 'https://example.com/health' );

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_duplicate', $saved->get_error_code() );
		$this->assertNull( $wpdb->inserted );
	}

	/**
	 * A URL wp_safe_remote_get() would refuse is rejected.
	 */
	public function test_insert_rejects_an_invalid_url(): void {
		$wpdb = $this->create_wpdb();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::insert( '/health' );

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_invalid_url', $saved->get_error_code() );
		$this->assertSame( 'Enter an absolute http or https URL.', $saved->get_error_message() );
		$this->assertNull( $wpdb->inserted );
	}

	/**
	 * A local address on another host is rejected with the site-address message.
	 */
	public function test_insert_rejects_a_local_url_on_another_host(): void {
		MonkeyFunctions\when( 'wp_http_validate_url' )->justReturn( false );
		$wpdb = $this->create_wpdb();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::insert( 'https://mediaron.local/check/' );

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_invalid_url', $saved->get_error_code() );
		$this->assertSame(
			'That URL is invalid. It must be a URL for this site, not another site.',
			$saved->get_error_message()
		);
		$this->assertNull( $wpdb->inserted );
	}

	/**
	 * Clearing the gear fields stores empty strings and a null status, not 200.
	 */
	public function test_update_settings_keeps_empty_optional_fields_empty(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_settings(
			7,
			array(
				'label'               => '   ',
				'enabled'             => false,
				'required_phrase'     => '',
				'css_selector'        => '',
				'status_code'         => '',
				'exact_body'          => false,
				'exact_selected_text' => false,
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( '', $saved['label'] );
		$this->assertSame( '', $saved['required_phrase'] );
		$this->assertSame( '', $saved['css_selector'] );
		$this->assertNull( $saved['status_code'] );
		$this->assertFalse( $saved['enabled'] );
		$this->assertFalse( $saved['exact_body'] );
		$this->assertFalse( $saved['exact_selected_text'] );
		$this->assertIsArray( $wpdb->updated );
		$this->assertSame( '', $wpdb->updated['label'] );
		$this->assertNull( $wpdb->updated['status_code'] );
		$this->assertSame( 0, $wpdb->updated['exact_body'] );
	}

	/**
	 * An explicit status is stored, including a code other than 200.
	 */
	public function test_update_settings_stores_an_explicit_status_code(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_settings(
			7,
			array(
				'status_code' => '204',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 204, $saved['status_code'] );
		$this->assertIsArray( $wpdb->updated );
		$this->assertSame( 204, $wpdb->updated['status_code'] );
	}

	/**
	 * A status outside 100-599 is rejected and the row is not written.
	 */
	public function test_update_settings_rejects_an_invalid_status_code(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_settings(
			7,
			array(
				'status_code' => '99',
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_status', $saved->get_error_code() );
		$this->assertNull( $wpdb->updated );
	}

	/**
	 * Changing the URL to one already stored on another row is rejected.
	 */
	public function test_update_url_rejects_a_duplicate(): void {
		$wpdb               = $this->create_wpdb();
		$wpdb->by_id        = $this->existing_row();
		$wpdb->duplicate_id = '9';
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_url( 7, 'https://example.com/other' );

		$this->assertInstanceOf( \WP_Error::class, $saved );
		$this->assertSame( 'url_check_duplicate', $saved->get_error_code() );
		$this->assertNull( $wpdb->updated );
	}

	/**
	 * A URL-only save writes the URL and timestamp, not the other columns.
	 */
	public function test_update_url_writes_only_the_url_and_timestamp(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_url( 7, 'https://example.com/recipes' );

		$this->assertIsArray( $saved );
		$this->assertSame( 'https://example.com/recipes', $saved['url'] );
		$this->assertSame( 'Health', $saved['label'] );
		$this->assertIsArray( $wpdb->updated );
		$this->assertSame(
			array( 'url', 'updated_at' ),
			array_keys( $wpdb->updated )
		);
		$this->assertSame( 'https://example.com/recipes', $wpdb->updated['url'] );
		$this->assertSame( '2026-12-02 19:00:00', $wpdb->updated['updated_at'] );
	}

	/**
	 * A percent-encoded phrase is stored as entered.
	 */
	public function test_update_settings_keeps_percent_encoding_in_a_phrase(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_settings(
			7,
			array(
				'required_phrase' => 'hello%20world',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'hello%20world', $saved['required_phrase'] );
		$this->assertSame( 'hello%20world', $wpdb->updated['required_phrase'] );
	}

	/**
	 * A case variant is not an exact duplicate. The lookup compares the URL bytes.
	 */
	public function test_case_variant_url_is_allowed(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_settings(
			7,
			array(
				'url' => 'https://example.com/Health',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'https://example.com/Health', $saved['url'] );
		$this->assertStringContainsString( 'BINARY', $wpdb->last_url_query );
		$this->assertStringContainsString( 'LIMIT 1', $wpdb->last_url_query );
		$this->assertStringContainsString( '`id` !=', $wpdb->last_url_query );
	}

	/**
	 * Deleting a row takes the list lock. An edit of a missing row is not found.
	 */
	public function test_delete_uses_the_list_lock_and_a_missing_edit_is_not_found(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$this->assertTrue( Table_Url_Checks::delete_check( 7 ) );
		$this->assertNotEmpty( $wpdb->queries );
		$this->assertStringContainsString( 'GET_LOCK', $wpdb->queries[0] );

		$unchanged = Table_Url_Checks::update_settings(
			7,
			array(
				'required_phrase' => 'ok',
			)
		);
		$this->assertIsArray( $unchanged );
		$this->assertSame( 'ok', $unchanged['required_phrase'] );

		$wpdb->by_id = null;
		$missing     = Table_Url_Checks::update_settings(
			7,
			array(
				'required_phrase' => 'ok',
			)
		);
		$this->assertInstanceOf( \WP_Error::class, $missing );
		$this->assertSame( 'url_check_not_found', $missing->get_error_code() );
	}

	/**
	 * A percent-encoded selector is stored as entered.
	 */
	public function test_update_settings_keeps_percent_encoding_in_a_selector(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_settings(
			7,
			array(
				'css_selector' => 'a[href*="%2Fcheck"]',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'a[href*="%2Fcheck"]', $saved['css_selector'] );
		$this->assertSame( 'a[href*="%2Fcheck"]', $wpdb->updated['css_selector'] );
	}

	/**
	 * A label over the character limit is rejected even when its byte length is larger.
	 */
	public function test_update_settings_counts_label_characters_not_bytes(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$within_limit = str_repeat( 'é', Table_Url_Checks::MAX_LABEL_LENGTH );
		$saved        = Table_Url_Checks::update_settings(
			7,
			array(
				'label' => $within_limit,
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( $within_limit, $saved['label'] );

		$too_long = str_repeat( 'é', Table_Url_Checks::MAX_LABEL_LENGTH + 1 );
		$rejected = Table_Url_Checks::update_settings(
			7,
			array(
				'label' => $too_long,
			)
		);

		$this->assertInstanceOf( \WP_Error::class, $rejected );
		$this->assertSame( 'url_check_label', $rejected->get_error_code() );
	}

	/**
	 * The drawer can replace the URL on the same row.
	 */
	public function test_update_settings_can_change_the_url(): void {
		$wpdb        = $this->create_wpdb();
		$wpdb->by_id = $this->existing_row();
		$this->set_wpdb( $wpdb );

		$saved = Table_Url_Checks::update_settings(
			7,
			array(
				'url' => 'https://example.com/recipes',
			)
		);

		$this->assertIsArray( $saved );
		$this->assertSame( 'https://example.com/recipes', $saved['url'] );
		$this->assertIsArray( $wpdb->updated );
		$this->assertSame( 'https://example.com/recipes', $wpdb->updated['url'] );
	}

	/**
	 * Reads cast stored flags and leave a null status null.
	 */
	public function test_get_checks_normalizes_stored_rows(): void {
		$wpdb                            = $this->create_wpdb();
		$wpdb->results                   = array( $this->existing_row() );
		$wpdb->results[0]['status_code'] = null;
		$wpdb->results[0]['exact_body']  = '0';
		$this->set_wpdb( $wpdb );

		$checks = Table_Url_Checks::get_checks();

		$this->assertCount( 1, $checks );
		$this->assertSame( 7, $checks[0]['id'] );
		$this->assertTrue( $checks[0]['enabled'] );
		$this->assertNull( $checks[0]['status_code'] );
		$this->assertFalse( $checks[0]['exact_body'] );
		$this->assertTrue( $checks[0]['exact_selected_text'] );
	}

	/**
	 * A stored row used as the current record.
	 *
	 * @return array<string, mixed>
	 */
	private function existing_row(): array {
		return array(
			'id'                  => '7',
			'url'                 => 'https://example.com/health',
			'enabled'             => '1',
			'label'               => 'Health',
			'required_phrase'     => 'ok',
			'css_selector'        => '.status',
			'status_code'         => '500',
			'exact_body'          => '1',
			'exact_selected_text' => '1',
			'created_at'          => '2026-01-01 00:00:00',
			'updated_at'          => '2026-01-01 00:00:00',
		);
	}

	/**
	 * Assign the mock database.
	 *
	 * @param object $wpdb Mock database.
	 */
	private function set_wpdb( object $wpdb ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test mock.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * Database mock that records writes and answers reads.
	 *
	 * @return object
	 */
	private function create_wpdb(): object {
		return new class() {
			/**
			 * Network table prefix.
			 *
			 * @var string
			 */
			public $base_prefix = 'wp_';

			/**
			 * Insert id assigned to the next insert.
			 *
			 * @var int
			 */
			public $insert_id = 7;

			/**
			 * Row count returned by COUNT queries.
			 *
			 * @var int
			 */
			public $count = 0;

			/**
			 * Id returned when another row already has the URL.
			 *
			 * @var string|null
			 */
			public $duplicate_id = null;

			/**
			 * Queries seen by get_var, in order.
			 *
			 * @var array<int, string>
			 */
			public $queries = array();

			/**
			 * Latest URL lookup.
			 *
			 * @var string
			 */
			public $last_url_query = '';

			/**
			 * Row returned for an id lookup.
			 *
			 * @var array<string, mixed>|null
			 */
			public $by_id = null;

			/**
			 * Rows returned by get_results.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public $results = array();

			/**
			 * Last inserted row.
			 *
			 * @var array<string, mixed>|null
			 */
			public $inserted = null;

			/**
			 * Last updated row.
			 *
			 * @var array<string, mixed>|null
			 */
			public $updated = null;

			/**
			 * Mock charset clause.
			 *
			 * @return string
			 */
			public function get_charset_collate() {
				return 'DEFAULT CHARSET=utf8mb4';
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
			 * Mock get_var. COUNT queries return the row count. URL lookups return a duplicate id.
			 *
			 * @param string $query Query.
			 * @return string|null
			 */
			public function get_var( $query ) {
				if ( is_string( $query ) ) {
					$this->queries[] = $query;
					if ( str_contains( $query, 'BINARY' ) ) {
						$this->last_url_query = $query;
					}
				}

				if ( is_string( $query ) && str_contains( $query, 'COUNT' ) ) {
					return (string) $this->count;
				}

				if ( is_string( $query ) && ( str_contains( $query, 'GET_LOCK' ) || str_contains( $query, 'RELEASE_LOCK' ) ) ) {
					return '1';
				}

				return $this->duplicate_id;
			}

			/**
			 * Mock get_row.
			 *
			 * @param string $query Query.
			 * @return array<string, mixed>|null
			 */
			public function get_row( $query ) {
				unset( $query );

				return $this->by_id;
			}

			/**
			 * Mock get_results.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				unset( $query );

				return $this->results;
			}

			/**
			 * Record an insert.
			 *
			 * @param string               $table  Table name.
			 * @param array<string, mixed> $data   Column values.
			 * @param array<int, string>   $format Formats.
			 * @return int
			 */
			public function insert( $table, $data, $format = null ) {
				unset( $table, $format );

				$this->inserted = $data;
				return 1;
			}

			/**
			 * Record an update.
			 *
			 * @param string               $table  Table name.
			 * @param array<string, mixed> $data   Column values.
			 * @param array<string, mixed> $where  Where clause.
			 * @param array<int, string>   $format Formats.
			 * @param array<int, string>   $where_format Where formats.
			 * @return int
			 */
			public function update( $table, $data, $where, $format = null, $where_format = null ) {
				unset( $table, $where, $format, $where_format );

				$this->updated = $data;
				return 1;
			}

			/**
			 * Record a delete.
			 *
			 * @param string               $table  Table name.
			 * @param array<string, mixed> $where  Where clause.
			 * @param array<int, string>   $format Formats.
			 * @return int
			 */
			public function delete( $table, $where, $format = null ) {
				unset( $table, $where, $format );

				return 1;
			}
		};
	}
}
