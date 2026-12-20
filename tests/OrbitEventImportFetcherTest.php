<?php
/**
 * Tests for the event import page fetcher (Orbit_Event_Import_Fetcher).
 *
 * No real network access: HTTP is mocked through the pre_http_request filter,
 * DNS through the injectable resolver, and the time budget through an
 * injectable clock.
 *
 * @package Orbit
 */

require_once dirname( __DIR__ ) . '/includes/class-orbit-event-import-fetcher.php';

class OrbitEventImportFetcherTest extends WP_UnitTestCase {

	/** @var array[] Every mocked HTTP request: url and args. */
	private $requests = array();

	/** @var array<string, array|callable> Mock responses keyed by URL. */
	private $routes = array();

	/** @var bool[] Whether the pinning hook was attached during each mocked request. */
	private $hook_attached = array();

	/** @var array[] cURL option sets the fetcher tried to apply, one per mocked request. */
	private $applied_options = array();

	/** @var array<string, string[]> DNS answers keyed by host. */
	private $dns = array();

	/** @var string[] Hosts the resolver was asked about. */
	private $resolved = array();

	/** @var float Clock value returned to the fetcher. */
	private $now = 1000.0;

	public function set_up() {
		parent::set_up();

		$this->requests        = array();
		$this->routes          = array();
		$this->hook_attached   = array();
		$this->applied_options = array();
		$this->dns             = array();
		$this->resolved        = array();
		$this->now             = 1000.0;

		Orbit_Event_Import_Fetcher::set_resolver(
			function ( $host ) {
				$this->resolved[] = $host;
				return isset( $this->dns[ $host ] ) ? $this->dns[ $host ] : array( '93.184.216.34' );
			}
		);
		Orbit_Event_Import_Fetcher::set_clock(
			function () {
				return $this->now;
			}
		);
		Orbit_Event_Import_Fetcher::set_curl_applier(
			function ( $handle, $options ) {
				$this->applied_options[] = $options;
			}
		);

		add_filter( 'pre_http_request', array( $this, 'mock_http' ), 10, 3 );
	}

	public function tear_down() {
		remove_filter( 'pre_http_request', array( $this, 'mock_http' ), 10 );
		Orbit_Event_Import_Fetcher::reset();

		parent::tear_down();
	}

	/**
	 * Mocked transport. Fires the cURL hook the way the real transport would,
	 * then returns the route registered for the URL.
	 *
	 * @param false|array|WP_Error $pre  Preemptive value.
	 * @param array                $args Request args.
	 * @param string               $url  Request URL.
	 * @return array|WP_Error
	 */
	public function mock_http( $pre, $args, $url ) {
		$this->requests[]      = array(
			'url'  => $url,
			'args' => $args,
		);
		$this->hook_attached[] = (bool) has_action( 'http_api_curl' );

		$handle = null;
		do_action_ref_array( 'http_api_curl', array( &$handle, $args, $url ) );

		if ( ! isset( $this->routes[ $url ] ) ) {
			return new WP_Error( 'http_request_failed', 'No route for ' . $url );
		}

		$route = $this->routes[ $url ];

		return is_callable( $route ) ? $route() : $route;
	}

	/**
	 * Build a mock HTTP response.
	 */
	private function response( $code, $body = '', array $headers = array() ) {
		return array(
			'headers'  => array_merge( array( 'content-type' => 'text/html; charset=UTF-8' ), $headers ),
			'body'     => $body,
			'response' => array(
				'code'    => $code,
				'message' => '',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}

	private function redirect( $location, $code = 302 ) {
		return $this->response( $code, '', array( 'location' => $location ) );
	}

	// -------------------------------------------------------------------
	// Shape checks: nothing is resolved or requested.
	// -------------------------------------------------------------------

	public function shape_rejections() {
		$long = 'https://example.com/' . str_repeat( 'a', 2040 );

		return array(
			'ipv4 loopback'      => array( 'http://127.0.0.1/' ),
			'metadata address'   => array( 'http://169.254.169.254/' ),
			'private ipv4'       => array( 'http://10.0.0.5/' ),
			'ipv6 loopback'      => array( 'http://[::1]/' ),
			'decimal ip'         => array( 'http://2130706433/' ),
			'hex ip'             => array( 'http://0x7f.0.0.1/' ),
			'octal ip'           => array( 'http://0177.0.0.1/' ),
			'file scheme'        => array( 'file:///etc/passwd' ),
			'ftp scheme'         => array( 'ftp://example.com/file' ),
			'gopher scheme'      => array( 'gopher://example.com/' ),
			'userinfo'           => array( 'https://user:pass@example.com/' ),
			'non-default port'   => array( 'https://example.com:8080/' ),
			'over 2048 chars'    => array( $long ),
			'localhost'          => array( 'http://localhost/' ),
			'dot local'          => array( 'http://printer.local/' ),
			'dot localhost'      => array( 'http://app.localhost/' ),
			'dot internal'       => array( 'http://metadata.internal/' ),
			'trailing dot host'  => array( 'https://example.com./' ),
		);
	}

	/**
	 * @dataProvider shape_rejections
	 */
	public function test_unsafe_url_shapes_are_rejected_without_any_lookup_or_request( $url ) {
		$result = Orbit_Event_Import_Fetcher::fetch( $url );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertSame( array(), $this->resolved );
		$this->assertSame( array(), $this->requests );
	}

	public function test_the_sites_own_host_is_rejected() {
		$own_host = wp_parse_url( home_url(), PHP_URL_HOST );

		$result = Orbit_Event_Import_Fetcher::fetch( 'http://' . $own_host . '/some-page/' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertSame( array(), $this->requests );
	}

	// -------------------------------------------------------------------
	// DNS vetting.
	// -------------------------------------------------------------------

	public function test_hostname_resolving_to_a_private_a_record_is_rejected() {
		$this->dns['sneaky.example.com'] = array( '10.0.0.5' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://sneaky.example.com/' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_hostname_with_public_a_and_private_aaaa_record_is_rejected() {
		$this->dns['mixed.example.com'] = array( '93.184.216.34', 'fd00::1' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://mixed.example.com/' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertSame( array(), $this->requests );
	}

	public function denylisted_addresses() {
		return array(
			'cgnat'              => array( '100.64.1.1' ),
			'ietf protocol'      => array( '192.0.0.8' ),
			'benchmarking'       => array( '198.18.0.1' ),
			'this network'       => array( '0.1.2.3' ),
			'documentation'      => array( '203.0.113.9' ),
			'multicast'          => array( '224.0.0.1' ),
			'reserved'           => array( '240.0.0.1' ),
			'link local'         => array( '169.254.10.10' ),
			'ipv4-mapped'        => array( '::ffff:10.0.0.1' ),
			'nat64'              => array( '64:ff9b::a00:1' ),
			'unique local'       => array( 'fd00::1' ),
			'ipv6 link local'    => array( 'fe80::1' ),
			'6to4 loopback'      => array( '2002:7f00:1::' ),
			'teredo'             => array( '2001:0:4136:e378:8000:63bf:3fff:fdd2' ),
			'ipv6 documentation' => array( '2001:db8::1' ),
			'ipv6 unspecified'   => array( '::' ),
			'ipv6 loopback'      => array( '::1' ),
		);
	}

	/**
	 * @dataProvider denylisted_addresses
	 */
	public function test_hostname_resolving_into_a_denylisted_range_is_rejected( $address ) {
		$this->dns['range.example.com'] = array( $address );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://range.example.com/' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertSame( array(), $this->requests );
	}

	public function test_hostname_with_no_records_is_rejected() {
		$this->dns['nowhere.example.com'] = array();

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://nowhere.example.com/' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertSame( array(), $this->requests );
	}

	// -------------------------------------------------------------------
	// Transport and proxy.
	// -------------------------------------------------------------------

	/**
	 * Defining the proxy constants is permanent for the process, so this runs alone.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_a_configured_proxy_fails_closed_without_a_request() {
		define( 'WP_PROXY_HOST', 'proxy.example.net' );
		define( 'WP_PROXY_PORT', '3128' );

		$this->routes['https://events.example.com/'] = $this->response( 200, '<html></html>' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
		$this->assertSame( array(), $this->requests );
	}

	// -------------------------------------------------------------------
	// Request shape and response limits.
	// -------------------------------------------------------------------

	public function test_request_arguments_follow_the_fetch_rules() {
		$this->routes['https://events.example.com/e'] = $this->response( 200, '<html>ok</html>' );

		Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );

		$this->assertCount( 1, $this->requests );
		$args = $this->requests[0]['args'];

		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 1048577, $args['limit_response_size'] );
		$this->assertFalse( $args['decompress'] );
		$this->assertTrue( $args['sslverify'] );
		$this->assertSame( 'identity', $args['headers']['Accept-Encoding'] );
		$this->assertStringContainsString( 'Perihelion', $args['user-agent'] );
		$this->assertEmpty( $args['cookies'] );
		$this->assertLessThanOrEqual( 8, $args['timeout'] );
		$this->assertGreaterThan( 0, $args['timeout'] );
	}

	public function test_a_successful_fetch_returns_body_final_url_and_charset() {
		$html = '<html><head><title>Hi</title></head><body>Hello</body></html>';
		$this->routes['https://events.example.com/e'] = $this->response( 200, $html, array( 'content-type' => 'text/html; charset=ISO-8859-1' ) );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );

		$this->assertSame( 'ok', $result['reason'] );
		$this->assertSame( $html, $result['body'] );
		$this->assertSame( 'https://events.example.com/e', $result['final_url'] );
		$this->assertSame( 'ISO-8859-1', $result['charset'] );
	}

	public function test_a_body_that_reaches_the_cap_is_fetch_failed() {
		$this->routes['https://events.example.com/big'] = $this->response( 200, str_repeat( 'a', 1048577 ) );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/big' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
	}

	public function test_a_body_of_exactly_one_megabyte_is_accepted() {
		$this->routes['https://events.example.com/edge'] = $this->response( 200, str_repeat( 'a', 1048576 ) );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/edge' );

		$this->assertSame( 'ok', $result['reason'] );
	}

	public function test_a_compressed_response_is_fetch_failed() {
		$this->routes['https://events.example.com/gz'] = $this->response( 200, 'x', array( 'content-encoding' => 'gzip' ) );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/gz' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
	}

	public function test_a_pdf_response_is_fetch_failed() {
		$this->routes['https://events.example.com/doc'] = $this->response( 200, '%PDF-1.4', array( 'content-type' => 'application/pdf' ) );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/doc' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
	}

	public function test_a_transport_error_is_fetch_failed_without_leaking_its_message() {
		$this->routes['https://events.example.com/err'] = new WP_Error( 'http_request_failed', 'cURL error 7: connect to 10.1.2.3 refused' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/err' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
		$this->assertStringNotContainsString( '10.1.2.3', wp_json_encode( $result ) );
	}

	// -------------------------------------------------------------------
	// cURL options and pinning.
	// -------------------------------------------------------------------

	public function test_curl_options_pin_the_vetted_address_and_lock_down_curl() {
		$options = Orbit_Event_Import_Fetcher::build_curl_options( 'events.example.com', 443, '93.184.216.34', 4500 );

		$this->assertSame( array( 'events.example.com:443:93.184.216.34' ), $options[ CURLOPT_RESOLVE ] );
		$this->assertSame( 'identity', $options[ CURLOPT_ENCODING ] );
		$this->assertSame( '', $options[ CURLOPT_PROXY ] );
		$this->assertFalse( $options[ CURLOPT_FOLLOWLOCATION ] );
		$this->assertSame( 1048576, $options[ CURLOPT_MAXFILESIZE ] );
		$this->assertSame( 4500, $options[ CURLOPT_TIMEOUT_MS ] );

		if ( defined( 'CURLOPT_PROTOCOLS_STR' ) ) {
			$this->assertSame( 'http,https', $options[ CURLOPT_PROTOCOLS_STR ] );
			$this->assertSame( 'http,https', $options[ CURLOPT_REDIR_PROTOCOLS_STR ] );
		} else {
			$this->assertSame( CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[ CURLOPT_PROTOCOLS ] );
			$this->assertSame( CURLPROTO_HTTP | CURLPROTO_HTTPS, $options[ CURLOPT_REDIR_PROTOCOLS ] );
		}
	}

	public function test_curl_options_bracket_ipv6_addresses() {
		$options = Orbit_Event_Import_Fetcher::build_curl_options( 'events.example.com', 80, '2606:2800:220:1::1', 1000 );

		$this->assertSame( array( 'events.example.com:80:[2606:2800:220:1::1]' ), $options[ CURLOPT_RESOLVE ] );
	}

	public function test_each_hop_is_pinned_to_its_own_vetted_address() {
		$this->dns['one.example.com'] = array( '93.184.216.34' );
		$this->dns['two.example.com'] = array( '151.101.1.69' );
		$this->routes['http://one.example.com/']  = $this->redirect( 'https://one.example.com/secure' );
		$this->routes['https://one.example.com/secure'] = $this->redirect( 'https://two.example.com/final' );
		$this->routes['https://two.example.com/final']  = $this->response( 200, '<html>done</html>' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'http://one.example.com/' );

		$this->assertSame( 'ok', $result['reason'] );
		$this->assertSame( 'https://two.example.com/final', $result['final_url'] );
		$this->assertCount( 3, $this->applied_options );
		$this->assertSame( array( 'one.example.com:80:93.184.216.34' ), $this->applied_options[0][ CURLOPT_RESOLVE ] );
		$this->assertSame( array( 'one.example.com:443:93.184.216.34' ), $this->applied_options[1][ CURLOPT_RESOLVE ] );
		$this->assertSame( array( 'two.example.com:443:151.101.1.69' ), $this->applied_options[2][ CURLOPT_RESOLVE ] );
	}

	public function test_the_pinning_hook_is_attached_during_a_request_and_removed_after_success() {
		$this->routes['https://events.example.com/e'] = $this->response( 200, '<html></html>' );

		Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );

		$this->assertSame( array( true ), $this->hook_attached );
		$this->assertFalse( has_action( 'http_api_curl' ) );
	}

	public function test_the_pinning_hook_is_removed_after_a_failed_request() {
		$this->routes['https://events.example.com/e'] = new WP_Error( 'http_request_failed', 'boom' );

		Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );

		$this->assertSame( array( true ), $this->hook_attached );
		$this->assertFalse( has_action( 'http_api_curl' ) );
	}

	public function test_the_pinning_hook_is_removed_when_the_request_throws() {
		$this->routes['https://events.example.com/e'] = function () {
			throw new RuntimeException( 'transport exploded' );
		};

		try {
			Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );
		} catch ( RuntimeException $e ) {
			unset( $e );
		}

		$this->assertFalse( has_action( 'http_api_curl' ) );
	}

	// -------------------------------------------------------------------
	// Redirects.
	// -------------------------------------------------------------------

	public function test_a_redirect_to_another_public_host_is_followed() {
		$this->routes['https://short.example.com/x']   = $this->redirect( 'https://events.example.org/real' );
		$this->routes['https://events.example.org/real'] = $this->response( 200, '<html>real</html>' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://short.example.com/x' );

		$this->assertSame( 'ok', $result['reason'] );
		$this->assertSame( 'https://events.example.org/real', $result['final_url'] );
	}

	public function test_a_relative_location_is_resolved_against_the_current_url() {
		$this->routes['https://events.example.com/a/b']   = $this->redirect( '/moved?x=1' );
		$this->routes['https://events.example.com/moved?x=1'] = $this->response( 200, '<html></html>' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/a/b' );

		$this->assertSame( 'ok', $result['reason'] );
		$this->assertSame( 'https://events.example.com/moved?x=1', $result['final_url'] );
	}

	public function test_a_redirect_to_a_private_address_is_invalid_url_and_not_requested() {
		$this->routes['https://short.example.com/x'] = $this->redirect( 'http://169.254.169.254/latest/meta-data/' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://short.example.com/x' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_a_redirect_to_a_host_resolving_privately_is_invalid_url_and_not_requested() {
		$this->dns['rebind.example.org'] = array( '192.168.1.10' );
		$this->routes['https://short.example.com/x'] = $this->redirect( 'https://rebind.example.org/' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://short.example.com/x' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_a_redirect_to_a_trailing_dot_host_is_invalid_url_and_not_requested() {
		$this->dns['events.example.org'] = array( '93.184.216.34' );
		$this->routes['https://short.example.com/x'] = $this->redirect( 'https://events.example.org./e/1' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://short.example.com/x' );

		$this->assertSame( 'invalid_url', $result['reason'] );
		$this->assertCount( 1, $this->requests );
	}

	public function test_three_redirects_are_followed_and_a_fourth_is_fetch_failed() {
		$this->routes['https://events.example.com/0'] = $this->redirect( '/1' );
		$this->routes['https://events.example.com/1'] = $this->redirect( '/2' );
		$this->routes['https://events.example.com/2'] = $this->redirect( '/3' );
		$this->routes['https://events.example.com/3'] = $this->response( 200, '<html></html>' );

		$ok = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/0' );
		$this->assertSame( 'ok', $ok['reason'] );

		$this->requests = array();
		$this->routes['https://events.example.com/3'] = $this->redirect( '/4' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/0' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
		$this->assertCount( 4, $this->requests );
	}

	public function test_a_spent_time_budget_stops_a_redirect_chain_before_the_next_hop() {
		$advance = function ( $response ) {
			return function () use ( $response ) {
				$this->now += 4.0;
				return $response;
			};
		};

		$this->routes['https://events.example.com/0'] = $advance( $this->redirect( '/1' ) );
		$this->routes['https://events.example.com/1'] = $advance( $this->redirect( '/2' ) );
		$this->routes['https://events.example.com/2'] = $advance( $this->response( 200, '<html></html>' ) );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/0' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
		$this->assertCount( 2, $this->requests );
	}

	public function test_each_hop_gets_only_the_time_that_remains() {
		$this->routes['https://events.example.com/0'] = function () {
			$this->now += 3.0;
			return $this->redirect( '/1' );
		};
		$this->routes['https://events.example.com/1'] = $this->response( 200, '<html></html>' );

		Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/0' );

		$this->assertEqualsWithDelta( 8.0, $this->requests[0]['args']['timeout'], 0.001 );
		$this->assertEqualsWithDelta( 5.0, $this->requests[1]['args']['timeout'], 0.001 );
		$this->assertSame( 8000, $this->applied_options[0][ CURLOPT_TIMEOUT_MS ] );
		$this->assertSame( 5000, $this->applied_options[1][ CURLOPT_TIMEOUT_MS ] );
	}

	// -------------------------------------------------------------------
	// Classification.
	// -------------------------------------------------------------------

	public function test_a_cloudflare_challenge_403_is_blocked() {
		$this->routes['https://events.example.com/e'] = $this->response(
			403,
			'<html><head><title>Just a moment...</title></head><body>Checking your browser</body></html>',
			array( 'cf-mitigated' => 'challenge' )
		);

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );

		$this->assertSame( 'blocked', $result['reason'] );
	}

	public function test_a_plain_403_and_a_429_are_blocked() {
		$this->routes['https://events.example.com/403'] = $this->response( 403, 'Forbidden' );
		$this->routes['https://events.example.com/429'] = $this->response( 429, 'Slow down' );

		$this->assertSame( 'blocked', Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/403' )['reason'] );
		$this->assertSame( 'blocked', Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/429' )['reason'] );
	}

	public function test_a_server_error_is_fetch_failed() {
		$this->routes['https://events.example.com/e'] = $this->response( 500, 'Oops' );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );

		$this->assertSame( 'fetch_failed', $result['reason'] );
	}

	public function login_redirects() {
		return array(
			'login path'        => array( 'https://events.example.com/login?next=%2Fe' ),
			'signin path'       => array( '/signin' ),
			'nested sign-in'    => array( 'https://events.example.com/account/sign-in/' ),
			'wp-login'          => array( '/wp-login.php?redirect_to=x' ),
		);
	}

	/**
	 * @dataProvider login_redirects
	 */
	public function test_a_redirect_to_a_login_path_is_login_required( $location ) {
		$this->routes['https://events.example.com/e'] = $this->redirect( $location );

		$result = Orbit_Event_Import_Fetcher::fetch( 'https://events.example.com/e' );

		$this->assertSame( 'login_required', $result['reason'] );
		$this->assertCount( 1, $this->requests );
	}
}
