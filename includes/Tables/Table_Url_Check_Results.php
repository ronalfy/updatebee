<?php
/**
 * Stored before/after results for URL checks.
 *
 * @package updatebee
 */

namespace UpdateBee\Tables;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

/**
 * One row per URL per update run.
 *
 * The row keeps a copy of the check from the moment it ran, plus the before
 * and after fetch. Response bodies are not stored. Retention follows the log window.
 */
class Table_Url_Check_Results extends Tables {

	/**
	 * Instance of the table.
	 *
	 * @var Table_Url_Check_Results|null
	 */
	private static $instance;

	/**
	 * Table name.
	 *
	 * @var string
	 */
	protected static $table_name = 'updatebee_url_check_results';

	/**
	 * Table version.
	 *
	 * @var string
	 */
	protected static $table_version = '1.1.0';

	/**
	 * Outcomes a finished pair can store.
	 *
	 * @var array<int, string>
	 */
	public const OUTCOMES = array(
		'healthy',
		'already_failing',
		'recovered',
		'regressed',
		'incomplete',
	);

	/**
	 * Table columns and their schema.
	 *
	 * @var array<string, array<string, mixed>>
	 */
	protected static $columns = array(
		'id'                      => array(
			'name'           => 'id',
			'schema'         => 'BIGINT(20) NOT NULL AUTO_INCREMENT',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'primary_key'    => true,
			'mapped_column'  => null,
		),
		'batch_id'                => array(
			'name'           => 'batch_id',
			'schema'         => 'CHAR(36) NOT NULL',
			'sanitize'       => array( Table_Logs::class, 'sanitize_batch_id' ),
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
			'index'          => true,
		),
		'check_id'                => array(
			'name'           => 'check_id',
			'schema'         => 'BIGINT(20) NOT NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'url'                     => array(
			'name'           => 'url',
			'schema'         => 'TEXT NOT NULL',
			'sanitize'       => 'esc_url_raw',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'label'                   => array(
			'name'           => 'label',
			'schema'         => "VARCHAR(255) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'required_phrase'         => array(
			'name'           => 'required_phrase',
			'schema'         => 'TEXT NOT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'css_selector'            => array(
			'name'           => 'css_selector',
			'schema'         => 'TEXT NOT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'status_code'             => array(
			'name'           => 'status_code',
			'schema'         => 'SMALLINT UNSIGNED NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'exact_body'              => array(
			'name'           => 'exact_body',
			'schema'         => 'TINYINT(1) NOT NULL DEFAULT 0',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'exact_selected_text'     => array(
			'name'           => 'exact_selected_text',
			'schema'         => 'TINYINT(1) NOT NULL DEFAULT 0',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'before_status'           => array(
			'name'           => 'before_status',
			'schema'         => 'SMALLINT UNSIGNED NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'before_final_url'        => array(
			'name'           => 'before_final_url',
			'schema'         => 'TEXT NULL',
			'sanitize'       => 'esc_url_raw',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'before_phrase_present'   => array(
			'name'           => 'before_phrase_present',
			'schema'         => 'TINYINT(1) NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'before_selector_present' => array(
			'name'           => 'before_selector_present',
			'schema'         => 'TINYINT(1) NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'before_body_hash'        => array(
			'name'           => 'before_body_hash',
			'schema'         => 'CHAR(64) NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'before_extracted_text'   => array(
			'name'           => 'before_extracted_text',
			'schema'         => 'MEDIUMTEXT NULL',
			'sanitize'       => 'sanitize_textarea_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'before_checked_at'       => array(
			'name'           => 'before_checked_at',
			'schema'         => 'DATETIME NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'before_error'            => array(
			'name'           => 'before_error',
			'schema'         => 'TEXT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'after_status'            => array(
			'name'           => 'after_status',
			'schema'         => 'SMALLINT UNSIGNED NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'after_final_url'         => array(
			'name'           => 'after_final_url',
			'schema'         => 'TEXT NULL',
			'sanitize'       => 'esc_url_raw',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'after_phrase_present'    => array(
			'name'           => 'after_phrase_present',
			'schema'         => 'TINYINT(1) NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'after_selector_present'  => array(
			'name'           => 'after_selector_present',
			'schema'         => 'TINYINT(1) NULL',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
		'after_body_hash'         => array(
			'name'           => 'after_body_hash',
			'schema'         => 'CHAR(64) NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'after_extracted_text'    => array(
			'name'           => 'after_extracted_text',
			'schema'         => 'MEDIUMTEXT NULL',
			'sanitize'       => 'sanitize_textarea_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'after_checked_at'        => array(
			'name'           => 'after_checked_at',
			'schema'         => 'DATETIME NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'after_error'             => array(
			'name'           => 'after_error',
			'schema'         => 'TEXT NULL',
			'sanitize'       => 'sanitize_text_field',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'outcome'                 => array(
			'name'           => 'outcome',
			'schema'         => "VARCHAR(20) NOT NULL DEFAULT ''",
			'sanitize'       => 'sanitize_key',
			'validate'       => 'is_string',
			'prepare_symbol' => '%s',
			'mapped_column'  => null,
		),
		'final_url_changed'       => array(
			'name'           => 'final_url_changed',
			'schema'         => 'TINYINT(1) NOT NULL DEFAULT 0',
			'sanitize'       => 'absint',
			'validate'       => 'is_int',
			'prepare_symbol' => '%d',
			'mapped_column'  => null,
		),
	);

	/**
	 * Returns an instance of this class.
	 *
	 * @return Table_Url_Check_Results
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
			'updatebee_drop_table_url_check_results',
			static function (): void {
				self::drop_table();
			}
		);

		self::create_table();
	}

	/**
	 * Result rows for one update run, oldest first.
	 *
	 * @param string $batch_id Version 4 UUID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function rows_for_batch( string $batch_id ): array {
		global $wpdb;

		$batch_id = Table_Logs::sanitize_batch_id( $batch_id );
		if ( ! is_string( $batch_id ) || ! is_object( $wpdb ) || ! isset( $wpdb->base_prefix ) ) {
			return array();
		}

		if ( ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}

		$table_name = \esc_sql( static::get_table_name() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table; name escaped with esc_sql.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM `{$table_name}` WHERE `batch_id` = %s ORDER BY `id` ASC",
				$batch_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $results ) ) {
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
	 * Compact rows for the latest-run view.
	 *
	 * The query leaves out body hashes and extracted text. Those columns can be
	 * a megabyte each, and the Upcoming screen does not show them.
	 *
	 * @param string $batch_id Version 4 UUID.
	 * @return array<int, array<string, mixed>>
	 */
	public static function summaries_for_batch( string $batch_id ): array {
		global $wpdb;

		$batch_id = Table_Logs::sanitize_batch_id( $batch_id );
		if ( ! is_string( $batch_id ) || ! is_object( $wpdb ) || ! isset( $wpdb->base_prefix ) ) {
			return array();
		}

		if ( ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			return array();
		}

		$table_name = \esc_sql( static::get_table_name() );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table; name escaped with esc_sql.
		$results = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT `url`, `label`, `required_phrase`, `css_selector`, `before_status`, `after_status`, `after_final_url`, `after_phrase_present`, `after_selector_present`, `before_error`, `after_error`, `outcome`, `final_url_changed` FROM `{$table_name}` WHERE `batch_id` = %s ORDER BY `id` ASC",
				$batch_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		if ( ! is_array( $results ) ) {
			return array();
		}

		$summaries = array();
		foreach ( $results as $row ) {
			if ( is_array( $row ) ) {
				$summaries[] = self::summary( $row );
			}
		}

		return $summaries;
	}

	/**
	 * One URL row for Upcoming, without stored page text or body hashes.
	 *
	 * @param array<string, mixed> $row Result row or the compact select.
	 * @return array<string, mixed>
	 */
	public static function summary( array $row ): array {
		$outcome = isset( $row['outcome'] ) ? (string) $row['outcome'] : '';
		if ( ! in_array( $outcome, self::OUTCOMES, true ) ) {
			$outcome = 'incomplete';
		}

		$final_url = isset( $row['after_final_url'] ) && is_string( $row['after_final_url'] ) ? $row['after_final_url'] : '';
		$error     = self::summary_error( $row );

		return array(
			'label'             => isset( $row['label'] ) ? (string) $row['label'] : '',
			'url'               => isset( $row['url'] ) ? (string) $row['url'] : '',
			'outcome'           => $outcome,
			'before_status'     => self::summary_status( $row['before_status'] ?? null ),
			'after_status'      => self::summary_status( $row['after_status'] ?? null ),
			'final_url'         => $final_url,
			'phrase'            => self::summary_presence( $row['required_phrase'] ?? '', $row['after_phrase_present'] ?? null ),
			'selector'          => self::summary_presence( $row['css_selector'] ?? '', $row['after_selector_present'] ?? null ),
			'final_url_changed' => self::is_on( $row['final_url_changed'] ?? false ),
			'error'             => $error,
		);
	}

	/**
	 * Error text for one summary.
	 *
	 * An empty follow-up error uses the baseline error. When both phases recorded
	 * an error, each one is labeled.
	 *
	 * @param array<string, mixed> $row Result row or the compact select.
	 * @return string
	 */
	private static function summary_error( array $row ): string {
		$before = isset( $row['before_error'] ) && is_string( $row['before_error'] ) ? $row['before_error'] : '';
		$after  = isset( $row['after_error'] ) && is_string( $row['after_error'] ) ? $row['after_error'] : '';
		if ( '' !== $before && '' !== $after ) {
			return sprintf(
				/* translators: 1: error recorded before the update, 2: error recorded after the update. */
				__( 'Before: %1$s After: %2$s', 'updatebee' ),
				$before,
				$after
			);
		}

		if ( '' !== $after ) {
			return $after;
		}

		return $before;
	}

	/**
	 * Delete result rows older than the log retention window.
	 *
	 * The URL list is a separate table and is not touched. A row is dated by the
	 * follow-up when that pass finished, otherwise by the baseline.
	 *
	 * @param int $days Retention window in days.
	 * @return bool True when the query succeeds.
	 */
	public static function clear_older_than( int $days ): bool {
		if ( $days < 1 ) {
			return false;
		}

		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'query' ) ) {
			return false;
		}

		$table_name = \esc_sql( static::get_table_name() );
		$cutoff     = wp_date( 'Y-m-d H:i:s', time() - ( $days * DAY_IN_SECONDS ) );
		if ( ! is_string( $cutoff ) || '' === $cutoff ) {
			return false;
		}

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- Plugin-owned table; name escaped with esc_sql.
		$result = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM `{$table_name}` WHERE COALESCE(`after_checked_at`, `before_checked_at`) < %s",
				$cutoff
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter

		return false !== $result;
	}

	/**
	 * Store the baseline snapshot for one URL.
	 *
	 * The follow-up columns stay empty. The outcome stays incomplete until that pass finishes.
	 *
	 * @param string               $batch_id Run UUID.
	 * @param array<string, mixed> $check    Enabled check at baseline time.
	 * @param array<string, mixed> $before   Baseline fetch.
	 * @return int Row id, or 0 when the row was not stored.
	 */
	public static function insert_baseline( string $batch_id, array $check, array $before ): int {
		global $wpdb;

		$batch_id = Table_Logs::sanitize_batch_id( $batch_id );
		if ( ! is_string( $batch_id ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'insert' ) ) {
			return 0;
		}

		$status = self::nullable_int( $check['status_code'] ?? null );
		$data   = array(
			'batch_id'                => $batch_id,
			'check_id'                => absint( $check['id'] ?? 0 ),
			'url'                     => isset( $check['url'] ) ? (string) $check['url'] : '',
			'label'                   => isset( $check['label'] ) ? (string) $check['label'] : '',
			'required_phrase'         => isset( $check['required_phrase'] ) ? (string) $check['required_phrase'] : '',
			'css_selector'            => isset( $check['css_selector'] ) ? (string) $check['css_selector'] : '',
			'status_code'             => $status,
			'exact_body'              => self::is_on( $check['exact_body'] ?? false ) ? 1 : 0,
			'exact_selected_text'     => self::is_on( $check['exact_selected_text'] ?? false ) ? 1 : 0,
			'before_status'           => self::nullable_int( $before['status'] ?? null ),
			'before_final_url'        => self::nullable_string( $before['final_url'] ?? null ),
			'before_phrase_present'   => self::nullable_flag( $before['phrase_present'] ?? null ),
			'before_selector_present' => self::nullable_flag( $before['selector_present'] ?? null ),
			'before_body_hash'        => self::nullable_string( $before['body_hash'] ?? null ),
			'before_extracted_text'   => self::nullable_string( $before['extracted_text'] ?? null ),
			'before_checked_at'       => self::nullable_string( $before['checked_at'] ?? null ),
			'before_error'            => self::nullable_string( $before['error'] ?? null ),
			'after_status'            => null,
			'after_final_url'         => null,
			'after_phrase_present'    => null,
			'after_selector_present'  => null,
			'after_body_hash'         => null,
			'after_extracted_text'    => null,
			'after_checked_at'        => null,
			'after_error'             => null,
			'outcome'                 => 'incomplete',
			'final_url_changed'       => 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; writes are not cached.
		$inserted = $wpdb->insert( static::get_table_name(), $data, self::formats_for( $data ) );
		if ( false === $inserted ) {
			return 0;
		}

		return isset( $wpdb->insert_id ) ? absint( $wpdb->insert_id ) : 0;
	}

	/**
	 * Store the follow-up fetch and the pair outcome.
	 *
	 * @param int                  $id                Result row id.
	 * @param array<string, mixed> $after             Follow-up fetch.
	 * @param string               $outcome           Pair outcome.
	 * @param bool                 $final_url_changed Whether the final URL changed.
	 * @return bool True when the row was updated.
	 */
	public static function save_follow_up( int $id, array $after, string $outcome, bool $final_url_changed ): bool {
		global $wpdb;

		$id = absint( $id );
		if ( $id < 1 || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'update' ) ) {
			return false;
		}

		if ( ! in_array( $outcome, self::OUTCOMES, true ) ) {
			$outcome = 'incomplete';
		}

		$data = array(
			'after_status'           => self::nullable_int( $after['status'] ?? null ),
			'after_final_url'        => self::nullable_string( $after['final_url'] ?? null ),
			'after_phrase_present'   => self::nullable_flag( $after['phrase_present'] ?? null ),
			'after_selector_present' => self::nullable_flag( $after['selector_present'] ?? null ),
			'after_body_hash'        => self::nullable_string( $after['body_hash'] ?? null ),
			'after_extracted_text'   => self::nullable_string( $after['extracted_text'] ?? null ),
			'after_checked_at'       => self::nullable_string( $after['checked_at'] ?? null ),
			'after_error'            => self::nullable_string( $after['error'] ?? null ),
			'outcome'                => $outcome,
			'final_url_changed'      => $final_url_changed ? 1 : 0,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Plugin-owned table; writes are not cached.
		$updated = $wpdb->update(
			static::get_table_name(),
			$data,
			array( 'id' => $id ),
			self::formats_for( $data ),
			array( '%d' )
		);

		return false !== $updated;
	}

	/**
	 * Placeholder list matching a write payload.
	 *
	 * Null values stay null. wpdb stores those as SQL NULL and ignores the placeholder.
	 *
	 * @param array<string, mixed> $data Column values.
	 * @return array<int, string>
	 */
	private static function formats_for( array $data ): array {
		$integer_columns = array(
			'check_id',
			'status_code',
			'exact_body',
			'exact_selected_text',
			'before_status',
			'before_phrase_present',
			'before_selector_present',
			'after_status',
			'after_phrase_present',
			'after_selector_present',
			'final_url_changed',
		);

		$formats = array();
		foreach ( array_keys( $data ) as $column ) {
			$formats[] = in_array( $column, $integer_columns, true ) ? '%d' : '%s';
		}

		return $formats;
	}

	/**
	 * Cast a database row to the values the runner compares.
	 *
	 * @param array<string, mixed> $row Raw row.
	 * @return array<string, mixed>
	 */
	private static function normalize_row( array $row ): array {
		return array(
			'id'                      => absint( $row['id'] ?? 0 ),
			'batch_id'                => isset( $row['batch_id'] ) ? (string) $row['batch_id'] : '',
			'check_id'                => absint( $row['check_id'] ?? 0 ),
			'url'                     => isset( $row['url'] ) ? (string) $row['url'] : '',
			'label'                   => isset( $row['label'] ) ? (string) $row['label'] : '',
			'required_phrase'         => isset( $row['required_phrase'] ) ? (string) $row['required_phrase'] : '',
			'css_selector'            => isset( $row['css_selector'] ) ? (string) $row['css_selector'] : '',
			'status_code'             => self::nullable_int( $row['status_code'] ?? null ),
			'exact_body'              => self::is_on( $row['exact_body'] ?? 0 ),
			'exact_selected_text'     => self::is_on( $row['exact_selected_text'] ?? 0 ),
			'before_status'           => self::nullable_int( $row['before_status'] ?? null ),
			'before_final_url'        => self::nullable_string( $row['before_final_url'] ?? null ),
			'before_phrase_present'   => self::nullable_bool( $row['before_phrase_present'] ?? null ),
			'before_selector_present' => self::nullable_bool( $row['before_selector_present'] ?? null ),
			'before_body_hash'        => self::nullable_string( $row['before_body_hash'] ?? null ),
			'before_extracted_text'   => self::nullable_string( $row['before_extracted_text'] ?? null ),
			'before_checked_at'       => self::nullable_string( $row['before_checked_at'] ?? null ),
			'before_error'            => self::nullable_string( $row['before_error'] ?? null ),
			'after_status'            => self::nullable_int( $row['after_status'] ?? null ),
			'after_final_url'         => self::nullable_string( $row['after_final_url'] ?? null ),
			'after_phrase_present'    => self::nullable_bool( $row['after_phrase_present'] ?? null ),
			'after_selector_present'  => self::nullable_bool( $row['after_selector_present'] ?? null ),
			'after_body_hash'         => self::nullable_string( $row['after_body_hash'] ?? null ),
			'after_extracted_text'    => self::nullable_string( $row['after_extracted_text'] ?? null ),
			'after_checked_at'        => self::nullable_string( $row['after_checked_at'] ?? null ),
			'after_error'             => self::nullable_string( $row['after_error'] ?? null ),
			'outcome'                 => isset( $row['outcome'] ) ? (string) $row['outcome'] : '',
			'final_url_changed'       => self::is_on( $row['final_url_changed'] ?? 0 ),
		);
	}

	/**
	 * Integer value, or null when the column is empty.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null
	 */
	private static function nullable_int( $value ): ?int {
		if ( null === $value || false === $value || '' === $value ) {
			return null;
		}

		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) && preg_match( '/^\d+$/', $value ) ) {
			return (int) $value;
		}

		if ( is_float( $value ) ) {
			return (int) $value;
		}

		return null;
	}

	/**
	 * String value, or null when the column is empty.
	 *
	 * @param mixed $value Raw value.
	 * @return string|null
	 */
	private static function nullable_string( $value ): ?string {
		if ( null === $value || false === $value ) {
			return null;
		}

		if ( ! is_string( $value ) ) {
			return null;
		}

		return $value;
	}

	/**
	 * Flag column as 1, 0, or null.
	 *
	 * @param mixed $value True, false, or null.
	 * @return int|null
	 */
	private static function nullable_flag( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}

		if ( is_bool( $value ) ) {
			return $value ? 1 : 0;
		}

		if ( 1 === $value || '1' === $value || 0 === $value || '0' === $value ) {
			return (int) $value;
		}

		return null;
	}

	/**
	 * Flag column as a boolean, or null when it was not recorded.
	 *
	 * @param mixed $value Stored flag.
	 * @return bool|null
	 */
	private static function nullable_bool( $value ): ?bool {
		$flag = self::nullable_flag( $value );
		if ( null === $flag ) {
			return null;
		}

		return 1 === $flag;
	}

	/**
	 * HTTP status for the Upcoming summary, or null when it was not recorded.
	 *
	 * @param mixed $value Stored status.
	 * @return int|null
	 */
	private static function summary_status( $value ): ?int {
		if ( is_int( $value ) ) {
			return $value;
		}

		if ( is_string( $value ) && preg_match( '/^\d+$/', $value ) ) {
			return (int) $value;
		}

		return null;
	}

	/**
	 * Phrase or selector presence when that check was configured.
	 *
	 * An empty configuration stays null so the screen can omit the line.
	 *
	 * @param mixed $configured Phrase or selector saved with the row.
	 * @param mixed $flag       Follow-up presence flag.
	 * @return string|null present, absent, unconfirmed, or null when not configured.
	 */
	private static function summary_presence( $configured, $flag ): ?string {
		if ( ! is_string( $configured ) || '' === $configured ) {
			return null;
		}

		if ( true === $flag || 1 === $flag || '1' === $flag ) {
			return 'present';
		}

		if ( false === $flag || 0 === $flag || '0' === $flag ) {
			return 'absent';
		}

		return 'unconfirmed';
	}

	/**
	 * Whether a stored switch is on.
	 *
	 * String "0" stays off. empty( '0' ) is true in PHP, so a loose empty() check is not used.
	 *
	 * @param mixed $value Stored flag.
	 * @return bool
	 */
	private static function is_on( $value ): bool {
		return true === $value || 1 === $value || '1' === $value;
	}
}
