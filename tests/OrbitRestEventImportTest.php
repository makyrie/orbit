<?php
/**
 * Tests for the event import REST endpoint (Orbit_REST_Event_Import).
 *
 * POST /orbit/v1/event-import reads a pasted event page and returns values to
 * prefill the New Activity form. It never creates or saves anything.
 *
 * No real network access: DNS goes through the fetcher's injectable resolver
 * and HTTP through the pre_http_request filter.
 *
 * @package Orbit
 */

class OrbitRestEventImportTest extends WP_UnitTestCase {

	const ROUTE = '/orbit/v1/event-import';

	/** @var string Address every test hostname resolves to unless overridden. */
	const PUBLIC_IP = '93.184.216.34';

	/** @var int Poster (administrator role has orbit_create_activity). */
	private static $poster_id;

	/** @var int Logged-in user without poster capability. */
	private static $subscriber_id;

	/** @var array[] HTTP requests the code under test tried to make. */
	private $requests = array();

	/** @var array|null Canned response for any URL without its own entry in $responses. */
	private $next_response = null;

	/** @var array[] Canned responses keyed by exact request URL. */
	private $responses = array();

	public static function wpSetUpBeforeClass( $factory ) {
		self::$poster_id     = $factory->user->create( array( 'role' => 'administrator' ) );
		self::$subscriber_id = $factory->user->create( array( 'role' => 'subscriber' ) );
	}

	public function set_up() {
		parent::set_up();

		global $wp_rest_server;
		$wp_rest_server = new WP_REST_Server();
		do_action( 'rest_api_init' );

		$this->requests      = array();
		$this->next_response = null;
		$this->responses     = array();

		Orbit_Event_Import_Fetcher::set_resolver(
			function ( $host ) {
				if ( 'internal.example.com' === $host ) {
					return array( '10.0.0.5' );
				}
				return array( self::PUBLIC_IP );
			}
		);

		add_filter( 'pre_http_request', array( $this, 'mock_http' ), 10, 3 );
	}

	public function tear_down() {
		global $wp_rest_server;

		remove_filter( 'pre_http_request', array( $this, 'mock_http' ), 10 );
		Orbit_Event_Import_Fetcher::reset();

		$wp_rest_server = null;
		wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Record each outgoing request and answer with the canned response.
	 */
	public function mock_http( $pre, $args, $url ) {
		$this->requests[] = $url;

		if ( isset( $this->responses[ $url ] ) ) {
			return $this->responses[ $url ];
		}

		if ( null === $this->next_response ) {
			return new WP_Error( 'http_request_failed', 'No canned response.' );
		}

		return $this->next_response;
	}

	/**
	 * Build a canned HTTP response.
	 */
	private function http_response( $code, $body = '', $headers = array() ) {
		return array(
			'headers'  => $headers,
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	/**
	 * Dispatch an import request as a given user (or anonymous).
	 */
	private function dispatch( $params, $user_id = null ) {
		wp_set_current_user( $user_id ? (int) $user_id : 0 );

		$request = new WP_REST_Request( 'POST', self::ROUTE );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Response body as the browser sees it: JSON-encoded, then decoded.
	 */
	private function json( $response ) {
		return json_decode( wp_json_encode( $response->get_data() ), true );
	}

	private function fixture( $name ) {
		return file_get_contents( __DIR__ . '/fixtures/event-import/' . $name );
	}

	public function test_logged_out_request_is_rejected() {
		$response = $this->dispatch( array( 'url' => 'https://events.example.com/e/1' ) );

		$this->assertSame( 401, $response->get_status() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_user_without_poster_capability_is_rejected() {
		$response = $this->dispatch( array( 'url' => 'https://events.example.com/e/1' ), self::$subscriber_id );

		$this->assertSame( 403, $response->get_status() );
		$this->assertSame( array(), $this->requests );
	}

	public function test_missing_url_is_a_bad_request() {
		$response = $this->dispatch( array(), self::$poster_id );

		$this->assertSame( 400, $response->get_status() );
	}

	public function test_event_page_returns_prefill_and_the_pasted_link() {
		$this->next_response = $this->http_response(
			200,
			$this->fixture( 'luma-event.html' ),
			array( 'content-type' => 'text/html; charset=utf-8' )
		);

		$response = $this->dispatch( array( 'url' => 'https://events.example.com/spring-maker' ), self::$poster_id );
		$data     = $this->json( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertTrue( $data['found'] );
		$this->assertSame( 'ok', $data['reason'] );
		$this->assertSame( 'Spring Maker Meetup', $data['prefill']['title'] );
		$this->assertSame( '2026-05-23T09:00', $data['prefill']['date_time'] );
		$this->assertSame( 'Harbor Workshop', $data['prefill']['location_name'] );
		$this->assertSame( '12 Quay Street, Yokohama, Kanagawa, 231-0001, JP', $data['prefill']['location_address'] );
		$this->assertStringContainsString( 'Bring something you made.', $data['prefill']['description'] );
		$this->assertSame( 'https://events.example.com/spring-maker', $data['prefill']['url'] );
		$this->assertSame( array(), $data['notes'] );
	}

	public function test_private_address_is_never_fetched_and_link_is_not_returned() {
		$response = $this->dispatch( array( 'url' => 'http://internal.example.com/admin' ), self::$poster_id );
		$data     = $this->json( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $data['found'] );
		$this->assertSame( 'invalid_url', $data['reason'] );
		$this->assertArrayNotHasKey( 'url', $data['prefill'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_page_without_event_data_returns_link_and_page_title() {
		$this->next_response = $this->http_response(
			200,
			$this->fixture( 'venue-page.html' ),
			array( 'content-type' => 'text/html' )
		);

		$response = $this->dispatch( array( 'url' => 'https://venue.example.com/' ), self::$poster_id );
		$data     = $this->json( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $data['found'] );
		$this->assertSame( 'no_event_data', $data['reason'] );
		$this->assertNotEmpty( $data['prefill']['title'] );
		$this->assertSame( 'https://venue.example.com/', $data['prefill']['url'] );
	}

	public function test_login_redirect_returns_link_so_the_poster_can_continue() {
		$this->next_response = $this->http_response(
			302,
			'',
			array( 'location' => 'https://members.example.com/login?next=/e/9' )
		);

		$response = $this->dispatch( array( 'url' => 'https://members.example.com/e/9' ), self::$poster_id );
		$data     = $this->json( $response );

		$this->assertSame( 200, $response->get_status() );
		$this->assertFalse( $data['found'] );
		$this->assertSame( 'login_required', $data['reason'] );
		$this->assertSame( 'https://members.example.com/e/9', $data['prefill']['url'] );
	}

	public function test_twenty_first_import_in_an_hour_is_rate_limited_without_fetching() {
		for ( $i = 0; $i < 20; $i++ ) {
			$this->dispatch( array( 'url' => 'http://internal.example.com/' ), self::$poster_id );
		}

		$this->next_response = $this->http_response( 200, $this->fixture( 'luma-event.html' ), array( 'content-type' => 'text/html' ) );

		$response = $this->dispatch( array( 'url' => 'https://events.example.com/spring-maker' ), self::$poster_id );

		$this->assertSame( 429, $response->get_status() );
		$this->assertSame( 'rate_limited', $response->get_data()['code'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_import_creates_no_activity_or_post() {
		global $wpdb;

		$activities_before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}" . ORBIT_TABLE_ACTIVITIES );
		$posts_before      = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" );

		$this->next_response = $this->http_response( 200, $this->fixture( 'luma-event.html' ), array( 'content-type' => 'text/html' ) );
		$this->dispatch( array( 'url' => 'https://events.example.com/spring-maker' ), self::$poster_id );

		$this->assertSame( $activities_before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}" . ORBIT_TABLE_ACTIVITIES ) );
		$this->assertSame( $posts_before, (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts}" ) );
	}

	public function test_response_never_echoes_fetched_html_or_resolved_address() {
		$this->next_response = $this->http_response( 200, $this->fixture( 'luma-event.html' ), array( 'content-type' => 'text/html' ) );

		$response = $this->dispatch( array( 'url' => 'https://events.example.com/spring-maker' ), self::$poster_id );
		$json     = wp_json_encode( $response->get_data() );

		$this->assertStringNotContainsString( '__NEXT_DATA__', $json );
		$this->assertStringNotContainsString( '<script', $json );
		$this->assertStringNotContainsString( self::PUBLIC_IP, $json );
	}

	/**
	 * Luma invite links (?tk=…) serve a noindex page without event data; the
	 * same address without its query serves the public page that has it.
	 */
	public function test_link_with_query_and_no_event_data_retries_without_the_query() {
		$this->responses['https://events.example.com/spring-maker?tk=Secret123'] = $this->http_response( 200, $this->fixture( 'venue-page.html' ), array( 'content-type' => 'text/html' ) );
		$this->responses['https://events.example.com/spring-maker']              = $this->http_response( 200, $this->fixture( 'luma-event.html' ), array( 'content-type' => 'text/html' ) );

		$data = $this->json( $this->dispatch( array( 'url' => 'https://events.example.com/spring-maker?tk=Secret123' ), self::$poster_id ) );

		$this->assertTrue( $data['found'] );
		$this->assertSame( 'ok', $data['reason'] );
		$this->assertSame( 'Spring Maker Meetup', $data['prefill']['title'] );
		$this->assertSame( 'https://events.example.com/spring-maker', $data['prefill']['url'], 'The invite token must not reach the Link field.' );
		$this->assertContains( 'link_query_removed', $data['notes'] );
		$this->assertStringNotContainsString( 'Secret123', wp_json_encode( $data ) );
		$this->assertCount( 2, $this->requests );
	}

	public function test_retry_that_also_finds_nothing_keeps_the_pasted_link() {
		$this->next_response = $this->http_response( 200, $this->fixture( 'venue-page.html' ), array( 'content-type' => 'text/html' ) );

		$data = $this->json( $this->dispatch( array( 'url' => 'https://venue.example.com/page?id=7' ), self::$poster_id ) );

		$this->assertSame( 'no_event_data', $data['reason'] );
		$this->assertSame( 'https://venue.example.com/page?id=7', $data['prefill']['url'] );
		$this->assertNotContains( 'link_query_removed', $data['notes'] );
		$this->assertCount( 2, $this->requests );
	}

	public function test_link_whose_page_has_event_data_is_fetched_once_and_kept_as_pasted() {
		$this->next_response = $this->http_response( 200, $this->fixture( 'luma-event.html' ), array( 'content-type' => 'text/html' ) );

		$data = $this->json( $this->dispatch( array( 'url' => 'https://events.example.com/spring-maker?utm_source=x' ), self::$poster_id ) );

		$this->assertSame( 'ok', $data['reason'] );
		$this->assertSame( 'https://events.example.com/spring-maker?utm_source=x', $data['prefill']['url'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_failed_fetch_is_not_retried() {
		$this->next_response = $this->http_response( 403, 'Forbidden', array( 'content-type' => 'text/html' ) );

		$data = $this->json( $this->dispatch( array( 'url' => 'https://events.example.com/e?tk=abc' ), self::$poster_id ) );

		$this->assertSame( 'blocked', $data['reason'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_retry_shares_the_first_fetch_time_budget() {
		$now = 1000.0;
		Orbit_Event_Import_Fetcher::set_clock(
			function () use ( &$now ) {
				return $now;
			}
		);
		$this->next_response = $this->http_response( 200, $this->fixture( 'venue-page.html' ), array( 'content-type' => 'text/html' ) );

		// The first fetch takes longer than the whole budget.
		add_filter(
			'pre_http_request',
			function ( $pre ) use ( &$now ) {
				$now += Orbit_Event_Import_Fetcher::TIME_BUDGET + 1;
				return $pre;
			},
			5
		);

		$data = $this->json( $this->dispatch( array( 'url' => 'https://venue.example.com/page?tk=abc' ), self::$poster_id ) );

		$this->assertSame( 'no_event_data', $data['reason'] );
		$this->assertCount( 1, $this->requests, 'No retry once the shared budget is spent.' );
	}
}
