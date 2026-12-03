<?php
/**
 * Tests for before/after URL check fetches.
 *
 * @package updatebee
 */

namespace UpdateBee\Tests;

use Brain\Monkey\Functions as MonkeyFunctions;
use UpdateBee\Abilities\Manual_Run;
use UpdateBee\Logs;
use UpdateBee\Tables\Table_Url_Check_Results;
use UpdateBee\Updates\Init;
use UpdateBee\UrlChecks\Runner;
use UpdateBee\UrlChecks\Selector;

/**
 * Runner, result rows, and selector test case.
 */
class UrlCheckRunnerTest extends TestCase {

	/**
	 * Run id used when a test does not need a second UUID.
	 */
	private const BATCH_ID = '11111111-1111-4111-8111-111111111111';

	/**
	 * Fetch clock, advanced by each HTTP stub.
	 *
	 * @var float
	 */
	private $spent = 0.0;

	/**
	 * Seconds each upcoming request should consume.
	 *
	 * @var array<int, float>
	 */
	private $durations = array();

	/**
	 * Responses the HTTP stub returns, in order.
	 *
	 * @var array<int, array<string, mixed>|\WP_Error>
	 */
	private $responses = array();

	/**
	 * URL and arguments for each fetch.
	 *
	 * @var array<int, array{0: string, 1: array<string, mixed>}>
	 */
	private $calls = array();

	/**
	 * Database double for the check list and the result rows.
	 *
	 * @var object
	 */
	private $wpdb;

	/**
	 * Stub WordPress helpers and an empty check list.
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->spent     = 0.0;
		$this->durations = array();
		$this->responses = array();
		$this->calls     = array();
		Runner::reset_request_state();
		Logs::end_batch( 'manual' );
		Logs::end_batch( 'automatic' );
		$this->clear_log_updates();
		$this->stub_wordpress();
		$this->wpdb = $this->create_wpdb();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Test double for $wpdb.
		$GLOBALS['wpdb'] = $this->wpdb;
		$this->stub_http();
		Runner::set_clock(
			function () {
				return 1000 + $this->spent;
			}
		);
	}

	/**
	 * Drop request state so the next test starts from an empty run.
	 */
	protected function tearDown(): void {
		Runner::reset_request_state();
		Logs::end_batch( 'manual' );
		Logs::end_batch( 'automatic' );
		unset( $GLOBALS['wpdb'], $GLOBALS['pagenow'], $_REQUEST['_wpnonce'], $_REQUEST['_ajax_nonce'], $_REQUEST['plugin'], $_REQUEST['theme'], $_POST['upgrade'] );
		parent::tearDown();
	}

	/**
	 * The results table is indexed by batch id and does not store a body.
	 */
	public function test_schema_indexes_batch_and_omits_the_body(): void {
		$method = new \ReflectionMethod( Table_Url_Check_Results::class, 'get_table_schema' );
		$schema = $method->invoke( null );

		$this->assertSame( '1.1.0', Table_Url_Check_Results::get_table_version() );
		$this->assertIsString( $schema );
		$this->assertStringContainsString( 'wp_updatebee_url_check_results', $schema );
		$this->assertStringContainsString( 'KEY batch_id (batch_id)', $schema );
		$this->assertStringContainsString( 'outcome VARCHAR(20) NOT NULL', $schema );
		$this->assertStringContainsString( 'before_body_hash CHAR(64) NULL', $schema );
		$this->assertStringContainsString( 'before_extracted_text MEDIUMTEXT NULL', $schema );
		$this->assertStringContainsString( 'after_extracted_text MEDIUMTEXT NULL', $schema );
		$this->assertDoesNotMatchRegularExpression( '/\nbody /', $schema );
	}

	/**
	 * Both healthy snapshots, including a 204, stay healthy.
	 */
	public function test_matching_success_statuses_are_healthy(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );

		$row = $this->run_pair();

		$this->assertSame( 'healthy', $row['outcome'] );
		$this->assertSame( 200, $row['before_status'] );
		$this->assertSame( 200, $row['after_status'] );
		$this->assertFalse( $row['final_url_changed'] );
		$this->assertNull( $row['before_body_hash'] );
		$this->assertArrayNotHasKey( 'body', $row );
		$this->assertSame( 'https://example.com/health', $this->calls[0][0] );
		$this->assertSame( 5.0, $this->calls[0][1]['timeout'] );
		$this->assertSame( 3, $this->calls[0][1]['redirection'] );
		$this->assertSame( Runner::BODY_LIMIT, $this->calls[0][1]['limit_response_size'] );
		$this->assertSame(
			array(
				'Cache-Control'   => 'no-cache',
				'Pragma'          => 'no-cache',
				'Accept-Encoding' => 'identity',
			),
			$this->calls[0][1]['headers']
		);
	}

	/**
	 * A page that is down on both sides is already failing.
	 */
	public function test_two_unhealthy_snapshots_are_already_failing(): void {
		$this->add_check();
		$this->queue( $this->response( 500, 'down' ) );
		$this->queue( $this->response( 500, 'down' ) );

		$this->assertSame( 'already_failing', $this->run_pair()['outcome'] );
	}

	/**
	 * A down page that answers after the update is recovered.
	 */
	public function test_unhealthy_baseline_and_healthy_follow_up_is_recovered(): void {
		$this->add_check( array( 'required_phrase' => 'recipe' ) );
		$this->queue( $this->response( 500, 'recipe' ) );
		$this->queue( $this->response( 200, 'recipe' ) );

		$row = $this->run_pair();

		$this->assertSame( 'recovered', $row['outcome'] );
		$this->assertTrue( $row['before_phrase_present'] );
		$this->assertTrue( $row['after_phrase_present'] );
	}

	/**
	 * A healthy page that fails after the update is a regression.
	 */
	public function test_healthy_baseline_and_unhealthy_follow_up_is_regressed(): void {
		$this->add_check( array( 'required_phrase' => 'recipe' ) );
		$this->queue( $this->response( 200, 'recipe' ) );
		$this->queue( $this->response( 200, 'missing' ) );

		$row = $this->run_pair();

		$this->assertSame( 'regressed', $row['outcome'] );
		$this->assertFalse( $row['after_phrase_present'] );
	}

	/**
	 * A fetch that misses its own time limit makes the pair incomplete.
	 */
	public function test_request_over_five_seconds_is_a_timeout(): void {
		$this->add_check( array( 'required_phrase' => 'recipe' ) );
		$this->durations = array( 6.0, 0.0 );
		$this->queue( $this->response( 200, 'recipe' ) );
		$this->queue( $this->response( 200, 'recipe' ) );

		$row = $this->run_pair();

		$this->assertSame( 'incomplete', $row['outcome'] );
		$this->assertSame( Runner::ERROR_TIMEOUT, $row['before_error'] );
		$this->assertNull( $row['before_phrase_present'] );
		$this->assertSame( 200, $row['before_status'] );
	}

	/**
	 * A transport error is incomplete and keeps the error text.
	 */
	public function test_transport_error_is_incomplete(): void {
		$this->add_check();
		$this->queue( new \WP_Error( 'http_request_failed', 'Could not resolve host' ) );
		$this->queue( $this->response( 200, 'ok' ) );

		$row = $this->run_pair();

		$this->assertSame( 'incomplete', $row['outcome'] );
		$this->assertSame( 'Could not resolve host', $row['before_error'] );
		$this->assertNull( $row['before_status'] );
	}

	/**
	 * Each pass stops after fifteen seconds. URLs not started are incomplete.
	 */
	public function test_pass_stops_after_fifteen_seconds(): void {
		foreach ( array( 'one', 'two', 'three', 'four' ) as $index => $name ) {
			$this->add_check(
				array(
					'id'  => $index + 1,
					'url' => 'https://example.com/' . $name,
				)
			);
		}
		$this->durations = array( 5.0, 5.0, 5.0, 5.0, 5.0, 5.0 );
		for ( $index = 0; $index < 6; $index++ ) {
			$this->queue( $this->response( 200, 'ok' ) );
		}

		Runner::capture_baseline( self::BATCH_ID );
		Runner::capture_follow_up( self::BATCH_ID );
		$rows = Table_Url_Check_Results::rows_for_batch( self::BATCH_ID );
		$urls = array_column( $this->calls, 0 );

		$this->assertCount( 4, $rows );
		$this->assertCount( 6, $this->calls );
		$this->assertNotContains( 'https://example.com/four', $urls );
		$this->assertSame( 5.0, $this->calls[0][1]['timeout'] );
		$this->assertSame( 5.0, $this->calls[1][1]['timeout'] );
		$this->assertSame( 5.0, $this->calls[2][1]['timeout'] );
		$this->assertSame( Runner::ERROR_BUDGET, $rows[3]['before_error'] );
		$this->assertSame( Runner::ERROR_BUDGET, $rows[3]['after_error'] );
		$this->assertSame( 'incomplete', $rows[3]['outcome'] );
	}

	/**
	 * A request that leaves less than five seconds passes the smaller timeout.
	 */
	public function test_request_timeout_shrinks_with_the_remaining_budget(): void {
		$this->add_check( array( 'url' => 'https://example.com/one' ) );
		$this->add_check(
			array(
				'id'  => 2,
				'url' => 'https://example.com/two',
			)
		);
		$this->durations = array( 12.0, 0.0 );
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );

		Runner::capture_baseline( self::BATCH_ID );

		$this->assertSame( 5.0, $this->calls[0][1]['timeout'] );
		$this->assertSame( 3.0, $this->calls[1][1]['timeout'] );
		$this->assertSame( Runner::ERROR_TIMEOUT, Table_Url_Check_Results::rows_for_batch( self::BATCH_ID )[0]['before_error'] );
	}

	/**
	 * The result keeps the check as it was at fetch time.
	 */
	public function test_result_copies_the_check_from_fetch_time(): void {
		$body = '<div class="recipe">PREFIX-card-SUFFIX</div>';
		$this->add_check(
			array(
				'id'                  => 9,
				'url'                 => 'https://example.com/recipes',
				'label'               => 'Recipes',
				'required_phrase'     => 'card',
				'css_selector'        => '.recipe',
				'status_code'         => 204,
				'exact_body'          => 1,
				'exact_selected_text' => 1,
			)
		);
		$this->queue( $this->response( 204, $body, 'https://example.com/recipes' ) );
		Runner::capture_baseline( self::BATCH_ID );
		$this->wpdb->checks[0]['label'] = 'Changed later';
		$this->queue( $this->response( 204, $body, 'https://example.com/recipes' ) );
		Runner::capture_follow_up( self::BATCH_ID );

		$row = Table_Url_Check_Results::rows_for_batch( self::BATCH_ID )[0];

		$this->assertSame( self::BATCH_ID, $row['batch_id'] );
		$this->assertSame( 9, $row['check_id'] );
		$this->assertSame( 'https://example.com/recipes', $row['url'] );
		$this->assertSame( 'Recipes', $row['label'] );
		$this->assertSame( 'card', $row['required_phrase'] );
		$this->assertSame( '.recipe', $row['css_selector'] );
		$this->assertSame( 204, $row['status_code'] );
		$this->assertTrue( $row['exact_body'] );
		$this->assertTrue( $row['exact_selected_text'] );
		$this->assertSame( hash( 'sha256', $body ), $row['before_body_hash'] );
		$this->assertSame( $this->selected_text_digest( 'PREFIX-card-SUFFIX' ), $row['before_extracted_text'] );
		$this->assertSame( 'healthy', $row['outcome'] );
		$this->assertStringNotContainsString( '<div', (string) wp_json_encode( $row ) );
	}

	/**
	 * Disabled rows are not fetched.
	 */
	public function test_disabled_checks_are_skipped(): void {
		$this->add_check( array( 'url' => 'https://example.com/on' ) );
		$this->add_check(
			array(
				'id'      => 2,
				'url'     => 'https://example.com/off',
				'enabled' => 0,
			)
		);
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );

		$rows = $this->run_all();

		$this->assertCount( 1, $rows );
		$this->assertSame( array( 'https://example.com/on', 'https://example.com/on' ), array_column( $this->calls, 0 ) );
	}

	/**
	 * An explicit status replaces the 2xx range. An empty override still accepts 204.
	 */
	public function test_status_override_replaces_the_2xx_range(): void {
		$this->add_check( array( 'status_code' => 204 ) );
		$this->queue( $this->response( 204, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );

		$this->assertSame( 'regressed', $this->run_pair()['outcome'] );

		Runner::reset_request_state();
		$this->wpdb->rows                     = array();
		$this->wpdb->checks[0]['status_code'] = null;
		$this->queue( $this->response( 204, 'ok' ) );
		$this->queue( $this->response( 204, 'ok' ) );

		$this->assertSame( 'healthy', $this->run_pair()['outcome'] );
	}

	/**
	 * A missing selector is a regression. Exact text applies only when that switch is on.
	 */
	public function test_selector_and_exact_text_follow_their_switches(): void {
		$this->add_check( array( 'css_selector' => '.recipe' ) );
		$this->queue( $this->response( 200, '<div class="recipe">Card</div>' ) );
		$this->queue( $this->response( 200, '<div class="other">Card</div>' ) );

		$missing = $this->run_pair();
		$this->assertSame( 'regressed', $missing['outcome'] );
		$this->assertTrue( $missing['before_selector_present'] );
		$this->assertFalse( $missing['after_selector_present'] );
		$this->assertNull( $missing['before_extracted_text'] );

		Runner::reset_request_state();
		$this->wpdb->rows   = array();
		$this->wpdb->checks = array();
		$this->add_check(
			array(
				'css_selector'        => '.recipe',
				'exact_selected_text' => 1,
			)
		);
		$this->queue( $this->response( 200, '<div class="recipe">Card</div>' ) );
		$this->queue( $this->response( 200, '<p class="recipe">Note</p>' ) );

		$changed = $this->run_pair();
		$this->assertSame( 'regressed', $changed['outcome'] );
		$this->assertSame( $this->selected_text_digest( 'Card' ), $changed['before_extracted_text'] );
		$this->assertSame( $this->selected_text_digest( 'Note' ), $changed['after_extracted_text'] );

		Runner::reset_request_state();
		$this->wpdb->rows                             = array();
		$this->wpdb->checks[0]['exact_selected_text'] = 0;
		$this->queue( $this->response( 200, '<div class="recipe">Card</div>' ) );
		$this->queue( $this->response( 200, '<p class="recipe">Note</p>' ) );

		$this->assertSame( 'healthy', $this->run_pair()['outcome'] );
	}

	/**
	 * Exact body equality applies only when that switch is on.
	 */
	public function test_exact_body_compares_hashes_only_when_enabled(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'alpha' ) );
		$this->queue( $this->response( 200, 'beta' ) );

		$this->assertSame( 'healthy', $this->run_pair()['outcome'] );

		Runner::reset_request_state();
		$this->wpdb->rows                    = array();
		$this->wpdb->checks[0]['exact_body'] = 1;
		$this->queue( $this->response( 200, 'alpha' ) );
		$this->queue( $this->response( 200, 'beta' ) );

		$row = $this->run_pair();
		$this->assertSame( 'regressed', $row['outcome'] );
		$this->assertSame( hash( 'sha256', 'alpha' ), $row['before_body_hash'] );
		$this->assertSame( hash( 'sha256', 'beta' ), $row['after_body_hash'] );
	}

	/**
	 * A changed final URL is flagged and does not, by itself, change the outcome.
	 */
	public function test_final_url_change_is_flagged_without_changing_outcome(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok', 'https://example.com/health' ) );
		$this->queue( $this->response( 200, 'ok', 'https://example.com/health/' ) );

		$row = $this->run_pair();

		$this->assertSame( 'healthy', $row['outcome'] );
		$this->assertTrue( $row['final_url_changed'] );
		$this->assertSame( 'https://example.com/health', $row['before_final_url'] );
		$this->assertSame( 'https://example.com/health/', $row['after_final_url'] );
	}

	/**
	 * A cut-off body does not record a missing phrase. A phrase that is present still counts.
	 */
	public function test_truncated_body_is_incomplete_until_the_phrase_is_confirmed(): void {
		$this->add_check( array( 'required_phrase' => 'recipe' ) );
		$this->queue( $this->response( 200, 'short page', null, array( 'Content-Length' => '5000' ) ) );
		$this->queue( $this->response( 200, 'recipe' ) );

		$unconfirmed = $this->run_pair();
		$this->assertSame( 'incomplete', $unconfirmed['outcome'] );
		$this->assertSame( Runner::ERROR_TRUNCATED, $unconfirmed['before_error'] );
		$this->assertNull( $unconfirmed['before_phrase_present'] );

		Runner::reset_request_state();
		$this->wpdb->rows = array();
		$this->queue( $this->response( 200, 'recipe is here', null, array( 'content-length' => '9000' ) ) );
		$this->queue( $this->response( 200, 'recipe is here', null, array( 'content-length' => '9000' ) ) );

		$confirmed = $this->run_pair();
		$this->assertSame( 'healthy', $confirmed['outcome'] );
		$this->assertTrue( $confirmed['before_phrase_present'] );
	}

	/**
	 * A body that fills the one mebibyte cap, with no larger content length, is cut off.
	 */
	public function test_body_at_the_size_cap_is_truncated(): void {
		$this->add_check( array( 'required_phrase' => 'recipe' ) );
		$this->queue( $this->response( 200, str_repeat( 'a', Runner::BODY_LIMIT ) ) );
		$this->queue( $this->response( 200, 'recipe' ) );

		$row = $this->run_pair();

		$this->assertSame( 'incomplete', $row['outcome'] );
		$this->assertSame( Runner::ERROR_TRUNCATED, $row['before_error'] );
		$this->assertNull( $row['before_phrase_present'] );
	}

	/**
	 * An encoded body is not evaluated. Decompression can expand it past the cap.
	 */
	public function test_encoded_body_is_not_evaluated(): void {
		$this->add_check( array( 'required_phrase' => 'recipe' ) );
		$headers = array(
			'Content-Encoding' => 'gzip',
			'Content-Length'   => '5000',
		);
		$this->queue( $this->response( 200, 'recipe', null, $headers ) );
		$this->queue( $this->response( 200, 'recipe', null, $headers ) );

		$row = $this->run_pair();

		$this->assertSame( 'incomplete', $row['outcome'] );
		$this->assertSame( Runner::ERROR_TRUNCATED, $row['before_error'] );
		$this->assertNull( $row['before_phrase_present'] );
	}

	/** A complete gzip body is available to page checks. */
	public function test_gzip_response_is_decoded_before_requests(): void {
		$deadline = new \ReflectionProperty( Runner::class, 'request_deadline' );
		$deadline->setValue( null, 2000.0 );
		$body     = gzencode( 'recipe' );
		$response = "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen( $body ) . "\r\n\r\n" . $body;
		Runner::decode_response( $response );
		$this->assertStringNotContainsString( 'Content-Encoding:', $response );
		$this->assertStringEndsWith( "\r\n\r\nrecipe", $response );
	}

	/** Compressed bodies cannot expand beyond the body limit. */
	public function test_gzip_expansion_above_cap_is_rejected(): void {
		$deadline = new \ReflectionProperty( Runner::class, 'request_deadline' );
		$deadline->setValue( null, 2000.0 );
		$body     = gzencode( str_repeat( 'a', Runner::BODY_LIMIT + 1 ) );
		$response = "HTTP/1.1 200 OK\r\nContent-Encoding: gzip\r\nContent-Length: " . strlen( $body ) . "\r\n\r\n" . $body;
		$this->expectException( \RuntimeException::class );
		Runner::decode_response( $response );
	}

	/** Deflate responses are decoded whether wrapped in zlib or sent raw. */
	public function test_deflate_response_is_decoded(): void {
		$deadline = new \ReflectionProperty( Runner::class, 'request_deadline' );
		$deadline->setValue( null, 2000.0 );
		foreach ( array( gzcompress( 'recipe' ), gzdeflate( 'recipe' ) ) as $body ) {
			$response = "HTTP/1.1 200 OK\r\nContent-Encoding: deflate\r\nContent-Length: " . strlen( $body ) . "\r\n\r\n" . $body;
			Runner::decode_response( $response );
			$this->assertStringEndsWith( "\r\n\r\nrecipe", $response );
		}
	}

	/** Oversized deflate responses remain incomplete. */
	public function test_deflate_expansion_above_cap_is_rejected(): void {
		$deadline = new \ReflectionProperty( Runner::class, 'request_deadline' );
		$deadline->setValue( null, 2000.0 );
		$body     = gzcompress( str_repeat( 'a', Runner::BODY_LIMIT + 1 ) );
		$response = "HTTP/1.1 200 OK\r\nContent-Encoding: deflate\r\nContent-Length: " . strlen( $body ) . "\r\n\r\n" . $body;
		$this->expectException( \RuntimeException::class );
		Runner::decode_response( $response );
	}

	/** Brotli decoded by cURL does not reuse the encoded content length. */
	public function test_curl_decoded_brotli_response(): void {
		$deadline = new \ReflectionProperty( Runner::class, 'request_deadline' );
		$deadline->setValue( null, 2000.0 );
		$decoded = new \ReflectionProperty( Runner::class, 'curl_decodes' );
		$decoded->setValue( null, true );
		$response = "HTTP/1.1 200 OK\r\nContent-Encoding: br\r\nContent-Length: 40\r\n\r\nrecipe";
		Runner::decode_response( $response );
		Runner::reset_transport();
		$this->assertStringNotContainsString( 'Content-Encoding:', $response );
		$this->assertStringNotContainsString( 'Content-Length:', $response );
		$this->assertStringEndsWith( "\r\n\r\nrecipe", $response );
	}

	/**
	 * A selector the matcher cannot read is incomplete, not a missing element.
	 */
	public function test_unreadable_selector_is_incomplete(): void {
		$this->add_check( array( 'css_selector' => ':not(.recipe)' ) );
		$this->queue( $this->response( 200, '<div class="recipe">x</div>' ) );
		$this->queue( $this->response( 200, '<div class="recipe">x</div>' ) );

		$row = $this->run_pair();

		$this->assertSame( 'incomplete', $row['outcome'] );
		$this->assertSame( Runner::ERROR_SELECTOR, $row['before_error'] );
		$this->assertNull( $row['before_selector_present'] );
	}

	/**
	 * A forced run with no accepted offer does not fetch, including from the nested action.
	 */
	public function test_forced_run_without_an_accepted_offer_does_not_fetch(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		MonkeyFunctions\when( 'add_action' )->justReturn( true );
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_action' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'wp_maybe_auto_update' )->alias(
			static function (): void {
				Logs::begin_automatic_batch();
				Logs::end_automatic_batch();
			}
		);

		Init::run_auto_updates();

		$this->assertSame( array(), $this->calls );
	}

	/**
	 * A forced run fetches once before and once after the offer WordPress accepts.
	 *
	 * The nested action does not add a pass of its own.
	 */
	public function test_forced_run_fetches_once_around_an_accepted_offer(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );
		MonkeyFunctions\when( 'add_action' )->justReturn( true );
		MonkeyFunctions\when( 'add_filter' )->justReturn( true );
		MonkeyFunctions\when( 'remove_action' )->justReturn( true );
		MonkeyFunctions\when( 'remove_filter' )->justReturn( true );
		MonkeyFunctions\when( 'wp_maybe_auto_update' )->alias(
			static function (): void {
				Logs::begin_automatic_batch();
				Logs::capture_automatic_url_baseline();
				Logs::end_automatic_batch();
			}
		);

		Init::run_auto_updates();

		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'healthy', Table_Url_Check_Results::rows_for_batch( self::BATCH_ID )[0]['outcome'] );
	}

	/**
	 * An automatic action fetches once before and once after an accepted offer.
	 */
	public function test_cron_action_fetches_around_an_accepted_offer(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );

		Logs::begin_automatic_batch();
		$batch_id = Logs::current_batch_id();
		Logs::capture_automatic_url_baseline();
		Logs::capture_automatic_url_baseline();
		Logs::end_automatic_batch();

		$this->assertSame( self::BATCH_ID, $batch_id );
		$this->assertNull( Logs::current_batch_id() );
		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'healthy', Table_Url_Check_Results::rows_for_batch( self::BATCH_ID )[0]['outcome'] );
	}

	/**
	 * Disabled, locked, and held-only runs open a batch and do not fetch.
	 */
	public function test_automatic_batch_without_an_accepted_offer_does_not_fetch(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );

		Logs::begin_automatic_batch();
		Logs::end_automatic_batch();

		$this->assertSame( array(), $this->calls );
		$this->assertSame( array(), Table_Url_Check_Results::rows_for_batch( self::BATCH_ID ) );
		$this->assertNull( Logs::current_batch_id() );
	}

	/**
	 * A manual request shares its baseline UUID with the log batch and follows up on shutdown.
	 */
	public function test_manual_run_uses_the_baseline_uuid_and_shutdown_follow_up(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );

		Runner::capture_manual_baseline();
		$logs = new Logs();
		$logs->initialize_log_messages(
			array(
				'hook_extra' => array(
					'action' => 'update',
				),
			)
		);

		$this->assertSame( self::BATCH_ID, Logs::current_batch_id() );
		$this->assertSame( self::BATCH_ID, Runner::manual_batch_id() );

		$logs->perform_shutdown_task();
		$row = Table_Url_Check_Results::rows_for_batch( self::BATCH_ID )[0];

		$this->assertNull( Logs::current_batch_id() );
		$this->assertSame( self::BATCH_ID, $row['batch_id'] );
		$this->assertSame( 'healthy', $row['outcome'] );
		$this->assertCount( 2, $this->calls );
	}

	/**
	 * Bulk updates fetch from update.php. The plugins screen action only renders an iframe.
	 */
	public function test_bulk_baseline_runs_on_update_php_only(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		$this->allow_update( 'update_plugins', 'bulk-update-plugins' );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The bulk hook reads the current admin page.
		$GLOBALS['pagenow'] = 'plugins.php';

		Runner::capture_bulk_baseline();
		$this->assertSame( array(), $this->calls );

		MonkeyFunctions\when( 'current_user_can' )->justReturn( false );
		unset( $_REQUEST['_wpnonce'] );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The bulk hook reads the current admin page.
		$GLOBALS['pagenow'] = 'update.php';
		Runner::capture_bulk_baseline();
		$this->assertSame( array(), $this->calls );
		$this->assertNull( Runner::manual_batch_id() );

		$this->allow_update( 'update_plugins', 'bulk-update-plugins' );
		Runner::capture_bulk_baseline();

		$this->assertCount( 1, $this->calls );
		$this->assertSame( self::BATCH_ID, Runner::manual_batch_id() );
	}

	/**
	 * An unauthorized update request does not fetch, and shutdown does not follow up.
	 */
	public function test_unauthorized_manual_request_does_not_fetch(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		MonkeyFunctions\when( 'current_user_can' )->justReturn( false );

		Runner::capture_ajax_plugin_baseline();
		Runner::capture_manual_follow_up();

		$this->assertSame( array(), $this->calls );
		$this->assertNull( Runner::manual_batch_id() );
	}

	/**
	 * Individual plugin, theme, and core updates capture a baseline once authorized.
	 */
	public function test_single_and_core_updates_capture_a_baseline_when_authorized(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );
		$this->queue( $this->response( 200, 'ok' ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The single-update hook reads the current admin page.
		$GLOBALS['pagenow'] = 'update.php';
		$_REQUEST['plugin'] = 'hello.php';
		$this->allow_update( 'update_plugins', 'upgrade-plugin_hello.php' );
		Runner::capture_single_plugin_baseline();
		$this->assertCount( 1, $this->calls );

		Runner::reset_request_state();
		$this->calls       = array();
		$_REQUEST['theme'] = 'twentytwentyfour';
		$this->allow_update( 'update_themes', 'upgrade-theme_twentytwentyfour' );
		Runner::capture_single_theme_baseline();
		$this->assertCount( 1, $this->calls );

		Runner::reset_request_state();
		$this->calls = array();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The core hook reads the current admin page.
		$GLOBALS['pagenow'] = 'update-core.php';
		Runner::capture_core_baseline();
		$this->assertSame( array(), $this->calls );

		$_POST['upgrade'] = 'Update';
		$this->allow_update( 'update_core', 'upgrade-core' );
		Runner::capture_core_baseline();
		$this->assertCount( 1, $this->calls );
		$this->assertSame( self::BATCH_ID, Runner::manual_batch_id() );
	}

	/**
	 * Translation updates fetch from update-core.php after the nonce and capability pass.
	 */
	public function test_translation_update_captures_a_baseline_when_authorized(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The translation hook reads the current admin page.
		$GLOBALS['pagenow'] = 'plugins.php';
		$this->allow_update( 'update_languages', 'upgrade-translations' );

		Runner::capture_translation_baseline();
		$this->assertSame( array(), $this->calls );
		$this->assertNull( Runner::manual_batch_id() );

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The translation hook reads the current admin page.
		$GLOBALS['pagenow'] = 'update-core.php';
		MonkeyFunctions\when( 'current_user_can' )->justReturn( false );
		unset( $_REQUEST['_wpnonce'] );
		Runner::capture_translation_baseline();
		$this->assertSame( array(), $this->calls );
		$this->assertNull( Runner::manual_batch_id() );

		$this->allow_update( 'update_languages', 'upgrade-translations' );
		Runner::capture_translation_baseline();

		$this->assertCount( 1, $this->calls );
		$this->assertSame( self::BATCH_ID, Runner::manual_batch_id() );
	}

	/**
	 * A completed exact-version request replays and does not fetch again.
	 */
	public function test_exact_version_replay_does_not_fetch(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		update_option(
			'updatebee_manual_run_' . self::BATCH_ID,
			array(
				'type'       => 'plugin',
				'id'         => 'hello.php',
				'version'    => '2.0',
				'status'     => 'completed',
				'updated_at' => time(),
				'result'     => array(
					'run_id'   => self::BATCH_ID,
					'status'   => 'completed',
					'replayed' => false,
				),
			)
		);

		$result = Manual_Run::install_plugin(
			array(
				'file'       => 'hello.php',
				'version'    => '2.0',
				'request_id' => self::BATCH_ID,
			)
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['replayed'] );
		$this->assertSame( self::BATCH_ID, $result['run_id'] );
		$this->assertSame( array(), $this->calls );
	}

	/**
	 * A failed follow-up write is retried with the same fetch, then recorded as a save error.
	 */
	public function test_failed_follow_up_write_is_retried_without_another_fetch(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'before' ) );
		$this->queue( $this->response( 200, 'after' ) );
		$this->wpdb->fail_updates = 1;

		$row = $this->run_pair();

		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'healthy', $row['outcome'] );
		$this->assertSame( 200, $row['after_status'] );

		Runner::reset_request_state();
		$this->wpdb->rows         = array();
		$this->wpdb->fail_updates = 2;
		$this->calls              = array();
		$this->queue( $this->response( 200, 'before' ) );
		$this->queue( $this->response( 200, 'after' ) );

		$failed = $this->run_pair();

		$this->assertCount( 2, $this->calls );
		$this->assertSame( 'incomplete', $failed['outcome'] );
		$this->assertSame( Runner::ERROR_SAVE, $failed['after_error'] );
	}

	/**
	 * A baseline that cannot be stored is fetched once, inserted twice, then reported.
	 */
	public function test_failed_baseline_insert_is_reported_without_a_third_write(): void {
		$mail = array();
		$this->stub_failure_mail( $mail );
		$this->add_check(
			array(
				'label' => 'Home',
				'url'   => 'https://example.com/home',
			)
		);
		$this->queue( $this->response( 200, 'ok' ) );
		$this->wpdb->fail_inserts = 2;

		Runner::capture_baseline( self::BATCH_ID );
		Runner::capture_follow_up( self::BATCH_ID );

		$this->assertCount( 1, $this->calls );
		$this->assertSame( 2, $this->wpdb->inserts );
		$this->assertSame( array(), $this->wpdb->rows );
		$this->assertNotEmpty( $mail );
		$this->assertStringContainsString( 'https://example.com/home', $mail[0] );
		$this->assertStringContainsString( Runner::ERROR_SAVE, $mail[0] );
	}

	/**
	 * A follow-up that cannot record its save error does not write the result table again.
	 */
	public function test_failed_follow_up_save_is_not_written_again(): void {
		$mail = array();
		$this->stub_failure_mail( $mail );
		$this->add_check(
			array(
				'label' => 'Home',
				'url'   => 'https://example.com/home',
			)
		);
		$this->queue( $this->response( 200, 'before' ) );
		$this->queue( $this->response( 200, 'after' ) );
		$this->wpdb->fail_updates = 3;

		$row = $this->run_pair();

		$this->assertSame( 3, $this->wpdb->updates );
		$this->assertSame( 'incomplete', $row['outcome'] );
		$this->assertNull( $row['after_error'] );
		$this->assertNotEmpty( $mail );
		$this->assertStringContainsString( Runner::ERROR_SAVE, $mail[0] );
	}

	/**
	 * An AJAX update trusts _ajax_nonce when both nonce fields are present.
	 */
	public function test_ajax_baseline_reads_the_ajax_nonce_first(): void {
		$this->add_check();
		$this->queue( $this->response( 200, 'ok' ) );
		$_REQUEST['_wpnonce']    = 'form-nonce';
		$_REQUEST['_ajax_nonce'] = 'ajax-nonce';
		MonkeyFunctions\when( 'current_user_can' )->alias(
			static function ( $cap ) {
				return 'update_plugins' === $cap;
			}
		);
		MonkeyFunctions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) {
				return 'ajax-nonce' === $nonce && 'updates' === $action ? 1 : false;
			}
		);

		Runner::capture_ajax_plugin_baseline();

		$this->assertCount( 1, $this->calls );
	}

	/**
	 * Following up one batch does not fetch or change another unfinished batch.
	 */
	public function test_follow_up_does_not_touch_another_batch(): void {
		$other = '22222222-2222-4222-8222-222222222222';
		$this->add_check( array( 'url' => 'https://example.com/a' ) );
		$this->queue( $this->response( 200, 'ok' ) );
		Runner::capture_baseline( self::BATCH_ID );
		$this->wpdb->rows[] = array(
			'id'               => 99,
			'batch_id'         => $other,
			'url'              => 'https://example.com/b',
			'after_checked_at' => null,
		);
		$this->queue( $this->response( 200, 'ok' ) );

		Runner::capture_follow_up( self::BATCH_ID );

		$urls = array_column( $this->calls, 0 );
		$this->assertSame( array( 'https://example.com/a', 'https://example.com/a' ), $urls );
		$this->assertNull( $this->wpdb->rows[1]['after_checked_at'] );
		$this->assertArrayNotHasKey( 'outcome', $this->wpdb->rows[1] );
	}

	/**
	 * Manual hooks run before WordPress constructs the upgrader.
	 */
	public function test_manual_hooks_are_registered_first(): void {
		$added = array();
		MonkeyFunctions\when( 'add_action' )->alias(
			static function ( $hook, $callback, $priority = 10 ) use ( &$added ) {
				unset( $callback );
				$added[] = array( (string) $hook, (int) $priority );
				return true;
			}
		);

		( new Runner() )->run();

		$this->assertSame(
			array(
				array( 'wp_ajax_update-plugin', 0 ),
				array( 'wp_ajax_update-theme', 0 ),
				array( 'admin_action_update-selected', 0 ),
				array( 'admin_action_update-selected-themes', 0 ),
				array( 'admin_action_upgrade-plugin', 0 ),
				array( 'admin_action_upgrade-theme', 0 ),
				array( 'admin_action_do-core-upgrade', 0 ),
				array( 'admin_action_do-core-reinstall', 0 ),
				array( 'admin_action_do-translation-upgrade', 0 ),
				array( 'requests-requests.before_redirect', 0 ),
				array( 'requests-request.progress', 0 ),
				array( 'requests-requests.before_request', 0 ),
				array( 'requests-requests.before_parse', 0 ),
				array( 'http_api_curl', 0 ),
			),
			$added
		);
	}

	/**
	 * Selectors used by a check match the elements they name.
	 */
	public function test_selector_matches_classes_descendants_children_and_attributes(): void {
		$html = '<div class="recipe"><p><span class="name">Soup</span></p><a href="https://example.com/recipe">Link</a></div><b class="other">No</b>';

		$this->assertTrue( Selector::matches( $html, '.recipe' ) );
		$this->assertFalse( Selector::matches( $html, '.recipette' ) );
		$this->assertTrue( Selector::matches( $html, 'div.recipe .name' ) );
		$this->assertFalse( Selector::matches( $html, 'div > span' ) );
		$this->assertTrue( Selector::matches( $html, 'p > span' ) );
		$this->assertTrue( Selector::matches( $html, 'a[href*="recipe"]' ) );
		$this->assertTrue( Selector::matches( $html, '.missing, .other' ) );
		$this->assertSame( $this->selected_text_digest( 'Soup' ), Selector::text( $html, '.name' ) );
		$this->assertNull( Selector::matches( $html, ':not(.recipe)' ) );
		$this->assertSame( $this->selected_text_digest( 'Soup', 'Link' ), Selector::text( $html, 'a, span' ) );
		$this->assertNotSame( $this->selected_text_digest( "Soup\nLink" ), Selector::text( $html, 'a, span' ) );
		$this->assertSame( $this->selected_text_digest( 'Link' ), Selector::text( $html, 'p ~ a' ) );
		$this->assertTrue( Selector::matches( '<input type="TEXT" />', 'input[type="text"]' ) );
		$this->assertFalse( Selector::matches( '<div data-kind="TEXT">x</div>', 'div[data-kind="text"]' ) );
		$this->assertTrue( Selector::matches( '<div data-kind="TEXT">x</div>', 'div[data-kind="TEXT"]' ) );
		$this->assertTrue( Selector::matches( '<div class="recipe"><span class="name">x</span></div>', ".recipe\x0C.name" ) );
		$this->assertTrue( Selector::matches( '<div class="a b">x</div>', '.a' ) );
		$this->assertFalse( Selector::matches( '<div class="a' . "\x0B" . 'b">x</div>', '.a' ) );
		$this->assertTrue( Selector::matches( '<div class="' . "a\u{00A0}b" . '">x</div>', '.a' . "\u{00A0}" . 'b' ) );
		$this->assertFalse( Selector::matches( $html, 'a ~ p' ) );
		$this->assertNull( Selector::matches( $html, '.recipe,' ) );
		$this->assertTrue( Selector::matches( $html, '.recipe, .other' ) );
		$this->assertTrue( Selector::matches( '<div id="foo">x</div>', '#foo#foo' ) );
		$this->assertFalse( Selector::matches( '<div id="b">x</div>', '#a#b' ) );
	}

	/**
	 * A redirect hop receives only the time left in the current request.
	 */
	public function test_redirect_hop_keeps_the_request_deadline(): void {
		$deadline = new \ReflectionProperty( Runner::class, 'request_deadline' );
		$deadline->setValue( null, 1005.0 );
		Runner::set_clock(
			static function () {
				return 1002.0;
			}
		);
		$options  = array( 'timeout' => 5.0 );
		$location = 'https://example.com/next';
		$headers  = array();
		$data     = array();
		Runner::limit_redirect_hop( $location, $headers, $data, $options );
		$this->assertSame( 3.0, $options['timeout'] );

		$deadline->setValue( null, 1000.0 );
		$this->expectException( \RuntimeException::class );
		Runner::limit_redirect_hop( $location, $headers, $data, $options );
	}

	/**
	 * Allow one capability and nonce action for a manual baseline hook.
	 *
	 * @param string $capability   Capability the request must have.
	 * @param string $nonce_action Nonce action bound to the request.
	 */
	private function allow_update( string $capability, string $nonce_action ): void {
		$_REQUEST['_wpnonce'] = 'test-nonce';
		MonkeyFunctions\when( 'current_user_can' )->alias(
			static function ( $cap ) use ( $capability ) {
				return $cap === $capability;
			}
		);
		MonkeyFunctions\when( 'wp_verify_nonce' )->alias(
			static function ( $nonce, $action ) use ( $nonce_action ) {
				return 'test-nonce' === $nonce && $action === $nonce_action ? 1 : false;
			}
		);
	}

	/**
	 * Queue one transport response.
	 *
	 * @param array<string, mixed>|\WP_Error $response Response or error.
	 */
	private function queue( $response ): void {
		$this->responses[] = $response;
	}

	/**
	 * Run both passes and return the first result row.
	 *
	 * @return array<string, mixed>
	 */
	private function run_pair(): array {
		$rows = $this->run_all();

		return $rows[0];
	}

	/**
	 * Run both passes and return every result row.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function run_all(): array {
		Runner::capture_baseline( self::BATCH_ID );
		Runner::capture_follow_up( self::BATCH_ID );

		return Table_Url_Check_Results::rows_for_batch( self::BATCH_ID );
	}

	/**
	 * Add one URL check to the list double.
	 *
	 * @param array<string, mixed> $overrides Column overrides.
	 */
	private function add_check( array $overrides = array() ): void {
		$this->wpdb->checks[] = array_merge(
			array(
				'id'                  => count( $this->wpdb->checks ) + 1,
				'url'                 => 'https://example.com/health',
				'enabled'             => 1,
				'label'               => '',
				'required_phrase'     => '',
				'css_selector'        => '',
				'status_code'         => null,
				'exact_body'          => 0,
				'exact_selected_text' => 0,
			),
			$overrides
		);
	}

	/**
	 * Build one HTTP response.
	 *
	 * @param int                  $code    Final status.
	 * @param string               $body    Response body.
	 * @param string|null          $url     Final URL, or null to leave it unset.
	 * @param array<string, mixed> $headers Response headers.
	 * @return array<string, mixed>
	 */
	private function response( int $code, string $body, ?string $url = null, array $headers = array() ): array {
		$payload = array(
			'response' => array(
				'code'    => $code,
				'message' => 'OK',
			),
			'body'     => $body,
			'headers'  => $headers,
		);
		if ( null !== $url ) {
			$payload['url'] = $url;
		}

		return $payload;
	}

	/**
	 * Digest of ordered selected-text values, matching Selector::text().
	 *
	 * @param string ...$parts Trimmed text of each matched element.
	 * @return string
	 */
	private function selected_text_digest( string ...$parts ): string {
		$hash = hash_init( 'sha256' );
		foreach ( $parts as $part ) {
			hash_update( $hash, pack( 'N', strlen( $part ) ) . $part );
		}

		return hash_final( $hash );
	}

	/**
	 * Record the failure card so an unrecorded URL can be asserted.
	 *
	 * @param array<int, string> $mail Mail bodies, filled by reference.
	 */
	private function stub_failure_mail( array &$mail ): void {
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $option, $fallback = false ) {
				if ( 'updatebee_url_check_notices' === $option ) {
					return array(
						'failure_recipients' => array( 'ops@example.com' ),
					);
				}

				return $fallback;
			}
		);
		MonkeyFunctions\when( 'esc_html' )->returnArg( 1 );
		MonkeyFunctions\when( 'sanitize_text_field' )->returnArg( 1 );
		MonkeyFunctions\when( 'get_bloginfo' )->justReturn( 'Example' );
		MonkeyFunctions\when( 'wp_mail' )->alias(
			static function ( $to, $subject, $body ) use ( &$mail ) {
				unset( $to, $subject );
				$mail[] = (string) $body;
				return true;
			}
		);
	}

	/**
	 * Stub the helpers the runner and the log batch share.
	 */
	private function stub_wordpress(): void {
		MonkeyFunctions\when( 'esc_url_raw' )->returnArg( 1 );
		MonkeyFunctions\when( 'wp_strip_all_tags' )->alias(
			static function ( $text ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- Test double for wp_strip_all_tags().
				return is_string( $text ) ? strip_tags( $text ) : '';
			}
		);
		MonkeyFunctions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/tools.php?page=updatebee' );
		MonkeyFunctions\when( 'is_multisite' )->justReturn( false );
		MonkeyFunctions\when( 'sanitize_title' )->returnArg( 1 );
		MonkeyFunctions\when( 'add_query_arg' )->returnArg( 2 );
		MonkeyFunctions\when( 'absint' )->alias(
			static function ( $value ) {
				return abs( (int) $value );
			}
		);
		MonkeyFunctions\when( 'current_time' )->justReturn( '2026-12-02 20:00:00' );
		MonkeyFunctions\when( 'wp_generate_uuid4' )->justReturn( self::BATCH_ID );
		MonkeyFunctions\when( 'wp_is_uuid' )->alias(
			static function ( $uuid, $version = null ) {
				unset( $version );

				return is_string( $uuid ) && 1 === preg_match(
					'/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
					$uuid
				);
			}
		);
		MonkeyFunctions\when( 'wp_cache_delete' )->justReturn( true );
		MonkeyFunctions\when( 'wp_json_encode' )->alias(
			static function ( $data ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Test double for wp_json_encode().
				$encoded = json_encode( $data );
				return is_string( $encoded ) ? $encoded : '';
			}
		);

		$options = array();
		MonkeyFunctions\when( 'get_option' )->alias(
			static function ( $option, $fallback = false ) use ( &$options ) {
				return $options[ $option ] ?? $fallback;
			}
		);
		MonkeyFunctions\when( 'add_option' )->alias(
			static function ( $option, $value = '' ) use ( &$options ) {
				if ( array_key_exists( $option, $options ) ) {
					return false;
				}

				$options[ $option ] = $value;
				return true;
			}
		);
		MonkeyFunctions\when( 'update_option' )->alias(
			static function ( $option, $value ) use ( &$options ) {
				$options[ $option ] = $value;
				return true;
			}
		);
	}

	/**
	 * Stub wp_safe_remote_get() with the queued responses.
	 */
	private function stub_http(): void {
		MonkeyFunctions\when( 'wp_safe_remote_get' )->alias(
			function ( $url, $args = array() ) {
				$this->calls[] = array( (string) $url, is_array( $args ) ? $args : array() );
				$duration      = array_shift( $this->durations );
				$this->spent  += is_int( $duration ) || is_float( $duration ) ? (float) $duration : 0.0;
				$response      = array_shift( $this->responses );

				return null === $response ? new \WP_Error( 'http_request_failed', 'missing response' ) : $response;
			}
		);
	}

	/**
	 * Forget log rows left in memory by another test in this process.
	 */
	private function clear_log_updates(): void {
		$property = new \ReflectionProperty( Logs::class, 'current_updates' );
		$property->setValue( null, array() );
	}

	/**
	 * Database double that stores checks and result rows in memory.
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
			 * Id assigned to the next insert.
			 *
			 * @var int
			 */
			public $insert_id = 0;

			/**
			 * How many upcoming updates should fail before a write succeeds.
			 *
			 * @var int
			 */
			public $fail_updates = 0;

			/**
			 * How many upcoming inserts should fail before a write succeeds.
			 *
			 * @var int
			 */
			public $fail_inserts = 0;

			/**
			 * Inserts attempted, including the ones that failed.
			 *
			 * @var int
			 */
			public $inserts = 0;

			/**
			 * Updates attempted, including the ones that failed.
			 *
			 * @var int
			 */
			public $updates = 0;

			/**
			 * URL check rows.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public $checks = array();

			/**
			 * Result rows.
			 *
			 * @var array<int, array<string, mixed>>
			 */
			public $rows = array();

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
			 * Return check rows or result rows based on the table in the query.
			 *
			 * @param string $query Query.
			 * @return array<int, array<string, mixed>>
			 */
			public function get_results( $query ) {
				if ( ! is_string( $query ) ) {
					return array();
				}

				if ( str_contains( $query, 'url_check_results' ) ) {
					if ( 1 !== preg_match( "/`batch_id` = '([^']+)'/", $query, $matches ) ) {
						return array();
					}

					$batch = $matches[1];
					return array_values(
						array_filter(
							$this->rows,
							static function ( $row ) use ( $batch ) {
								return is_array( $row ) && isset( $row['batch_id'] ) && (string) $row['batch_id'] === $batch;
							}
						)
					);
				}

				if ( str_contains( $query, 'url_checks' ) ) {
					return $this->checks;
				}

				return array();
			}

			/**
			 * Store a result row.
			 *
			 * @param string               $table  Table name.
			 * @param array<string, mixed> $data   Column values.
			 * @param array<int, string>   $format Formats.
			 * @return int
			 */
			public function insert( $table, $data, $format = null ) {
				unset( $table, $format );

				++$this->inserts;
				if ( $this->fail_inserts > 0 ) {
					--$this->fail_inserts;
					return false;
				}

				++$this->insert_id;
				$data['id']   = $this->insert_id;
				$this->rows[] = $data;

				return 1;
			}

			/**
			 * Merge a follow-up into the stored row.
			 *
			 * @param string               $table        Table name.
			 * @param array<string, mixed> $data         Column values.
			 * @param array<string, mixed> $where        Where clause.
			 * @param array<int, string>   $format       Formats.
			 * @param array<int, string>   $where_format Where formats.
			 * @return int
			 */
			public function update( $table, $data, $where, $format = null, $where_format = null ) {
				unset( $table, $format, $where_format );

				++$this->updates;
				if ( $this->fail_updates > 0 ) {
					--$this->fail_updates;
					return false;
				}

				$id = isset( $where['id'] ) ? (int) $where['id'] : 0;
				foreach ( $this->rows as $index => $row ) {
					if ( (int) $row['id'] === $id ) {
						$this->rows[ $index ] = array_merge( $row, $data );
						return 1;
					}
				}

				return 0;
			}
		};
	}
}
