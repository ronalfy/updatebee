<?php
/**
 * Fetch URL checks before and after an update run.
 *
 * @package updatebee
 */

namespace UpdateBee\UrlChecks;

/**
 * Do not load directly.
 */
if ( ! defined( 'ABSPATH' ) ) {
	die();
}

use UpdateBee\Tables\Table_Url_Check_Results;
use UpdateBee\Tables\Table_Url_Checks;

/**
 * Run the before and after passes for one update UUID.
 *
 * Automatic runs capture the baseline on pre_auto_update, after WordPress accepts
 * an offer and before maintenance mode. The follow-up runs only for a batch that
 * took that baseline. Manual runs capture the baseline before maintenance mode
 * and the follow-up on shutdown, before the manual batch closes. A nested
 * automatic action does not fetch again.
 */
class Runner {

	/**
	 * Seconds allowed for one request.
	 *
	 * @var int
	 */
	public const REQUEST_TIMEOUT = 5;

	/**
	 * Redirects wp_safe_remote_get() may follow.
	 *
	 * @var int
	 */
	public const MAX_REDIRECTS = 3;

	/**
	 * Maximum response body, in bytes. One mebibyte.
	 *
	 * @var int
	 */
	public const BODY_LIMIT = 1048576;

	/**
	 * Fetch time allowed for one pass, in seconds.
	 *
	 * @var int
	 */
	public const PASS_BUDGET_SECONDS = 15;

	/**
	 * The request took longer than its own limit.
	 */
	public const ERROR_TIMEOUT = 'timeout';

	/**
	 * The pass budget was already spent, so this URL was not requested.
	 */
	public const ERROR_BUDGET = 'time budget';

	/**
	 * The body was cut off before a required check could be confirmed.
	 */
	public const ERROR_TRUNCATED = 'response truncated';

	/**
	 * The CSS selector could not be applied.
	 */
	public const ERROR_SELECTOR = 'selector could not be read';

	/**
	 * The transport returned no HTTP status.
	 */
	public const ERROR_EMPTY = 'empty response';

	/**
	 * The follow-up was fetched, and the result row could not be updated.
	 */
	public const ERROR_SAVE = 'result was not saved';

	/**
	 * UUID captured for the manual request, before logging opens the batch.
	 *
	 * @var string|null
	 */
	private static $manual_batch_id = null;

	/**
	 * Clock time at which the current request, including its redirects, must stop.
	 *
	 * @var float|null
	 */
	private static $request_deadline = null;

	/**
	 * Whether cURL decoded the current response while enforcing the body cap.
	 *
	 * @var bool
	 */
	private static $curl_decodes = false;

	/**
	 * URLs whose result row could not be stored.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	private static $unrecorded = array();

	/**
	 * Batch ids whose baseline pass already ran.
	 *
	 * @var array<string, bool>
	 */
	private static $baselined = array();

	/**
	 * Batch ids whose follow-up pass already ran.
	 *
	 * @var array<string, bool>
	 */
	private static $followed_up = array();

	/**
	 * Clock used to measure fetch time. Null uses microtime().
	 *
	 * @var callable|null
	 */
	private static $clock = null;

	/**
	 * Register the manual-request hooks.
	 *
	 * Manual passes register here. Automatic passes are called from the batch
	 * they belong to, so a nested wp_maybe_auto_update does not register a second fetch.
	 */
	public function run(): void {
		add_action( 'wp_ajax_update-plugin', array( self::class, 'capture_ajax_plugin_baseline' ), 0 );
		add_action( 'wp_ajax_update-theme', array( self::class, 'capture_ajax_theme_baseline' ), 0 );
		add_action( 'admin_action_update-selected', array( self::class, 'capture_bulk_baseline' ), 0 );
		add_action( 'admin_action_update-selected-themes', array( self::class, 'capture_bulk_theme_baseline' ), 0 );
		add_action( 'admin_action_upgrade-plugin', array( self::class, 'capture_single_plugin_baseline' ), 0 );
		add_action( 'admin_action_upgrade-theme', array( self::class, 'capture_single_theme_baseline' ), 0 );
		add_action( 'admin_action_do-core-upgrade', array( self::class, 'capture_core_baseline' ), 0 );
		add_action( 'admin_action_do-core-reinstall', array( self::class, 'capture_core_baseline' ), 0 );
		add_action( 'admin_action_do-translation-upgrade', array( self::class, 'capture_translation_baseline' ), 0 );
		add_action( 'requests-requests.before_redirect', array( self::class, 'limit_redirect_hop' ), 0, 4 );
		add_action( 'requests-request.progress', array( self::class, 'limit_request_progress' ), 0, 3 );
		add_action( 'requests-requests.before_request', array( self::class, 'reset_transport' ), 0, 0 );
		add_action( 'requests-requests.before_parse', array( self::class, 'decode_response' ), 0, 1 );
		add_action( 'http_api_curl', array( self::class, 'limit_curl_transfer' ), 0, 3 );
	}

	/**
	 * Replace the clock that measures fetch time.
	 *
	 * @param callable|null $clock Returns the current time in seconds, or null for microtime().
	 */
	public static function set_clock( ?callable $clock ): void {
		self::$clock = $clock;
	}

	/**
	 * Clear the baseline remembered for this process.
	 *
	 * Request state is static because the follow-up runs later in the same request.
	 */
	public static function reset_request_state(): void {
		self::$manual_batch_id  = null;
		self::$baselined        = array();
		self::$followed_up      = array();
		self::$unrecorded       = array();
		self::$clock            = null;
		self::$request_deadline = null;
		self::$curl_decodes     = false;
	}

	/**
	 * Whether this run already stored a baseline pass.
	 *
	 * The flag is set when the baseline starts, including a pass with no enabled
	 * checks. Follow-up callers use it to skip runs that never accepted an offer.
	 *
	 * @param string $batch_id Version 4 UUID.
	 * @return bool
	 */
	public static function has_baseline( string $batch_id ): bool {
		return isset( self::$baselined[ $batch_id ] );
	}

	/**
	 * UUID stored with the manual baseline, when this request captured one.
	 *
	 * @return string|null
	 */
	public static function manual_batch_id(): ?string {
		if ( ! is_string( self::$manual_batch_id ) || '' === self::$manual_batch_id ) {
			return null;
		}

		return self::$manual_batch_id;
	}

	/**
	 * Fetch enabled URLs and store the baseline under this run.
	 *
	 * @param string $batch_id Version 4 UUID.
	 */
	public static function capture_baseline( string $batch_id ): void {
		if ( ! self::is_batch( $batch_id ) || isset( self::$baselined[ $batch_id ] ) ) {
			return;
		}

		self::$baselined[ $batch_id ] = true;
		$checks                       = Table_Url_Checks::enabled_checks();
		if ( array() === $checks ) {
			return;
		}

		$elapsed = 0.0;
		foreach ( $checks as $check ) {
			$snapshot = self::fetch_one( $check, $elapsed );
			$saved    = Table_Url_Check_Results::insert_baseline( $batch_id, $check, $snapshot );
			if ( 0 === $saved ) {
				$saved = Table_Url_Check_Results::insert_baseline( $batch_id, $check, $snapshot );
			}
			if ( 0 === $saved ) {
				self::note_unrecorded( $check );
			}
		}
	}

	/**
	 * Fetch the follow-up for rows already stored under this run.
	 *
	 * @param string $batch_id Version 4 UUID captured with the baseline.
	 */
	public static function capture_follow_up( string $batch_id ): void {
		if ( ! self::is_batch( $batch_id ) || isset( self::$followed_up[ $batch_id ] ) ) {
			return;
		}

		self::$followed_up[ $batch_id ] = true;
		$rows                           = Table_Url_Check_Results::rows_for_batch( $batch_id );
		$elapsed                        = 0.0;
		foreach ( $rows as $row ) {
			if ( is_string( $row['after_checked_at'] ) && '' !== $row['after_checked_at'] ) {
				continue;
			}

			$before  = self::side_from_row( $row, 'before' );
			$after   = self::fetch_one( $row, $elapsed );
			$outcome = self::pair_outcome( $before, $after, $row );
			$changed = self::final_urls_differ( $before, $after );
			self::store_follow_up( (int) $row['id'], $after, $outcome, $changed, $row );
		}

		try {
			Alerts::send_for_batch( $batch_id, self::$unrecorded );
		} catch ( \Throwable $thrown ) {
			// Delivery cannot replace the update result or skip the finished-run write.
			unset( $thrown );
		} finally {
			self::$unrecorded = array();
		}
	}

	/**
	 * Persist one follow-up. A failed write is tried once more with the same snapshot.
	 *
	 * The retry does not fetch again. When both writes fail, the row records a save
	 * error instead of keeping a silent baseline.
	 *
	 * @param int                  $id      Result row id.
	 * @param array<string, mixed> $after   Follow-up fetch.
	 * @param string               $outcome Pair outcome.
	 * @param bool                 $changed Whether the final URL changed.
	 * @param array<string, mixed> $source  Stored row, used when the save cannot be recorded.
	 */
	private static function store_follow_up( int $id, array $after, string $outcome, bool $changed, array $source ): void {
		$saved = false;
		for ( $attempt = 0; $attempt < 2 && ! $saved; $attempt++ ) {
			$saved = Table_Url_Check_Results::save_follow_up( $id, $after, $outcome, $changed );
		}

		if ( $saved ) {
			return;
		}

		$recorded = Table_Url_Check_Results::save_follow_up( $id, self::failed( self::ERROR_SAVE ), 'incomplete', false );
		if ( ! $recorded ) {
			self::note_unrecorded( $source );
		}
	}

	/**
	 * Remember a URL whose result row could not be written.
	 *
	 * The follow-up report includes this row. Nothing else is written to the result table.
	 *
	 * @param array<string, mixed> $check Check or stored row.
	 */
	private static function note_unrecorded( array $check ): void {
		self::$unrecorded[] = array(
			'label'       => isset( $check['label'] ) ? (string) $check['label'] : '',
			'url'         => isset( $check['url'] ) ? (string) $check['url'] : '',
			'outcome'     => 'incomplete',
			'after_error' => self::ERROR_SAVE,
		);
	}

	/**
	 * Baseline for an authorized single-plugin AJAX update.
	 */
	public static function capture_ajax_plugin_baseline(): void {
		if ( ! self::request_is_authorized( 'update_plugins', 'updates', true ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Baseline for an authorized single-theme AJAX update.
	 */
	public static function capture_ajax_theme_baseline(): void {
		if ( ! self::request_is_authorized( 'update_themes', 'updates', true ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Baseline for an authorized plugin update from update.php.
	 */
	public static function capture_single_plugin_baseline(): void {
		if ( 'update.php' !== self::current_page() ) {
			return;
		}

		$plugin = self::request_text( 'plugin' );
		if ( '' === $plugin || ! self::request_is_authorized( 'update_plugins', 'upgrade-plugin_' . $plugin ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Baseline for an authorized theme update from update.php.
	 */
	public static function capture_single_theme_baseline(): void {
		if ( 'update.php' !== self::current_page() ) {
			return;
		}

		$theme = self::request_text( 'theme' );
		if ( '' === $theme ) {
			return;
		}

		$theme = urldecode( $theme );
		if ( ! self::request_is_authorized( 'update_themes', 'upgrade-theme_' . $theme ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Baseline for an authorized manual translation update.
	 *
	 * WordPress fires this action from admin.php before update-core.php runs the language pack upgrader.
	 */
	public static function capture_translation_baseline(): void {
		if ( 'update-core.php' !== self::current_page() ) {
			return;
		}

		if ( ! self::request_is_authorized( 'update_languages', 'upgrade-translations' ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Baseline for an authorized manual core upgrade or reinstall.
	 *
	 * Dismissing a core offer posts to the same action and does not update files.
	 */
	public static function capture_core_baseline(): void {
		if ( 'update-core.php' !== self::current_page() ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- The nonce is checked in request_is_authorized() before any fetch.
		if ( ! isset( $_POST['upgrade'] ) ) {
			return;
		}

		if ( ! self::request_is_authorized( 'update_core', 'upgrade-core' ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Baseline for a single plugin or theme update, before maintenance mode.
	 */
	public static function capture_manual_baseline(): void {
		if ( is_string( self::$manual_batch_id ) && '' !== self::$manual_batch_id ) {
			return;
		}

		if ( array() === Table_Url_Checks::enabled_checks() ) {
			return;
		}

		$batch_id = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : '';
		if ( ! is_string( $batch_id ) || ! self::is_batch( $batch_id ) ) {
			return;
		}

		self::$manual_batch_id = $batch_id;
		self::capture_baseline( $batch_id );
	}

	/**
	 * Baseline for a manual run that already chose its UUID.
	 *
	 * The id is stored for the shutdown follow-up. This does not generate another one.
	 *
	 * @param string $batch_id Version 4 UUID already chosen for this run.
	 */
	public static function capture_manual_baseline_for( string $batch_id ): void {
		if ( is_string( self::$manual_batch_id ) && '' !== self::$manual_batch_id ) {
			return;
		}

		if ( ! self::is_batch( $batch_id ) || array() === Table_Url_Checks::enabled_checks() ) {
			return;
		}

		self::$manual_batch_id = $batch_id;
		self::capture_baseline( $batch_id );
	}

	/**
	 * Baseline for a bulk update on update.php, before the upgrader is constructed.
	 *
	 * The plugins screen uses the same action name to render an iframe. That request is not the update.
	 */
	public static function capture_bulk_baseline(): void {
		if ( 'update.php' !== self::current_page() ) {
			return;
		}

		if ( ! self::request_is_authorized( 'update_plugins', 'bulk-update-plugins' ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Baseline for a bulk theme update on update.php, before the upgrader is constructed.
	 */
	public static function capture_bulk_theme_baseline(): void {
		if ( 'update.php' !== self::current_page() ) {
			return;
		}

		if ( ! self::request_is_authorized( 'update_themes', 'bulk-update-themes' ) ) {
			return;
		}

		self::capture_manual_baseline();
	}

	/**
	 * Follow-up for the manual baseline, using the UUID stored before logging.
	 */
	public static function capture_manual_follow_up(): void {
		$batch_id = self::manual_batch_id();
		if ( ! is_string( $batch_id ) ) {
			return;
		}

		self::capture_follow_up( $batch_id );
	}

	/**
	 * Admin screen that is handling the current request.
	 *
	 * @return string
	 */
	private static function current_page(): string {
		return isset( $GLOBALS['pagenow'] ) ? (string) $GLOBALS['pagenow'] : '';
	}

	/**
	 * Whether this request may run an update of the given kind.
	 *
	 * The check does not die. Core still sends its own failure response.
	 *
	 * @param string $capability   Capability required for the update.
	 * @param string $nonce_action Action name bound to the nonce.
	 * @param bool   $ajax         Whether this is an admin-ajax update. Those read _ajax_nonce first.
	 * @return bool
	 */
	private static function request_is_authorized( string $capability, string $nonce_action, bool $ajax = false ): bool {
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( $capability ) ) {
			return false;
		}

		if ( $ajax ) {
			$nonce = self::request_text( '_ajax_nonce' );
			if ( '' === $nonce ) {
				$nonce = self::request_text( '_wpnonce' );
			}
		} else {
			$nonce = self::request_text( '_wpnonce' );
			if ( '' === $nonce ) {
				$nonce = self::request_text( '_ajax_nonce' );
			}
		}

		if ( '' === $nonce || ! function_exists( 'wp_verify_nonce' ) ) {
			return false;
		}

		return false !== wp_verify_nonce( $nonce, $nonce_action );
	}

	/**
	 * One request value used to identify an update or its nonce.
	 *
	 * @param string $key Request key.
	 * @return string
	 */
	private static function request_text( string $key ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- The caller verifies the nonce. Nonce values are compared, not escaped.
		if ( ! isset( $_REQUEST[ $key ] ) || ! is_string( $_REQUEST[ $key ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- Same request value as above.
		$value = function_exists( 'wp_unslash' ) ? wp_unslash( $_REQUEST[ $key ] ) : $_REQUEST[ $key ];

		return is_string( $value ) ? trim( $value ) : '';
	}

	/**
	 * Keep a redirect hop inside the current request's deadline.
	 *
	 * WordPress starts each redirect with the original timeout. This replaces
	 * that timeout with the time still left. An expired deadline stops the chain.
	 *
	 * @param mixed $location Redirect target. Unused.
	 * @param mixed $headers  Redirect headers. Unused.
	 * @param mixed $data     Redirect body. Unused.
	 * @param mixed $options  Request options for the next hop, passed by reference.
	 * @throws \WpOrg\Requests\Exception When the request deadline has passed.
	 * @throws \RuntimeException When the request deadline has passed and the Requests exception is unavailable.
	 */
	public static function limit_redirect_hop( $location, $headers, $data, &$options ): void {
		unset( $location, $headers, $data );

		if ( ! is_array( $options ) || ! is_float( self::$request_deadline ) ) {
			return;
		}

		$remaining = self::$request_deadline - self::now();
		if ( $remaining <= 0 ) {
			if ( class_exists( \WpOrg\Requests\Exception::class ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception message is a fixed error code, not output.
				throw new \WpOrg\Requests\Exception( self::ERROR_TIMEOUT, 'timeout' );
			}

			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception message is a fixed error code, not output.
			throw new \RuntimeException( self::ERROR_TIMEOUT );
		}

		$current            = isset( $options['timeout'] ) && is_numeric( $options['timeout'] ) ? (float) $options['timeout'] : (float) self::REQUEST_TIMEOUT;
		$options['timeout'] = min( $current, $remaining );
	}

	/**
	 * Stop a URL-check read that passes its deadline or its body cap.
	 *
	 * The streams transport treats the timeout option as an inactivity timer, so
	 * this callback is the end-to-end deadline for connection, reads, and redirects.
	 * It also stops the read when the body passes the cap, before the body is evaluated.
	 *
	 * @param mixed $block Chunk just read.
	 * @param mixed $size  Bytes already read before this chunk.
	 * @param mixed $limit Transport byte cap. Unused.
	 * @throws \WpOrg\Requests\Exception When the deadline or the body cap is passed.
	 * @throws \RuntimeException When that exception class is unavailable.
	 */
	public static function limit_request_progress( $block, $size, $limit ): void {
		unset( $limit );

		if ( ! is_float( self::$request_deadline ) ) {
			return;
		}

		if ( self::now() > self::$request_deadline ) {
			self::stop_request( self::ERROR_TIMEOUT );
		}

		$read = ( is_numeric( $size ) ? (int) $size : 0 ) + ( is_string( $block ) ? strlen( $block ) : 0 );
		if ( $read > self::BODY_LIMIT ) {
			self::stop_request( self::ERROR_TRUNCATED );
		}
	}

	/**
	 * Give cURL the same deadline and cap its decoded body.
	 *
	 * The write callback counts decoded bytes before Requests buffers them.
	 *
	 * @param mixed $handle  cURL handle.
	 * @param mixed $request WordPress request arguments. Unused.
	 * @param mixed $url     Requested URL. Unused.
	 */
	public static function limit_curl_transfer( $handle, $request, $url ): void {
		unset( $request, $url );

		if ( ! is_float( self::$request_deadline ) ) {
			return;
		}

		if ( ! is_resource( $handle ) && ! ( $handle instanceof \CurlHandle ) ) {
			return;
		}

		$remaining = max( 0.001, self::$request_deadline - self::now() );
		if ( defined( 'CURLOPT_TIMEOUT_MS' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The URL-check request needs one total deadline.
			curl_setopt( $handle, CURLOPT_TIMEOUT_MS, max( 1, (int) round( $remaining * 1000 ) ) );
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Same deadline, for cURL builds that ignore the millisecond timer.
		curl_setopt( $handle, CURLOPT_TIMEOUT, max( 1, (int) ceil( $remaining ) ) );
		$encoding_set = false;
		if ( defined( 'CURLOPT_ENCODING' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- Keep the capped bytes equal to the decoded body.
			$encoding_set = curl_setopt( $handle, CURLOPT_ENCODING, 'identity' );
		}
		if ( defined( 'CURLOPT_HTTP_CONTENT_DECODING' ) && $encoding_set ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- cURL's write callback enforces the decoded size limit.
			self::$curl_decodes = curl_setopt( $handle, CURLOPT_HTTP_CONTENT_DECODING, true );
		}
	}

	/** Reset transport state before each request and redirect. */
	public static function reset_transport(): void {
		self::$curl_decodes = false;
	}

	/**
	 * Decode supported encodings before Requests can expand them without a size limit.
	 *
	 * @param mixed $response Raw HTTP response.
	 */
	public static function decode_response( &$response ): void {
		if ( ! is_float( self::$request_deadline ) || ! is_string( $response ) ) {
			return;
		}
		$parts = explode( "\r\n\r\n", $response, 2 );
		if ( 2 !== count( $parts ) || ! preg_match( '/^content-encoding:\s*([^\r\n]+)/im', $parts[0], $match ) ) {
			return;
		}
		$encoding = strtolower( trim( $match[1] ) );
		if ( self::$curl_decodes && ! in_array( $encoding, array( '', 'identity', 'none' ), true ) ) {
			$headers  = preg_replace( '/^(?:content-(?:encoding|length)|transfer-encoding):[^\r\n]*\r\n/im', '', $parts[0] . "\r\n" );
			$response = rtrim( (string) $headers, "\r\n" ) . "\r\n\r\n" . $parts[1];
			return;
		}
		if ( in_array( $encoding, array( '', 'identity', 'none' ), true ) ) {
			$headers  = preg_replace( '/^content-encoding:[^\r\n]*\r\n/im', '', $parts[0] . "\r\n" );
			$response = rtrim( (string) $headers, "\r\n" ) . "\r\n\r\n" . $parts[1];
			return;
		}
		if ( ! in_array( $encoding, array( 'gzip', 'deflate' ), true ) ) {
			self::stop_request( self::ERROR_TRUNCATED );
		}
		$body = $parts[1];
		if ( preg_match( '/^transfer-encoding:\s*chunked\s*$/im', $parts[0] ) && "\x1f\x8b" !== substr( $body, 0, 2 ) ) {
			$body = \WP_Http::chunkTransferDecode( $body );
		}
		if ( preg_match( '/^content-length:\s*(\d+)\s*$/im', $parts[0], $length ) && strlen( $body ) !== (int) $length[1] ) {
			self::stop_request( self::ERROR_TRUNCATED );
		}
		if ( 'gzip' === $encoding ) {
			$decoded = function_exists( 'gzdecode' ) ? @gzdecode( $body, self::BODY_LIMIT + 1 ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid or oversized data is handled below.
		} else {
			$decoded = function_exists( 'gzuncompress' ) ? @gzuncompress( $body, self::BODY_LIMIT + 1 ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid or oversized data is handled below.
			if ( false === $decoded && function_exists( 'gzinflate' ) ) {
				$decoded = @gzinflate( $body, self::BODY_LIMIT + 1 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid or oversized data is handled below.
			}
		}
		if ( false === $decoded || strlen( $decoded ) > self::BODY_LIMIT ) {
			self::stop_request( self::ERROR_TRUNCATED );
		}
		$headers  = preg_replace( '/^(?:content-(?:encoding|length)|transfer-encoding):[^\r\n]*\r\n/im', '', $parts[0] . "\r\n" );
		$response = rtrim( (string) $headers, "\r\n" ) . "\r\nContent-Length: " . strlen( $decoded ) . "\r\n\r\n" . $decoded;
	}

	/**
	 * Stop the current URL-check request.
	 *
	 * @param string $code Fixed error code.
	 * @throws \WpOrg\Requests\Exception When the Requests exception is available.
	 * @throws \RuntimeException When it is not.
	 */
	private static function stop_request( string $code ): void {
		if ( class_exists( \WpOrg\Requests\Exception::class ) ) {
			$type = self::ERROR_TIMEOUT === $code ? 'timeout' : 'response_too_large';
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception message is a fixed error code, not output.
			throw new \WpOrg\Requests\Exception( $code, $type );
		}

		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The exception message is a fixed error code, not output.
		throw new \RuntimeException( $code );
	}

	/**
	 * Arguments for one public fetch.
	 *
	 * The URL is requested unchanged. A cache-busting query argument would
	 * change the final URL the check is supposed to record. The timeout is the
	 * time this call may use, already limited by the pass budget.
	 *
	 * @param float $timeout Seconds allowed for this call and its redirects.
	 * @return array<string, mixed>
	 */
	private static function request_args( float $timeout ): array {
		return array(
			'timeout'             => $timeout,
			'redirection'         => self::MAX_REDIRECTS,
			'limit_response_size' => self::BODY_LIMIT,
			'headers'             => array(
				'Cache-Control'   => 'no-cache',
				'Pragma'          => 'no-cache',
				'Accept-Encoding' => 'identity',
			),
		);
	}

	/**
	 * Fetch one URL, or record that the pass budget was already spent.
	 *
	 * @param array<string, mixed> $config  Check snapshot. The URL is the configured URL.
	 * @param float                $elapsed Fetch time already used by this pass, in seconds.
	 * @return array<string, mixed>
	 */
	private static function fetch_one( array $config, float &$elapsed ): array {
		$remaining = self::PASS_BUDGET_SECONDS - $elapsed;
		if ( $remaining <= 0 ) {
			return self::failed( self::ERROR_BUDGET );
		}

		$timeout                = min( (float) self::REQUEST_TIMEOUT, $remaining );
		$url                    = isset( $config['url'] ) ? (string) $config['url'] : '';
		$started                = self::now();
		self::$request_deadline = $started + $timeout;
		try {
			$response = wp_safe_remote_get( $url, self::request_args( $timeout ) );
		} catch ( \Throwable $thrown ) {
			$elapsed += max( 0.0, self::now() - $started );
			return self::failed( self::plain_error( $thrown->getMessage() ) );
		} finally {
			self::$request_deadline = null;
		}

		$duration = max( 0.0, self::now() - $started );
		$elapsed += $duration;
		if ( $duration > $timeout ) {
			return self::failed( self::ERROR_TIMEOUT, self::response_bits( $response, $url ) );
		}

		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			$error   = self::is_timeout_message( $message ) ? self::ERROR_TIMEOUT : self::plain_error( $message );
			return self::failed( $error );
		}

		if ( ! is_array( $response ) ) {
			return self::failed( self::ERROR_EMPTY );
		}

		$status    = self::response_status( $response );
		$final_url = self::final_url( $response, $url );
		if ( null === $status ) {
			return self::failed(
				self::ERROR_EMPTY,
				array(
					'final_url' => $final_url,
				)
			);
		}

		if ( ! self::content_length_counts_body( $response ) ) {
			return self::failed(
				self::ERROR_TRUNCATED,
				array(
					'status'    => $status,
					'final_url' => $final_url,
				)
			);
		}

		$body      = self::response_body( $response );
		$truncated = self::body_was_truncated( $body, $response );
		$evaluated = self::evaluate_body( $body, $config, $truncated );
		$snapshot  = array(
			'incomplete'       => false,
			'status'           => $status,
			'final_url'        => $final_url,
			'phrase_present'   => $evaluated['phrase_present'],
			'selector_present' => $evaluated['selector_present'],
			'body_hash'        => null,
			'extracted_text'   => null,
			'checked_at'       => self::checked_at(),
			'error'            => null,
		);

		if ( $evaluated['unreadable_selector'] ) {
			$snapshot['incomplete'] = true;
			$snapshot['error']      = self::ERROR_SELECTOR;
			return $snapshot;
		}

		if ( $truncated && self::truncation_is_unconfirmed( $config, $evaluated ) ) {
			$snapshot['incomplete']       = true;
			$snapshot['error']            = self::ERROR_TRUNCATED;
			$snapshot['phrase_present']   = true === $evaluated['phrase_found'] ? true : null;
			$snapshot['selector_present'] = true === $evaluated['selector_found'] ? true : null;
			return $snapshot;
		}

		if ( self::switch_is_on( $config['exact_body'] ?? false ) && ! $truncated ) {
			$snapshot['body_hash'] = hash( 'sha256', $body );
		}

		$selector = isset( $config['css_selector'] ) ? (string) $config['css_selector'] : '';
		if ( self::switch_is_on( $config['exact_selected_text'] ?? false ) && '' !== $selector && true === $snapshot['selector_present'] && ! $truncated ) {
			$snapshot['extracted_text'] = $evaluated['extracted_text'];
		}

		return $snapshot;
	}

	/**
	 * Phrase and selector results for one body.
	 *
	 * A truncated body can confirm that a phrase or selector is present. It cannot
	 * confirm that one is missing, so a miss stays null instead of false.
	 *
	 * @param string               $body      Response body.
	 * @param array<string, mixed> $config    Check snapshot.
	 * @param bool                 $truncated Whether the body was cut off.
	 * @return array<string, mixed>
	 */
	private static function evaluate_body( string $body, array $config, bool $truncated ): array {
		$phrase   = isset( $config['required_phrase'] ) ? (string) $config['required_phrase'] : '';
		$selector = isset( $config['css_selector'] ) ? (string) $config['css_selector'] : '';

		$phrase_present = null;
		$phrase_found   = null;
		if ( '' !== $phrase ) {
			$phrase_found = str_contains( $body, $phrase );
			if ( $phrase_found || ! $truncated ) {
				$phrase_present = $phrase_found;
			}
		}

		$selector_present = null;
		$selector_found   = null;
		$extracted        = null;
		$unreadable       = false;
		if ( '' !== $selector ) {
			$selector_found = Selector::matches( $body, $selector );
			if ( null === $selector_found ) {
				$unreadable = true;
			} elseif ( $selector_found || ! $truncated ) {
				$selector_present = $selector_found;
			}

			if ( true === $selector_found && self::switch_is_on( $config['exact_selected_text'] ?? false ) ) {
				$extracted = Selector::text( $body, $selector );
				if ( null === $extracted ) {
					$unreadable = true;
				}
			}
		}

		return array(
			'phrase_present'      => $phrase_present,
			'phrase_found'        => $phrase_found,
			'selector_present'    => $selector_present,
			'selector_found'      => $selector_found,
			'unreadable_selector' => $unreadable,
			'extracted_text'      => $extracted,
		);
	}

	/**
	 * Whether a cut-off body still leaves a required check unconfirmed.
	 *
	 * @param array<string, mixed> $config    Check snapshot.
	 * @param array<string, mixed> $evaluated Phrase and selector results.
	 * @return bool
	 */
	private static function truncation_is_unconfirmed( array $config, array $evaluated ): bool {
		$phrase   = isset( $config['required_phrase'] ) ? (string) $config['required_phrase'] : '';
		$selector = isset( $config['css_selector'] ) ? (string) $config['css_selector'] : '';
		if ( '' !== $phrase && true !== $evaluated['phrase_found'] ) {
			return true;
		}

		if ( '' !== $selector && true !== $evaluated['selector_found'] ) {
			return true;
		}

		if ( self::switch_is_on( $config['exact_body'] ?? false ) ) {
			return true;
		}

		return self::switch_is_on( $config['exact_selected_text'] ?? false ) && '' !== $selector;
	}

	/**
	 * Pair outcome from two finished or unfinished snapshots.
	 *
	 * Exact body and exact selected text are pair comparisons. A mismatch makes
	 * the follow-up unhealthy. A final URL change is not part of this result.
	 *
	 * @param array<string, mixed> $before Baseline fetch.
	 * @param array<string, mixed> $after  Follow-up fetch.
	 * @param array<string, mixed> $config Check snapshot.
	 * @return string
	 */
	private static function pair_outcome( array $before, array $after, array $config ): string {
		if ( self::is_incomplete( $before ) || self::is_incomplete( $after ) ) {
			return 'incomplete';
		}

		$before_healthy = self::snapshot_healthy( $before, $config );
		$after_healthy  = self::snapshot_healthy( $after, $config );
		if ( ! self::exact_values_agree( $before, $after, $config ) ) {
			$after_healthy = false;
		}

		if ( $before_healthy && $after_healthy ) {
			return 'healthy';
		}

		if ( ! $before_healthy && $after_healthy ) {
			return 'recovered';
		}

		if ( $before_healthy ) {
			return 'regressed';
		}

		return 'already_failing';
	}

	/**
	 * Whether one snapshot meets the health rule.
	 *
	 * @param array<string, mixed> $snapshot Fetch result.
	 * @param array<string, mixed> $config   Check snapshot.
	 * @return bool
	 */
	private static function snapshot_healthy( array $snapshot, array $config ): bool {
		if ( self::is_incomplete( $snapshot ) ) {
			return false;
		}

		$status = $snapshot['status'] ?? null;
		if ( ! is_int( $status ) ) {
			return false;
		}

		$expected = $config['status_code'] ?? null;
		if ( is_int( $expected ) ) {
			if ( $status !== $expected ) {
				return false;
			}
		} elseif ( $status < 200 || $status > 299 ) {
			return false;
		}

		$phrase = isset( $config['required_phrase'] ) ? (string) $config['required_phrase'] : '';
		if ( '' !== $phrase && true !== ( $snapshot['phrase_present'] ?? null ) ) {
			return false;
		}

		$selector = isset( $config['css_selector'] ) ? (string) $config['css_selector'] : '';
		if ( '' !== $selector && true !== ( $snapshot['selector_present'] ?? null ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether the optional exact comparisons agree.
	 *
	 * An empty selector has no selected text to compare. The switch then does not fail the pair.
	 *
	 * @param array<string, mixed> $before Baseline fetch.
	 * @param array<string, mixed> $after  Follow-up fetch.
	 * @param array<string, mixed> $config Check snapshot.
	 * @return bool
	 */
	private static function exact_values_agree( array $before, array $after, array $config ): bool {
		if ( self::switch_is_on( $config['exact_body'] ?? false ) ) {
			$before_hash = $before['body_hash'] ?? null;
			$after_hash  = $after['body_hash'] ?? null;
			if ( ! is_string( $before_hash ) || ! is_string( $after_hash ) || $before_hash !== $after_hash ) {
				return false;
			}
		}

		$selector = isset( $config['css_selector'] ) ? (string) $config['css_selector'] : '';
		if ( self::switch_is_on( $config['exact_selected_text'] ?? false ) && '' !== $selector ) {
			$before_text = $before['extracted_text'] ?? null;
			$after_text  = $after['extracted_text'] ?? null;
			if ( ! is_string( $before_text ) || ! is_string( $after_text ) || $before_text !== $after_text ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether the follow-up landed on a different final URL.
	 *
	 * @param array<string, mixed> $before Baseline fetch.
	 * @param array<string, mixed> $after  Follow-up fetch.
	 * @return bool
	 */
	private static function final_urls_differ( array $before, array $after ): bool {
		$before_url = $before['final_url'] ?? null;
		$after_url  = $after['final_url'] ?? null;
		if ( ! is_string( $before_url ) || '' === $before_url || ! is_string( $after_url ) || '' === $after_url ) {
			return false;
		}

		return $before_url !== $after_url;
	}

	/**
	 * Rebuild one stored side into the fetch shape the outcome compares.
	 *
	 * @param array<string, mixed> $row  Result row.
	 * @param string               $side before or after.
	 * @return array<string, mixed>
	 */
	private static function side_from_row( array $row, string $side ): array {
		$error = $row[ $side . '_error' ] ?? null;

		return array(
			'incomplete'       => is_string( $error ) && '' !== $error,
			'status'           => $row[ $side . '_status' ] ?? null,
			'final_url'        => $row[ $side . '_final_url' ] ?? null,
			'phrase_present'   => $row[ $side . '_phrase_present' ] ?? null,
			'selector_present' => $row[ $side . '_selector_present' ] ?? null,
			'body_hash'        => $row[ $side . '_body_hash' ] ?? null,
			'extracted_text'   => $row[ $side . '_extracted_text' ] ?? null,
			'checked_at'       => $row[ $side . '_checked_at' ] ?? null,
			'error'            => $error,
		);
	}

	/**
	 * Whether a fetch did not finish.
	 *
	 * @param array<string, mixed> $snapshot Fetch result.
	 * @return bool
	 */
	private static function is_incomplete( array $snapshot ): bool {
		return ! empty( $snapshot['incomplete'] ) || ( is_string( $snapshot['error'] ?? null ) && '' !== $snapshot['error'] );
	}

	/**
	 * An unfinished fetch.
	 *
	 * @param string               $error Reason.
	 * @param array<string, mixed> $bits  Status and final URL when a late response arrived.
	 * @return array<string, mixed>
	 */
	private static function failed( string $error, array $bits = array() ): array {
		return array(
			'incomplete'       => true,
			'status'           => $bits['status'] ?? null,
			'final_url'        => $bits['final_url'] ?? null,
			'phrase_present'   => null,
			'selector_present' => null,
			'body_hash'        => null,
			'extracted_text'   => null,
			'checked_at'       => self::checked_at(),
			'error'            => '' === $error ? self::ERROR_EMPTY : $error,
		);
	}

	/**
	 * Status and final URL from a response that missed its time limit.
	 *
	 * @param mixed  $response  Transport return value.
	 * @param string $requested Configured URL.
	 * @return array<string, mixed>
	 */
	private static function response_bits( $response, string $requested ): array {
		if ( ! is_array( $response ) ) {
			return array();
		}

		return array(
			'status'    => self::response_status( $response ),
			'final_url' => self::final_url( $response, $requested ),
		);
	}

	/**
	 * Final HTTP status, after redirects.
	 *
	 * @param array<string, mixed> $response Transport response.
	 * @return int|null
	 */
	private static function response_status( array $response ): ?int {
		$code = $response['response']['code'] ?? null;
		if ( is_int( $code ) && $code >= 100 && $code <= 599 ) {
			return $code;
		}

		if ( is_string( $code ) && preg_match( '/^\d{3}$/', $code ) ) {
			$code = (int) $code;
			if ( $code >= 100 && $code <= 599 ) {
				return $code;
			}
		}

		if ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
			$retrieved = (int) wp_remote_retrieve_response_code( $response );
			if ( $retrieved >= 100 && $retrieved <= 599 ) {
				return $retrieved;
			}
		}

		return null;
	}

	/**
	 * Response body. The caller hashes or searches it and then drops it.
	 *
	 * @param array<string, mixed> $response Transport response.
	 * @return string
	 */
	private static function response_body( array $response ): string {
		if ( isset( $response['body'] ) && is_string( $response['body'] ) ) {
			return $response['body'];
		}

		if ( function_exists( 'wp_remote_retrieve_body' ) ) {
			$body = wp_remote_retrieve_body( $response );
			return is_string( $body ) ? $body : '';
		}

		return '';
	}

	/**
	 * URL the transport finished on.
	 *
	 * @param array<string, mixed> $response  Transport response.
	 * @param string               $requested Configured URL.
	 * @return string
	 */
	private static function final_url( array $response, string $requested ): string {
		$http = $response['http_response'] ?? null;
		if ( is_object( $http ) && method_exists( $http, 'get_response_object' ) ) {
			$raw = $http->get_response_object();
			if ( is_object( $raw ) && isset( $raw->url ) && is_string( $raw->url ) && '' !== $raw->url ) {
				return self::clean_url( $raw->url );
			}
		}

		if ( isset( $response['url'] ) && is_string( $response['url'] ) && '' !== $response['url'] ) {
			return self::clean_url( $response['url'] );
		}

		return self::clean_url( $requested );
	}

	/**
	 * Whether the transport stopped before the full body arrived.
	 *
	 * Content-Length is compared with the body only when it counts the same
	 * bytes. A compressed response keeps the encoded length in that header
	 * after the body has been decoded, so the length is ignored and the
	 * one mebibyte cap remains the cutoff.
	 *
	 * @param string               $body     Response body.
	 * @param array<string, mixed> $response Transport response.
	 * @return bool
	 */
	private static function body_was_truncated( string $body, array $response ): bool {
		$length = strlen( $body );
		if ( ! self::content_length_counts_body( $response ) ) {
			return $length >= self::BODY_LIMIT;
		}

		$declared = self::header_value( $response, 'content-length' );
		$expected = ( '' !== $declared && ctype_digit( $declared ) ) ? (int) $declared : null;
		if ( null !== $expected && $expected > $length ) {
			return true;
		}

		if ( null !== $expected && $expected === $length ) {
			return false;
		}

		return $length >= self::BODY_LIMIT;
	}

	/**
	 * Whether Content-Length describes the body that was measured.
	 *
	 * @param array<string, mixed> $response Transport response.
	 * @return bool
	 */
	private static function content_length_counts_body( array $response ): bool {
		$encoding = strtolower( self::header_value( $response, 'content-encoding' ) );
		$encoding = trim( $encoding );

		return '' === $encoding || 'identity' === $encoding || 'none' === $encoding;
	}

	/**
	 * One response header.
	 *
	 * @param array<string, mixed> $response Transport response.
	 * @param string               $name     Header name.
	 * @return string
	 */
	private static function header_value( array $response, string $name ): string {
		$headers = $response['headers'] ?? null;
		if ( is_array( $headers ) ) {
			foreach ( $headers as $key => $value ) {
				if ( ! is_string( $key ) || strtolower( $key ) !== strtolower( $name ) ) {
					continue;
				}

				return self::header_string( $value );
			}

			return '';
		}

		if ( is_object( $headers ) && method_exists( $headers, 'offsetGet' ) ) {
			return self::header_string( $headers->offsetGet( $name ) );
		}

		return '';
	}

	/**
	 * Header value as text.
	 *
	 * @param mixed $value Raw header.
	 * @return string
	 */
	private static function header_string( $value ): string {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	/**
	 * Whether a transport error is a timeout.
	 *
	 * @param string $message Error message.
	 * @return bool
	 */
	private static function is_timeout_message( string $message ): bool {
		$message = strtolower( $message );

		return str_contains( $message, 'timed out' ) || str_contains( $message, 'timeout' ) || str_contains( $message, 'curl error 28' );
	}

	/**
	 * Keep an error short enough to store, without the response body.
	 *
	 * @param string $message Raw message.
	 * @return string
	 */
	private static function plain_error( string $message ): string {
		$message = trim( wp_strip_all_tags( $message ) );
		$cleaned = preg_replace( '/[[:cntrl:]]+/', ' ', $message );
		$message = is_string( $cleaned ) ? trim( $cleaned ) : '';
		if ( '' === $message ) {
			return self::ERROR_EMPTY;
		}

		if ( strlen( $message ) > 500 ) {
			$message = substr( $message, 0, 500 );
		}

		return $message;
	}

	/**
	 * Store a URL that came back from the transport.
	 *
	 * @param string $url Final or requested URL.
	 * @return string
	 */
	private static function clean_url( string $url ): string {
		$url = trim( $url );
		if ( function_exists( 'esc_url_raw' ) ) {
			$clean = esc_url_raw( $url );
			if ( is_string( $clean ) && '' !== $clean ) {
				return $clean;
			}
		}

		return $url;
	}

	/**
	 * Timestamp for a fetch.
	 *
	 * @return string
	 */
	private static function checked_at(): string {
		if ( function_exists( 'current_time' ) ) {
			$stamp = current_time( 'mysql' );
			if ( is_string( $stamp ) && '' !== $stamp ) {
				return $stamp;
			}
		}

		return gmdate( 'Y-m-d H:i:s' );
	}

	/**
	 * Current fetch clock, in seconds.
	 *
	 * @return float
	 */
	private static function now(): float {
		if ( is_callable( self::$clock ) ) {
			return (float) call_user_func( self::$clock );
		}

		return microtime( true );
	}

	/**
	 * Whether a value is a version 4 UUID.
	 *
	 * @param string $batch_id Candidate id.
	 * @return bool
	 */
	private static function is_batch( string $batch_id ): bool {
		return function_exists( 'wp_is_uuid' ) && wp_is_uuid( $batch_id, 4 );
	}

	/**
	 * Whether a check switch is on.
	 *
	 * @param mixed $value Stored switch.
	 * @return bool
	 */
	private static function switch_is_on( $value ): bool {
		return true === $value || 1 === $value || '1' === $value;
	}
}
