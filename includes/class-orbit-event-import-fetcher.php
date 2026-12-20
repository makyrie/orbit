<?php
/**
 * Safe page fetcher for event link import.
 *
 * Fetches a public web page on behalf of a poster without letting the request
 * reach the server's own or private networks. Every request, and every
 * redirect hop, is vetted and then pinned to the address that was vetted, so a
 * hostname cannot answer differently between the check and the connection.
 *
 * @package Orbit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Orbit_Event_Import_Fetcher
 */
class Orbit_Event_Import_Fetcher {

	/**
	 * Largest body, in bytes, that is accepted.
	 */
	const MAX_BYTES = 1048576;

	/**
	 * Redirects followed before giving up.
	 */
	const MAX_REDIRECTS = 3;

	/**
	 * Wall-clock budget, in seconds, for DNS and every hop together.
	 */
	const TIME_BUDGET = 8;

	/**
	 * Longest URL, in characters, that is accepted (exclusive).
	 */
	const MAX_URL_LENGTH = 2048;

	/**
	 * Host-resolution override. Receives a host, returns a list of IP strings.
	 *
	 * @var callable|null
	 */
	private static $resolver = null;

	/**
	 * Clock override. Returns the current time in seconds as a float.
	 *
	 * @var callable|null
	 */
	private static $clock = null;

	/**
	 * Override for applying cURL options to a handle. Receives the handle and options.
	 *
	 * @var callable|null
	 */
	private static $curl_applier = null;

	/**
	 * Replace the host resolver, for tests.
	 *
	 * @param callable|null $resolver Callable taking a host and returning IP strings, or null for real DNS.
	 */
	public static function set_resolver( $resolver ) {
		self::$resolver = $resolver;
	}

	/**
	 * Replace the clock, for tests.
	 *
	 * @param callable|null $clock Callable returning seconds as a float, or null for the real clock.
	 */
	public static function set_clock( $clock ) {
		self::$clock = $clock;
	}

	/**
	 * Replace how cURL options are applied to a handle, for tests.
	 *
	 * @param callable|null $applier Callable taking a handle and an options array, or null for curl_setopt_array().
	 */
	public static function set_curl_applier( $applier ) {
		self::$curl_applier = $applier;
	}

	/**
	 * Restore the real resolver, clock and cURL applier.
	 */
	public static function reset() {
		self::$resolver     = null;
		self::$clock        = null;
		self::$curl_applier = null;
	}

	/**
	 * Fetch a public event page.
	 *
	 * @param string     $url      Address the poster pasted.
	 * @param float|null $deadline Optional time, from now(), by which every hop must finish. Lets
	 *                             several fetches share one budget. Defaults to TIME_BUDGET from now.
	 * @return array {
	 *     Outcome of the fetch.
	 *
	 *     @type string $reason    One of ok, invalid_url, blocked, login_required, fetch_failed.
	 *     @type string $body      HTML body. Empty unless reason is ok.
	 *     @type string $final_url Last address requested, after redirects.
	 *     @type string $charset   Charset declared by the response. Empty unless reason is ok.
	 * }
	 */
	public static function fetch( $url, $deadline = null ) {
		$url       = is_string( $url ) ? trim( $url ) : '';
		$deadline  = null === $deadline ? self::now() + self::TIME_BUDGET : (float) $deadline;
		$redirects = 0;

		while ( true ) {
			$vetted = self::vet_url( $url );

			if ( null === $vetted ) {
				return self::result( 'invalid_url', $url );
			}

			// Without cURL or with a proxy in the way the connection cannot be pinned.
			if ( ! self::can_pin_connection( $url ) ) {
				return self::result( 'fetch_failed', $url );
			}

			$remaining = $deadline - self::now();

			if ( $remaining <= 0 ) {
				return self::result( 'fetch_failed', $url );
			}

			$response = self::request_pinned( $url, $vetted, $remaining );

			if ( is_wp_error( $response ) ) {
				return self::result( 'fetch_failed', $url );
			}

			$code = (int) wp_remote_retrieve_response_code( $response );

			if ( in_array( $code, array( 301, 302, 303, 307, 308 ), true ) ) {
				if ( $redirects >= self::MAX_REDIRECTS ) {
					return self::result( 'fetch_failed', $url );
				}

				$location = trim( (string) wp_remote_retrieve_header( $response, 'location' ) );

				if ( '' === $location ) {
					return self::result( 'fetch_failed', $url );
				}

				$next = WP_Http::make_absolute_url( $location, $url );
				$next = (string) strtok( $next, '#' );

				if ( self::is_login_path( $next ) ) {
					return self::result( 'login_required', $next );
				}

				$url = $next;
				++$redirects;
				continue;
			}

			return self::classify( $response, $url );
		}
	}

	/**
	 * Build the cURL options that pin one request to one vetted address.
	 *
	 * Pure: no WordPress state is read or changed.
	 *
	 * @param string $host         Hostname being requested.
	 * @param int    $port         Port being requested (80 or 443).
	 * @param string $address      Vetted IP address to connect to.
	 * @param int    $remaining_ms Milliseconds left in the time budget.
	 * @return array cURL option constants mapped to values.
	 */
	public static function build_curl_options( $host, $port, $address, $remaining_ms ) {
		if ( false !== strpos( $address, ':' ) ) {
			$address = '[' . $address . ']';
		}

		$options = array(
			CURLOPT_RESOLVE        => array( $host . ':' . $port . ':' . $address ),
			CURLOPT_FOLLOWLOCATION => false,
			CURLOPT_ENCODING       => 'identity',
			CURLOPT_PROXY          => '',
			CURLOPT_MAXFILESIZE    => self::MAX_BYTES,
			CURLOPT_TIMEOUT_MS     => max( 1, (int) $remaining_ms ),
		);

		if ( defined( 'CURLOPT_PROTOCOLS_STR' ) ) {
			$options[ CURLOPT_PROTOCOLS_STR ]       = 'http,https';
			$options[ CURLOPT_REDIR_PROTOCOLS_STR ] = 'http,https';
		} else {
			$options[ CURLOPT_PROTOCOLS ]       = CURLPROTO_HTTP | CURLPROTO_HTTPS;
			$options[ CURLOPT_REDIR_PROTOCOLS ] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
		}

		return $options;
	}

	/**
	 * Issue one request pinned to the vetted address.
	 *
	 * The pinning hook exists only for the duration of this request.
	 *
	 * @param string $url       URL to request.
	 * @param array  $vetted    Result of vet_url().
	 * @param float  $remaining Seconds left in the time budget.
	 * @return array|WP_Error HTTP response or error.
	 */
	private static function request_pinned( $url, array $vetted, $remaining ) {
		$options = self::build_curl_options(
			$vetted['host'],
			$vetted['port'],
			$vetted['address'],
			(int) floor( $remaining * 1000 )
		);

		$pin = function ( $handle ) use ( $options ) {
			if ( is_callable( self::$curl_applier ) ) {
				call_user_func( self::$curl_applier, $handle, $options );
				return;
			}

			curl_setopt_array( $handle, $options );
		};

		add_action( 'http_api_curl', $pin, PHP_INT_MAX, 3 );

		try {
			return wp_safe_remote_get(
				$url,
				array(
					'timeout'             => $remaining,
					'redirection'         => 0,
					'limit_response_size' => self::MAX_BYTES + 1,
					'decompress'          => false,
					'sslverify'           => true,
					'cookies'             => array(),
					'user-agent'          => 'Perihelion event import (+' . home_url( '/' ) . ')',
					'headers'             => array(
						'Accept'          => 'text/html,application/xhtml+xml',
						'Accept-Encoding' => 'identity',
					),
				)
			);
		} finally {
			remove_action( 'http_api_curl', $pin, PHP_INT_MAX );
		}
	}

	/**
	 * Turn a non-redirect response into a result.
	 *
	 * @param array  $response HTTP response.
	 * @param string $url      URL that produced it.
	 * @return array Result.
	 */
	private static function classify( array $response, $url ) {
		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = (string) wp_remote_retrieve_body( $response );

		if ( 401 === $code ) {
			return self::result( 'login_required', $url );
		}

		if ( 403 === $code || 429 === $code || ( 503 === $code && self::is_challenge( $response, $body ) ) ) {
			return self::result( 'blocked', $url );
		}

		if ( 200 !== $code ) {
			return self::result( 'fetch_failed', $url );
		}

		$content_type = (string) wp_remote_retrieve_header( $response, 'content-type' );

		if ( ! preg_match( '#^\s*(text/html|application/xhtml\+xml)\b#i', $content_type ) ) {
			return self::result( 'fetch_failed', $url );
		}

		$encoding = strtolower( trim( (string) wp_remote_retrieve_header( $response, 'content-encoding' ) ) );

		if ( '' !== $encoding && 'identity' !== $encoding ) {
			return self::result( 'fetch_failed', $url );
		}

		// The request asked for one byte more than the cap, so reaching it means the page is too large.
		if ( strlen( $body ) > self::MAX_BYTES ) {
			return self::result( 'fetch_failed', $url );
		}

		$charset = 'UTF-8';

		if ( preg_match( '/charset\s*=\s*["\']?([A-Za-z0-9_\-:.]+)/i', $content_type, $matches ) ) {
			$charset = $matches[1];
		}

		$result            = self::result( 'ok', $url );
		$result['body']    = $body;
		$result['charset'] = $charset;

		return $result;
	}

	/**
	 * Whether a response is a Cloudflare challenge page.
	 *
	 * @param array  $response HTTP response.
	 * @param string $body     Response body.
	 * @return bool
	 */
	private static function is_challenge( array $response, $body ) {
		if ( 'challenge' === strtolower( (string) wp_remote_retrieve_header( $response, 'cf-mitigated' ) ) ) {
			return true;
		}

		return false !== stripos( $body, 'Just a moment...' ) || false !== stripos( $body, '_cf_chl_opt' );
	}

	/**
	 * Whether a URL's path is a login or sign-in page.
	 *
	 * @param string $url Absolute URL.
	 * @return bool
	 */
	private static function is_login_path( $url ) {
		$path = (string) wp_parse_url( $url, PHP_URL_PATH );

		return (bool) preg_match( '#/(?:wp-)?(?:log[-_]?in|sign[-_]?in)(?:\.php)?(?:/|$)#i', $path );
	}

	/**
	 * Build a result array.
	 *
	 * @param string $reason Reason code.
	 * @param string $url    Last URL involved.
	 * @return array
	 */
	private static function result( $reason, $url ) {
		return array(
			'reason'    => $reason,
			'body'      => '',
			'final_url' => $url,
			'charset'   => '',
		);
	}

	/**
	 * Check a URL's shape and resolve it to a vetted address.
	 *
	 * @param string $url URL to vet.
	 * @return array|null Host, port and address to connect to, or null when the URL is not allowed.
	 */
	private static function vet_url( $url ) {
		if ( '' === $url || strlen( $url ) >= self::MAX_URL_LENGTH || preg_match( '/[\x00-\x20\x7f\\\\]/', $url ) ) {
			return null;
		}

		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) ) {
			return null;
		}

		$scheme = strtolower( $parts['scheme'] );

		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return null;
		}

		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}

		$default_port = 'https' === $scheme ? 443 : 80;

		if ( isset( $parts['port'] ) && $default_port !== (int) $parts['port'] ) {
			return null;
		}

		/*
		 * A fully qualified name with a trailing dot is refused, not normalized: cURL
		 * would request "host." while the pin covers "host", miss the pin, and do its
		 * own DNS lookup, reopening rebinding between the check and the connection.
		 */
		if ( '.' === substr( $parts['host'], -1 ) ) {
			return null;
		}

		$host = strtolower( $parts['host'] );

		if ( ! self::is_allowed_hostname( $host ) ) {
			return null;
		}

		$addresses = self::resolve( $host );

		if ( empty( $addresses ) ) {
			return null;
		}

		foreach ( $addresses as $address ) {
			if ( ! self::is_public_ip( $address ) ) {
				return null;
			}
		}

		// Prefer IPv4 when the host has it; the server may have no IPv6 route.
		$chosen = $addresses[0];

		foreach ( $addresses as $address ) {
			if ( false === strpos( $address, ':' ) ) {
				$chosen = $address;
				break;
			}
		}

		return array(
			'host'    => $host,
			'port'    => $default_port,
			'address' => $chosen,
		);
	}

	/**
	 * Whether a host is a plain public-looking DNS name.
	 *
	 * Rejects IP literals in any spelling, reserved names, and the site's own host.
	 *
	 * @param string $host Lowercased host without a trailing dot.
	 * @return bool
	 */
	private static function is_allowed_hostname( $host ) {
		if ( ! preg_match( '/^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)*$/', $host ) ) {
			// Also catches bracketed IPv6 literals.
			return false;
		}

		// Real top-level names are never all digits or 0x-prefixed hex, which is how decimal, octal and hex IPv4 spellings end.
		$labels = explode( '.', $host );
		$last   = end( $labels );

		if ( preg_match( '/^(?:[0-9]+|0x[0-9a-f]*)$/', $last ) ) {
			return false;
		}

		if ( 'localhost' === $host ) {
			return false;
		}

		foreach ( array( '.localhost', '.local', '.internal' ) as $suffix ) {
			if ( substr( $host, -strlen( $suffix ) ) === $suffix ) {
				return false;
			}
		}

		$own_host = wp_parse_url( home_url(), PHP_URL_HOST );

		if ( is_string( $own_host ) && strtolower( $own_host ) === $host ) {
			return false;
		}

		return true;
	}

	/**
	 * Resolve a host's A and AAAA records.
	 *
	 * @param string $host Hostname.
	 * @return string[] IP address strings. Empty when the host has no records.
	 */
	private static function resolve( $host ) {
		if ( is_callable( self::$resolver ) ) {
			$addresses = call_user_func( self::$resolver, $host );

			return is_array( $addresses ) ? array_values( $addresses ) : array();
		}

		$records = dns_get_record( $host, DNS_A | DNS_AAAA );

		if ( ! is_array( $records ) ) {
			return array();
		}

		$addresses = array();

		foreach ( $records as $record ) {
			if ( ! empty( $record['ip'] ) ) {
				$addresses[] = $record['ip'];
			} elseif ( ! empty( $record['ipv6'] ) ) {
				$addresses[] = $record['ipv6'];
			}
		}

		return $addresses;
	}

	/**
	 * Whether an address is outside every denylisted range.
	 *
	 * Matches on the binary form, after unwrapping IPv4-mapped IPv6 addresses.
	 * PHP's FILTER_FLAG_NO_PRIV_RANGE and FILTER_FLAG_NO_RES_RANGE are not used
	 * because the ranges they cover differ between PHP versions.
	 *
	 * @param string $ip IP address string.
	 * @return bool True when the address is public and safe to connect to.
	 */
	private static function is_public_ip( $ip ) {
		$packed = is_string( $ip ) ? @inet_pton( $ip ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Invalid input returns false.

		if ( false === $packed ) {
			return false;
		}

		if ( 16 === strlen( $packed ) && 0 === strncmp( $packed, str_repeat( "\0", 10 ) . "\xff\xff", 12 ) ) {
			$packed = substr( $packed, 12 );
		}

		if ( 4 === strlen( $packed ) ) {
			$denied = array(
				'0.0.0.0/8',
				'10.0.0.0/8',
				'100.64.0.0/10',
				'127.0.0.0/8',
				'169.254.0.0/16',
				'172.16.0.0/12',
				'192.0.0.0/24',
				'192.0.2.0/24',
				'192.88.99.0/24',
				'192.168.0.0/16',
				'198.18.0.0/15',
				'198.51.100.0/24',
				'203.0.113.0/24',
				'224.0.0.0/4',
				'240.0.0.0/4',
			);
		} else {
			// Only 2000::/3 is global unicast; everything else is reserved, local or multicast.
			if ( 0x20 !== ( ord( $packed[0] ) & 0xE0 ) ) {
				return false;
			}

			$denied = array(
				'::/8',
				'64:ff9b::/96',
				'64:ff9b:1::/48',
				'100::/64',
				'fc00::/7',
				'fe80::/10',
				'fec0::/10',
				'ff00::/8',
				'2001::/32',
				'2001:db8::/32',
				'2002::/16',
			);
		}

		foreach ( $denied as $cidr ) {
			if ( self::in_cidr( $packed, $cidr ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a packed address falls inside a CIDR range.
	 *
	 * @param string $packed Address from inet_pton().
	 * @param string $cidr   Range such as 10.0.0.0/8.
	 * @return bool
	 */
	private static function in_cidr( $packed, $cidr ) {
		list( $network, $prefix ) = explode( '/', $cidr );

		$network = inet_pton( $network );
		$prefix  = (int) $prefix;
		$bytes   = intdiv( $prefix, 8 );
		$bits    = $prefix % 8;

		if ( strlen( $network ) !== strlen( $packed ) ) {
			return false;
		}

		if ( $bytes > 0 && substr( $packed, 0, $bytes ) !== substr( $network, 0, $bytes ) ) {
			return false;
		}

		if ( 0 === $bits ) {
			return true;
		}

		$mask = ( 0xFF << ( 8 - $bits ) ) & 0xFF;

		return ( ord( $packed[ $bytes ] ) & $mask ) === ( ord( $network[ $bytes ] ) & $mask );
	}

	/**
	 * Whether this request can be pinned to the vetted address.
	 *
	 * Requires cURL as the active transport and no proxy for this URL.
	 *
	 * @param string $url URL about to be requested.
	 * @return bool
	 */
	private static function can_pin_connection( $url ) {
		if ( ! function_exists( 'curl_init' )
			|| ! class_exists( 'WpOrg\Requests\Transport\Curl' )
			|| ! WpOrg\Requests\Transport\Curl::test()
		) {
			return false;
		}

		$proxy = new WP_HTTP_Proxy();

		return ! ( $proxy->is_enabled() && $proxy->send_through_proxy( $url ) );
	}

	/**
	 * Current time in seconds, on the clock fetch() deadlines use.
	 *
	 * @return float
	 */
	public static function now() {
		return is_callable( self::$clock ) ? (float) call_user_func( self::$clock ) : microtime( true );
	}
}
