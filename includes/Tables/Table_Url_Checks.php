<?php
/**
 * URL check list for before/after update fetches.
 *
 * @package updatebee
 */

namespace UpdateBee\Tables;

use UpdateBee\Functions;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * Network-wide list of URLs to check around an update.
 *
 * Rows are not expired with log retention. They are removed when plugin data is cleared.
 */
class Table_Url_Checks extends Tables {

	/**
	 * Instance of the table.
	 *
	 * @var Table_Url_Checks|null
	 */
	private static $instance;

	/**
	 * Table name.
	 *
	 * @var string
	 */
	protected static $table_name = 'updatebee_url_checks';

	/**
	 * Table version.
	 *
	 * @var string
	 */
	protected static $table_version = '1.0.0';

	/**
	 * Maximum rows the Settings screen can store.
	 *
	 * @var int
	 */
	public const MAX_ROWS = 25;

	/**
	 * Maximum label length.
	 *
	 * @var int
	 */
	public const MAX_LABEL_LENGTH = 255;

	/**
	 * Maximum required-phrase length.
	 *
	 * @var int
	 */
	public const MAX_PHRASE_LENGTH = 500;

	/**
	 * Maximum CSS selector length.
	 *
	 * @var int
	 */
	public const MAX_SELECTOR_LENGTH = 500;

	/**
	 * Table columns and their schema.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	protected static $columns = array(
		'id'                  => array(
			'name'           => 'id',
			'schema'         => 'BIGINT(20) NOT NULL AUTO_INCREMENT',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'primary_key'    => true,
			'mapped_column'  => null,
		),
		'url'                 => array(
			'name'           => 'url',
			'schema'         => 'TEXT NOT NULL',
			'sanitize'       => 'esc_url_raw',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'enabled'             => array(
			'name'           => 'enabled',
			'schema'         => 'TINYINT(1) NOT NULL DEFAULT 1',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'label'               => array(
			'name'           => 'label',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'required_phrase'     => array(
			'name'           => 'required_phrase',
			'schema'         => 'TEXT NOT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'css_selector'        => array(
			'name'           => 'css_selector',
			'schema'         => 'TEXT NOT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'status_code'         => array(
			'name'           => 'status_code',
			'schema'         => 'SMALLINT UNSIGNED NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'exact_body'          => array(
			'name'           => 'exact_body',
			'schema'         => 'TINYINT(1) NOT NULL DEFAULT 0',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'exact_selected_text' => array(
			'name'           => 'exact_selected_text',
			'schema'         => 'TINYINT(1) NOT NULL DEFAULT 0',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'created_at'          => array(
			'name'           => 'created_at',
			'schema'         => 'DATETIME NOT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'updated_at'          => array(
			'name'           => 'updated_at',
			'schema'         => 'DATETIME NOT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
	);

	/**
	 * Returns an instance of this class.
	 *
	 * @return Table_Url_Checks
	 */
	public static function get_instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Initialize the table.
	 */
	public function init(): void {
		add_action(
			'updatebee_drop_table_url_checks',
			static function (): void {
				self::drop_table();
			}
		);

		self::create_table();
	}

	/**
	 * Stored URL checks, oldest first.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_checks(): array {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return array();
		}

		$table_name = \esc_sql( static::get_table_name() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; name escaped with esc_sql.
		$results = $wpdb->get_results( "SELECT * FROM `{$table_name}` ORDER BY `id` ASC", ARRAY_A );

		if ( empty( $results ) || is_wp_error( $results ) || ! is_array( $results ) ) {
			return array();
		}

		$rows = array();
		foreach ( $results as $row ) {
			if ( is_array( $row ) ) {
				$rows[] = self::normalize_row( $row );
			}
		}

		return $rows;
	}

	/**
	 * Enabled checks, oldest first.
	 *
	 * A database double without this query returns nothing, so a log write does not fetch.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function enabled_checks(): array {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! isset( $wpdb->base_prefix ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}

		$table_name = \esc_sql( static::get_table_name() );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; name escaped with esc_sql. The predicate is a literal.
		$results = $wpdb->get_results( "SELECT * FROM `{$table_name}` WHERE `enabled` = 1 ORDER BY `id` ASC", ARRAY_A );
		if ( ! is_array( $results ) ) {
			return array();
		}

		$rows = array();
		foreach ( $results as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$normalized = self::normalize_row( $row );
			if ( ! $normalized['enabled'] || '' === $normalized['url'] ) {
				continue;
			}

			$rows[] = $normalized;
		}

		return $rows;
	}

	/**
	 * One stored URL check.
	 *
	 * @param int $id Row id.
	 * @return array<string, mixed>|null
	 */
	public static function find( int $id ): ?array {
		global $wpdb;

		$id = absint( $id );
		if ( $id < 1 || ! is_object( $wpdb ) ) {
			return null;
		}

		$table_name = \esc_sql( static::get_table_name() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table; name escaped with esc_sql.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT * FROM `{$table_name}` WHERE `id` = %d LIMIT 1",
				$id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $row ) ) {
			return null;
		}

		return self::normalize_row( $row );
	}

	/**
	 * Insert a check from a URL. Optional fields stay empty and the row starts enabled.
	 *
	 * @param string $url Absolute http or https URL.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function insert( string $url ) {
		$clean_url = self::sanitize_url( $url );
		if ( is_wp_error( $clean_url ) ) {
			return $clean_url;
		}

		return self::with_list_lock(
			static function () use ( $clean_url ) {
				global $wpdb;

				if ( self::get_count() >= self::MAX_ROWS ) {
					return new \WP_Error(
						'url_check_limit',
						sprintf(
							/* translators: %d: maximum number of URL checks. */
							__( 'URL checks are limited to %d.', 'updatebee' ),
							self::MAX_ROWS
						)
					);
				}

				if ( self::url_id( $clean_url, 0 ) > 0 ) {
					return new \WP_Error(
						'url_check_duplicate',
						__( 'That URL is already in the list.', 'updatebee' )
					);
				}

				if ( ! is_object( $wpdb ) ) {
					return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
				}

				$now  = current_time( 'mysql' );
				$data = array(
					'url'                 => $clean_url,
					'enabled'             => 1,
					'label'               => '',
					'required_phrase'     => '',
					'css_selector'        => '',
					'status_code'         => null,
					'exact_body'          => 0,
					'exact_selected_text' => 0,
					'created_at'          => $now,
					'updated_at'          => $now,
				);

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; writes are not cached.
				$inserted = $wpdb->insert(
					static::get_table_name(),
					$data,
					array( '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s', '%s' )
				);

				if ( false === $inserted ) {
					return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
				}

				$data['id'] = isset( $wpdb->insert_id ) ? absint( $wpdb->insert_id ) : 0;

				return self::normalize_row( $data );
			}
		);
	}

	/**
	 * Replace the URL on one row.
	 *
	 * @param int    $id  Row id.
	 * @param string $url Absolute http or https URL.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_url( int $id, string $url ) {
		return self::with_list_lock(
			static function () use ( $id, $url ) {
				global $wpdb;

				$existing = self::find( $id );
				if ( null === $existing ) {
					return new \WP_Error( 'url_check_not_found', __( 'URL check could not be found.', 'updatebee' ) );
				}

				$clean_url = self::sanitize_url( $url );
				if ( is_wp_error( $clean_url ) ) {
					return $clean_url;
				}

				if ( $clean_url === $existing['url'] ) {
					return $existing;
				}

				if ( self::url_id( $clean_url, (int) $existing['id'] ) > 0 ) {
					return new \WP_Error(
						'url_check_duplicate',
						__( 'That URL is already in the list.', 'updatebee' )
					);
				}

				if ( ! is_object( $wpdb ) ) {
					return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
				}

				$now = current_time( 'mysql' );
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; writes are not cached.
				$updated = $wpdb->update(
					static::get_table_name(),
					array(
						'url'        => $clean_url,
						'updated_at' => $now,
					),
					array( 'id' => (int) $existing['id'] ),
					array( '%s', '%s' ),
					array( '%d' )
				);

				if ( false === $updated ) {
					return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
				}

				$existing['url']        = $clean_url;
				$existing['updated_at'] = $now;

				return $existing;
			}
		);
	}

	/**
	 * Save the drawer fields for one row, including the URL when it is posted.
	 *
	 * Empty optional fields stay empty. An empty status code stays null. A missing URL leaves the stored URL unchanged.
	 *
	 * @param int                  $id       Row id.
	 * @param array<string, mixed> $settings Gear fields.
	 * @return array<string, mixed>|\WP_Error
	 */
	public static function update_settings( int $id, array $settings ) {
		return self::with_list_lock(
			static function () use ( $id, $settings ) {
				return self::update_settings_locked( $id, $settings );
			}
		);
	}

	/**
	 * Save drawer fields while the list lock is held.
	 *
	 * @param int                  $id       Row id.
	 * @param array<string, mixed> $settings Gear fields.
	 * @return array<string, mixed>|\WP_Error
	 */
	private static function update_settings_locked( int $id, array $settings ) {
		$existing = self::find( $id );
		if ( null === $existing ) {
			return new \WP_Error( 'url_check_not_found', __( 'URL check could not be found.', 'updatebee' ) );
		}

		if ( array_key_exists( 'url', $settings ) ) {
			$clean_url = self::sanitize_url( $settings['url'] );
			if ( is_wp_error( $clean_url ) ) {
				return $clean_url;
			}

			if ( $clean_url !== $existing['url'] && self::url_id( $clean_url, (int) $existing['id'] ) > 0 ) {
				return new \WP_Error(
					'url_check_duplicate',
					__( 'That URL is already in the list.', 'updatebee' )
				);
			}

			$existing['url'] = $clean_url;
		}

		$label = array_key_exists( 'label', $settings )
			? self::sanitize_limited_text( $settings['label'], self::MAX_LABEL_LENGTH )
			: (string) $existing['label'];
		if ( is_wp_error( $label ) ) {
			return new \WP_Error(
				'url_check_label',
				sprintf(
					/* translators: %d: maximum characters. */
					__( 'Label must be %d characters or fewer.', 'updatebee' ),
					self::MAX_LABEL_LENGTH
				)
			);
		}

		$phrase = array_key_exists( 'required_phrase', $settings )
			? self::sanitize_phrase( $settings['required_phrase'] )
			: (string) $existing['required_phrase'];
		if ( is_wp_error( $phrase ) ) {
			return $phrase;
		}

		$selector = array_key_exists( 'css_selector', $settings )
			? self::sanitize_selector( $settings['css_selector'] )
			: (string) $existing['css_selector'];
		if ( is_wp_error( $selector ) ) {
			return $selector;
		}

		$status = array_key_exists( 'status_code', $settings )
			? self::sanitize_status_code( $settings['status_code'] )
			: $existing['status_code'];
		if ( is_wp_error( $status ) ) {
			return $status;
		}

		$existing['label']               = $label;
		$existing['required_phrase']     = $phrase;
		$existing['css_selector']        = $selector;
		$existing['status_code']         = $status;
		$existing['enabled']             = array_key_exists( 'enabled', $settings )
			? Functions::sanitize_rest_boolean( $settings['enabled'] )
			: (bool) $existing['enabled'];
		$existing['exact_body']          = array_key_exists( 'exact_body', $settings )
			? Functions::sanitize_rest_boolean( $settings['exact_body'] )
			: (bool) $existing['exact_body'];
		$existing['exact_selected_text'] = array_key_exists( 'exact_selected_text', $settings )
			? Functions::sanitize_rest_boolean( $settings['exact_selected_text'] )
			: (bool) $existing['exact_selected_text'];
		$existing['updated_at']          = current_time( 'mysql' );

		$saved = self::write_row( $existing );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		return $existing;
	}

	/**
	 * Delete one URL check.
	 *
	 * @param int $id Row id.
	 * @return bool True when a row was deleted.
	 */
	public static function delete_check( int $id ): bool {
		$deleted = self::with_list_lock(
			static function () use ( $id ) {
				global $wpdb;

				$existing = self::find( $id );
				if ( null === $existing || ! is_object( $wpdb ) ) {
					return false;
				}

				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; writes are not cached.
				$removed = $wpdb->delete(
					static::get_table_name(),
					array( 'id' => (int) $existing['id'] ),
					array( '%d' )
				);

				return false !== $removed && $removed > 0;
			}
		);

		return true === $deleted;
	}

	/**
	 * Keep an absolute http or https URL that wp_safe_remote_get() can request.
	 *
	 * A public address is allowed. A local address is allowed only when it belongs to this site.
	 *
	 * @param mixed $value Raw URL.
	 * @return string|\WP_Error
	 */
	public static function sanitize_url( $value ) {
		$url = is_string( $value ) ? trim( $value ) : '';
		if ( '' === $url || ! self::is_absolute_http_url( $url ) ) {
			return new \WP_Error( 'url_check_invalid_url', __( 'Enter an absolute http or https URL.', 'updatebee' ) );
		}

		$valid = wp_http_validate_url( $url );
		if ( ! is_string( $valid ) || '' === $valid ) {
			return new \WP_Error(
				'url_check_invalid_url',
				__( 'That URL is invalid. It must be a URL for this site, not another site.', 'updatebee' )
			);
		}

		return $valid;
	}

	/**
	 * Whether a URL is absolute http or https and has a host.
	 *
	 * @param string $url Trimmed URL.
	 * @return bool
	 */
	private static function is_absolute_http_url( string $url ): bool {
		$parsed = wp_parse_url( $url );
		if ( ! is_array( $parsed ) || empty( $parsed['host'] ) || empty( $parsed['scheme'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) $parsed['scheme'] );

		return 'http' === $scheme || 'https' === $scheme;
	}

	/**
	 * Keep an explicit HTTP status, or null when the field is empty.
	 *
	 * Empty is not turned into 200. Any 2xx stays the default health range until a code is saved.
	 *
	 * @param mixed $value Raw status.
	 * @return int|null|\WP_Error
	 */
	public static function sanitize_status_code( $value ) {
		if ( null === $value || false === $value ) {
			return null;
		}

		if ( is_string( $value ) ) {
			$value = trim( $value );
			if ( '' === $value ) {
				return null;
			}

			if ( ! preg_match( '/^\d{3}$/', $value ) ) {
				return self::invalid_status_error();
			}

			$value = (int) $value;
		}

		if ( ! is_int( $value ) ) {
			return self::invalid_status_error();
		}

		if ( $value < 100 || $value > 599 ) {
			return self::invalid_status_error();
		}

		return $value;
	}

	/**
	 * Error for a status code outside 100-599.
	 *
	 * @return \WP_Error
	 */
	private static function invalid_status_error(): \WP_Error {
		return new \WP_Error(
			'url_check_status',
			__( 'Enter an HTTP status from 100 to 599, or leave it empty.', 'updatebee' )
		);
	}

	/**
	 * Trim text and reject values over the character limit. Empty stays empty.
	 *
	 * @param mixed $value Raw text.
	 * @param int   $limit Maximum characters.
	 * @return string|\WP_Error
	 */
	private static function sanitize_limited_text( $value, int $limit ) {
		$text = is_scalar( $value ) ? sanitize_text_field( (string) $value ) : '';
		if ( self::text_length( $text ) > $limit ) {
			return new \WP_Error( 'url_check_too_long', __( 'That value is too long.', 'updatebee' ) );
		}

		return $text;
	}

	/**
	 * Keep a required phrase, including literal characters such as %20.
	 *
	 * Encoding and length are checked. Characters are not removed. The checks
	 * table escapes the stored phrase when it renders it.
	 *
	 * @param mixed $value Raw phrase.
	 * @return string|\WP_Error
	 */
	private static function sanitize_phrase( $value ) {
		$text = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $text ) {
			return '';
		}

		if ( ! preg_match( '//u', $text ) ) {
			return new \WP_Error(
				'url_check_phrase',
				__( 'Enter a valid phrase.', 'updatebee' )
			);
		}

		if ( preg_match( '/[[:cntrl:]]/', $text ) || str_contains( $text, '<' ) ) {
			return new \WP_Error(
				'url_check_phrase',
				__( 'Enter a phrase without HTML or control characters.', 'updatebee' )
			);
		}

		if ( self::text_length( $text ) > self::MAX_PHRASE_LENGTH ) {
			return new \WP_Error(
				'url_check_phrase',
				sprintf(
					/* translators: %d: maximum characters. */
					__( 'Required phrase must be %d characters or fewer.', 'updatebee' ),
					self::MAX_PHRASE_LENGTH
				)
			);
		}

		return $text;
	}

	/**
	 * Keep a CSS selector, including percent-encoded characters.
	 *
	 * @param mixed $value Raw selector.
	 * @return string|\WP_Error
	 */
	private static function sanitize_selector( $value ) {
		$text = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( '' === $text ) {
			return '';
		}

		if ( ! preg_match( '//u', $text ) ) {
			return new \WP_Error(
				'url_check_selector',
				__( 'Enter a valid CSS selector.', 'updatebee' )
			);
		}

		if ( preg_match( '/[[:cntrl:]]/', $text ) || str_contains( $text, '<' ) ) {
			return new \WP_Error(
				'url_check_selector',
				__( 'Enter a CSS selector without HTML or control characters.', 'updatebee' )
			);
		}

		if ( self::text_length( $text ) > self::MAX_SELECTOR_LENGTH ) {
			return new \WP_Error(
				'url_check_selector',
				sprintf(
					/* translators: %d: maximum characters. */
					__( 'CSS selector must be %d characters or fewer.', 'updatebee' ),
					self::MAX_SELECTOR_LENGTH
				)
			);
		}

		return $text;
	}

	/**
	 * Count UTF-8 characters, without requiring the mbstring extension.
	 *
	 * @param string $text Text to measure.
	 * @return int
	 */
	private static function text_length( string $text ): int {
		if ( function_exists( 'mb_strlen' ) ) {
			return mb_strlen( $text, 'UTF-8' );
		}

		$count = preg_match_all( '/./u', $text, $characters );
		unset( $characters );

		if ( false === $count ) {
			return strlen( $text );
		}

		return $count;
	}

	/**
	 * Run a list change while duplicate checks cannot race another write.
	 *
	 * @param callable $callback Locked work. Returns a row or a WP_Error.
	 * @return mixed
	 */
	private static function with_list_lock( callable $callback ) {
		$locked = self::acquire_list_lock();
		if ( is_wp_error( $locked ) ) {
			return $locked;
		}

		try {
			return $callback();
		} finally {
			self::release_list_lock();
		}
	}

	/**
	 * Hold the list lock until the matching release.
	 *
	 * @return true|\WP_Error
	 */
	private static function acquire_list_lock() {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock is not a cached read.
		$locked = $wpdb->get_var(
			$wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', 'updatebee_url_checks', 5 )
		);
		if ( '1' !== (string) $locked ) {
			return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
		}

		return true;
	}

	/**
	 * Release the list lock acquired for a write.
	 */
	private static function release_list_lock(): void {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Named lock is not a cached read.
		$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', 'updatebee_url_checks' ) );
	}

	/**
	 * Id of another row that already stores this URL.
	 *
	 * @param string $url        Sanitized URL.
	 * @param int    $exclude_id Row to ignore, or 0.
	 * @return int
	 */
	private static function url_id( string $url, int $exclude_id ): int {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return 0;
		}

		$table_name = \esc_sql( static::get_table_name() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table; name escaped with esc_sql.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT `id` FROM `{$table_name}` WHERE BINARY `url` = %s AND `id` != %d LIMIT 1",
				$url,
				$exclude_id
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return absint( $found );
	}

	/**
	 * Persist a normalized row.
	 *
	 * @param array<string, mixed> $row Normalized row.
	 * @return true|\WP_Error
	 */
	private static function write_row( array $row ) {
		global $wpdb;

		if ( ! is_object( $wpdb ) ) {
			return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; writes are not cached.
		$updated = $wpdb->update(
			static::get_table_name(),
			array(
				'url'                 => (string) $row['url'],
				'enabled'             => ! empty( $row['enabled'] ) ? 1 : 0,
				'label'               => (string) $row['label'],
				'required_phrase'     => (string) $row['required_phrase'],
				'css_selector'        => (string) $row['css_selector'],
				'status_code'         => $row['status_code'],
				'exact_body'          => ! empty( $row['exact_body'] ) ? 1 : 0,
				'exact_selected_text' => ! empty( $row['exact_selected_text'] ) ? 1 : 0,
				'updated_at'          => (string) $row['updated_at'],
			),
			array( 'id' => (int) $row['id'] ),
			array( '%s', '%d', '%s', '%s', '%s', '%d', '%d', '%d', '%s' ),
			array( '%d' )
		);

		if ( false === $updated ) {
			return new \WP_Error( 'url_check_save_failed', __( 'URL check could not be saved.', 'updatebee' ) );
		}

		return true;
	}

	/**
	 * Cast a database row to the values the editor reads.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function normalize_row( array $row ): array {
		$status = $row['status_code'] ?? null;
		if ( null === $status || '' === $status ) {
			$status = null;
		} else {
			$status = (int) $status;
		}

		return array(
			'id'                  => absint( $row['id'] ?? 0 ),
			'url'                 => isset( $row['url'] ) ? (string) $row['url'] : '',
			'enabled'             => self::is_flag_on( $row['enabled'] ?? 0 ),
			'label'               => isset( $row['label'] ) ? (string) $row['label'] : '',
			'required_phrase'     => isset( $row['required_phrase'] ) ? (string) $row['required_phrase'] : '',
			'css_selector'        => isset( $row['css_selector'] ) ? (string) $row['css_selector'] : '',
			'status_code'         => $status,
			'exact_body'          => self::is_flag_on( $row['exact_body'] ?? 0 ),
			'exact_selected_text' => self::is_flag_on( $row['exact_selected_text'] ?? 0 ),
			'created_at'          => isset( $row['created_at'] ) ? (string) $row['created_at'] : '',
			'updated_at'          => isset( $row['updated_at'] ) ? (string) $row['updated_at'] : '',
		);
	}

	/**
	 * Whether a stored flag is on.
	 *
	 * String "0" stays off. empty( '0' ) is true in PHP, so a loose empty() check is not used.
	 *
	 * @param mixed $value Stored flag.
	 * @return bool
	 */
	private static function is_flag_on( $value ): bool {
		return true === $value || 1 === $value || '1' === $value;
	}
}
