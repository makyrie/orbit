<?php
/**
 * REST API event import controller.
 *
 * Reads a pasted event page and returns values to prefill the New Activity
 * form. It never creates, saves, or posts anything: the poster reviews the
 * form and submits it the normal way.
 *
 * @package Orbit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Orbit_REST_Event_Import
 */
class Orbit_REST_Event_Import {

	/**
	 * Imports one poster may run per hour.
	 */
	const HOURLY_LIMIT = 20;

	/**
	 * Register the event import route.
	 */
	public static function register_routes() {
		register_rest_route(
			Orbit_REST_API::API_NAMESPACE,
			'/event-import',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'import' ),
				'permission_callback' => array( 'Orbit_REST_Activity', 'can_create_activity' ),
				'args'                => array(
					'url' => array(
						'required'          => true,
						'type'              => 'string',
						// Only trimmed: the fetcher vets the URL, and sanitize_text_field() would strip %-encoded octets.
						'sanitize_callback' => function ( $value ) {
							return trim( (string) $value );
						},
					),
				),
			)
		);
	}

	/**
	 * Fetch and read the pasted page.
	 *
	 * Every fetch or parse outcome is a 200 with a reason code, because an
	 * unreadable page is a normal result the poster works around by hand.
	 *
	 * @param WP_REST_Request $request Request object.
	 * @return WP_REST_Response|WP_Error
	 */
	public static function import( $request ) {
		if ( ! Orbit_Rate_Limiter::attempt( 'event_import', (string) get_current_user_id(), self::HOURLY_LIMIT, HOUR_IN_SECONDS ) ) {
			return new WP_Error( 'rate_limited', __( 'Too many imports in the last hour. Please fill in the form by hand or try again later.', 'orbit' ), array( 'status' => 429 ) );
		}

		$url      = (string) $request->get_param( 'url' );
		$deadline = Orbit_Event_Import_Fetcher::now() + Orbit_Event_Import_Fetcher::TIME_BUDGET;
		$result   = self::read( $url, $deadline );

		// A link that failed the safety check never goes back to the form.
		if ( 'invalid_url' === $result['reason'] ) {
			return self::response( false, 'invalid_url', array(), array() );
		}

		// Some sites hide event data on personalized links (Luma's ?tk= guest
		// invites serve a noindex page). Try the same address without its query,
		// within the same time budget. When that finds the event, the Link field
		// gets the query-free address so a personal token never reaches subscribers.
		$link    = $url;
		$bare    = (string) strtok( $url, '?#' );
		$has_qry = false !== strpos( $url, '?' ) && '' !== $bare;

		if ( 'no_event_data' === $result['reason'] && $has_qry && Orbit_Event_Import_Fetcher::now() < $deadline ) {
			$retry = self::read( $bare, $deadline );
			if ( $retry['found'] ) {
				$result            = $retry;
				$result['notes'][] = 'link_query_removed';
				$link              = $bare;
			}
		}

		// The link fills the Link field whether or not the page could be read.
		$link = esc_url_raw( $link, array( 'http', 'https' ) );
		if ( '' !== $link ) {
			$result['prefill']['url'] = $link;
		}

		return self::response( $result['found'], $result['reason'], $result['prefill'], $result['notes'] );
	}

	/**
	 * Fetch one address and parse it.
	 *
	 * @param string $url      Address to read.
	 * @param float  $deadline Shared time budget deadline, on the fetcher's clock.
	 * @return array{found: bool, reason: string, prefill: array, notes: string[]}
	 */
	private static function read( $url, $deadline ) {
		$fetched = Orbit_Event_Import_Fetcher::fetch( $url, $deadline );

		if ( 'ok' !== $fetched['reason'] ) {
			return array(
				'found'   => false,
				'reason'  => $fetched['reason'],
				'prefill' => array(),
				'notes'   => array(),
			);
		}

		return Orbit_Event_Import_Parser::parse( self::to_utf8( $fetched['body'], $fetched['charset'] ), $fetched['final_url'] );
	}

	/**
	 * Convert a page body to UTF-8 when the response declared another charset.
	 *
	 * @param string $body    Page body.
	 * @param string $charset Declared charset.
	 * @return string
	 */
	private static function to_utf8( $body, $charset ) {
		if ( '' === $charset || 0 === strcasecmp( $charset, 'utf-8' ) || 0 === strcasecmp( $charset, 'utf8' ) ) {
			return $body;
		}

		if ( ! in_array( strtolower( $charset ), array_map( 'strtolower', mb_list_encodings() ), true ) ) {
			return $body;
		}

		return (string) mb_convert_encoding( $body, 'UTF-8', $charset );
	}

	/**
	 * Build the response body.
	 *
	 * @param bool     $found   Whether event data was read.
	 * @param string   $reason  Reason code.
	 * @param array    $prefill Form values keyed by field.
	 * @param string[] $notes   Note codes.
	 * @return WP_REST_Response
	 */
	private static function response( $found, $reason, array $prefill, array $notes ) {
		return new WP_REST_Response(
			array(
				'found'   => (bool) $found,
				'reason'  => $reason,
				'prefill' => (object) $prefill,
				'notes'   => array_values( $notes ),
			),
			200
		);
	}
}
