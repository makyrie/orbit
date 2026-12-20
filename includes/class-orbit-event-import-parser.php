<?php
/**
 * Reads event details out of a fetched web page.
 *
 * Pure function of HTML plus the final URL: no network access, no stored state,
 * and no URL found in the page is ever followed.
 *
 * @package Orbit
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Orbit_Event_Import_Parser
 */
class Orbit_Event_Import_Parser {

	/**
	 * Largest page, in bytes, that will be parsed.
	 */
	const MAX_HTML_BYTES = 1048576;

	/**
	 * Longest description, in characters.
	 */
	const MAX_DESCRIPTION_LENGTH = 5000;

	/**
	 * Longest title or location name, in characters.
	 */
	const MAX_TITLE_LENGTH = 300;

	/**
	 * Parse a page into form prefill values.
	 *
	 * @param string $html      Page HTML.
	 * @param string $final_url URL the HTML was finally fetched from.
	 * @return array {
	 *     @type bool     $found   True when an Event was read from the page.
	 *     @type string   $reason  'ok' or 'no_event_data'.
	 *     @type array    $prefill Only keys with values: title, date_time (YYYY-MM-DDTHH:mm),
	 *                             location_name, description. The street address
	 *                             is never imported; see read_location_name().
	 *     @type string[] $notes   Machine codes the browser maps to localized text.
	 * }
	 */
	public static function parse( $html, $final_url ) {
		$result = array(
			'found'   => false,
			'reason'  => 'no_event_data',
			'prefill' => array(),
			'notes'   => array(),
		);

		$html = (string) $html;
		if ( '' === trim( $html ) || strlen( $html ) > self::MAX_HTML_BYTES ) {
			return $result;
		}

		$xpath = self::load_xpath( $html );
		if ( null === $xpath ) {
			return $result;
		}

		$event = self::select_event( self::collect_events( $xpath ), (string) $final_url );
		if ( null === $event ) {
			$title = self::fallback_title( $xpath );
			if ( '' !== $title ) {
				$result['prefill']['title'] = $title;
			}
			return $result;
		}

		$prefill = array();

		$title = self::clean_line( self::string_value( $event, 'name' ), self::MAX_TITLE_LENGTH, true );
		if ( '' !== $title ) {
			$prefill['title'] = $title;
		}

		$date_time = self::wall_clock_time( isset( $event['startDate'] ) ? $event['startDate'] : '' );
		if ( '' !== $date_time ) {
			$prefill['date_time'] = $date_time;
		} else {
			$result['notes'][] = 'time_not_provided';
		}

		$location_name = self::read_location_name( isset( $event['location'] ) ? $event['location'] : null );
		if ( '' !== $location_name ) {
			$prefill['location_name'] = $location_name;
		}

		$description = self::clean_text( self::string_value( $event, 'description' ), true );
		if ( '' !== $description ) {
			$prefill['description'] = rtrim( mb_substr( $description, 0, self::MAX_DESCRIPTION_LENGTH, 'UTF-8' ) );
		}

		$result['found']   = true;
		$result['reason']  = 'ok';
		$result['prefill'] = $prefill;

		return $result;
	}

	/**
	 * Load HTML as UTF-8 and return an XPath handle, restoring libxml error state.
	 *
	 * @param string $html Page HTML.
	 * @return DOMXPath|null Null when the markup could not be loaded.
	 */
	private static function load_xpath( $html ) {
		$previous = libxml_use_internal_errors( true );
		$doc      = new DOMDocument();
		$loaded   = $doc->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR );
		libxml_clear_errors();
		libxml_use_internal_errors( $previous );

		return $loaded ? new DOMXPath( $doc ) : null;
	}

	/**
	 * Collect every Event object from all JSON-LD blocks.
	 *
	 * @param DOMXPath $xpath Page handle.
	 * @return array[] Event objects.
	 */
	private static function collect_events( DOMXPath $xpath ) {
		$events  = array();
		$scripts = $xpath->query( '//script[translate(@type,"ABCDEFGHIJKLMNOPQRSTUVWXYZ","abcdefghijklmnopqrstuvwxyz")="application/ld+json"]' );
		if ( false === $scripts ) {
			return $events;
		}

		foreach ( $scripts as $script ) {
			$data = json_decode( trim( $script->textContent ), true );
			if ( is_array( $data ) ) {
				self::walk_json_ld( $data, $events );
			}
		}

		return $events;
	}

	/**
	 * Flatten top-level arrays and @graph, gathering Event objects.
	 *
	 * @param array $node   Decoded JSON-LD node.
	 * @param array $events Collected events, by reference.
	 */
	private static function walk_json_ld( array $node, array &$events ) {
		if ( self::is_list( $node ) ) {
			foreach ( $node as $child ) {
				if ( is_array( $child ) ) {
					self::walk_json_ld( $child, $events );
				}
			}
			return;
		}

		if ( isset( $node['@graph'] ) && is_array( $node['@graph'] ) ) {
			self::walk_json_ld( $node['@graph'], $events );
		}

		if ( self::is_event_type( isset( $node['@type'] ) ? $node['@type'] : null ) ) {
			$events[] = $node;
		}
	}

	/**
	 * Whether a JSON-LD @type names an Event or one of its subtypes.
	 *
	 * @param mixed $type String or array of types, with or without a schema.org prefix.
	 * @return bool
	 */
	private static function is_event_type( $type ) {
		foreach ( (array) $type as $name ) {
			if ( ! is_string( $name ) ) {
				continue;
			}
			if ( 1 === preg_match( '#(?:^|[/:])[A-Za-z]*Event$#', $name ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Choose the Event describing the fetched page.
	 *
	 * @param array[] $events    Candidate events.
	 * @param string  $final_url Final fetched URL.
	 * @return array|null Null when there is no single clear Event.
	 */
	private static function select_event( array $events, $final_url ) {
		if ( 1 === count( $events ) ) {
			return $events[0];
		}

		$wanted = untrailingslashit( $final_url );
		foreach ( $events as $event ) {
			foreach ( array( 'url', '@id' ) as $key ) {
				if ( isset( $event[ $key ] ) && is_string( $event[ $key ] ) && untrailingslashit( $event[ $key ] ) === $wanted ) {
					return $event;
				}
			}
		}

		return null;
	}

	/**
	 * Title for a page with no Event: og:title, then the title element.
	 *
	 * @param DOMXPath $xpath Page handle.
	 * @return string
	 */
	private static function fallback_title( DOMXPath $xpath ) {
		$queries = array(
			'//meta[@property="og:title"]/@content',
			'//title',
		);

		foreach ( $queries as $query ) {
			$nodes = $xpath->query( $query );
			if ( $nodes && $nodes->length > 0 ) {
				// The DOM has already decoded entities once.
				$title = self::clean_line( $nodes->item( 0 )->textContent, self::MAX_TITLE_LENGTH, false );
				if ( '' !== $title ) {
					return $title;
				}
			}
		}

		return '';
	}

	/**
	 * Read the venue name, never the street address.
	 *
	 * The address is left for the poster on purpose: it is the detail most likely
	 * to change or be withheld until registration, and the activity's Link points
	 * subscribers at the event page for the current one. The venue name stays so
	 * subscribers know roughly where it is.
	 *
	 * @param mixed $location Place, VirtualLocation, string, or a list of those.
	 * @return string Venue name, 'Online', or ''.
	 */
	private static function read_location_name( $location ) {
		if ( is_string( $location ) ) {
			return self::clean_line( $location, self::MAX_TITLE_LENGTH, true );
		}

		if ( ! is_array( $location ) ) {
			return '';
		}

		if ( self::is_list( $location ) ) {
			$online = false;
			foreach ( $location as $item ) {
				if ( is_array( $item ) && self::is_virtual( $item ) ) {
					$online = true;
					continue;
				}
				$name = self::read_location_name( $item );
				if ( '' !== $name ) {
					return $name;
				}
			}
			return $online ? 'Online' : '';
		}

		if ( self::is_virtual( $location ) ) {
			return 'Online';
		}

		return self::clean_line( self::string_value( $location, 'name' ), self::MAX_TITLE_LENGTH, true );
	}

	/**
	 * Whether a location node is a VirtualLocation.
	 *
	 * @param array $node Location node.
	 * @return bool
	 */
	private static function is_virtual( array $node ) {
		foreach ( (array) ( isset( $node['@type'] ) ? $node['@type'] : array() ) as $type ) {
			if ( is_string( $type ) && 1 === preg_match( '/VirtualLocation$/', $type ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Extract the written wall-clock time from an ISO 8601 value, never converting it.
	 *
	 * @param mixed $value startDate value.
	 * @return string YYYY-MM-DDTHH:mm, or empty when no valid local clock time is given.
	 */
	private static function wall_clock_time( $value ) {
		if ( ! is_string( $value ) ) {
			return '';
		}

		$pattern = '/^\s*(\d{4})-(\d{2})-(\d{2})[Tt ](\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?\s*(Z|z|[+-]\d{2}(?::?\d{2})?)?\s*$/';
		if ( 1 !== preg_match( $pattern, $value, $m ) ) {
			return '';
		}

		// A UTC-only time says nothing about the event's own clock.
		if ( isset( $m[6] ) && 'z' === strtolower( $m[6] ) ) {
			return '';
		}

		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[4] > 23 || (int) $m[5] > 59 ) {
			return '';
		}

		return sprintf( '%s-%s-%sT%s:%s', $m[1], $m[2], $m[3], $m[4], $m[5] );
	}

	/**
	 * Whether an array is a JSON list (keys 0..n-1 in order) rather than an object.
	 *
	 * Like array_is_list(), which is native only from PHP 8.1, except that an
	 * empty array is not a list here (range( 0, -1 ) is [0, -1]); either way it
	 * holds no events or locations.
	 *
	 * @param array $value Decoded JSON value.
	 * @return bool
	 */
	private static function is_list( array $value ) {
		return array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Read a string field from a JSON-LD node.
	 *
	 * @param array  $node Node.
	 * @param string $key  Field name.
	 * @return string Empty when missing or not a string.
	 */
	private static function string_value( array $node, $key ) {
		return ( isset( $node[ $key ] ) && is_string( $node[ $key ] ) ) ? $node[ $key ] : '';
	}

	/**
	 * Clean single-line text and truncate it by characters.
	 *
	 * @param string $text   Raw text.
	 * @param int    $max    Maximum characters.
	 * @param bool   $decode Whether to decode HTML entities (once).
	 * @return string
	 */
	private static function clean_line( $text, $max, $decode ) {
		$text = self::clean_text( $text, $decode );
		$text = trim( (string) preg_replace( '/\s+/u', ' ', $text ) );

		return mb_substr( $text, 0, $max, 'UTF-8' );
	}

	/**
	 * Convert HTML-ish text to plain text that keeps its paragraphs and line breaks.
	 *
	 * The result is shaped for wpautop(), which renders activity descriptions: a
	 * blank line starts a new paragraph and a single newline is a line break. So
	 * block elements (and blank lines already in plain text) become one blank
	 * line, <br> becomes a newline, and list items become "- " lines. Inline
	 * formatting such as bold and italic is dropped.
	 *
	 * Plain text (no block or break markup) gets a paragraph per line: Luma's
	 * structured data flattens each editor paragraph to a single newline, and
	 * its event page shows every one of them as a separate paragraph.
	 *
	 * Entities are decoded once, and tags are stripped after decoding so decoded markup cannot survive.
	 *
	 * @param string $text   Raw text.
	 * @param bool   $decode Whether to decode HTML entities (once).
	 * @return string
	 */
	private static function clean_text( $text, $decode ) {
		$text = (string) $text;
		if ( $decode ) {
			$text = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}

		if ( 1 !== preg_match( '#<\s*(?:br|p|div|li|ul|ol|h[1-6]|blockquote|tr|section|article)\b#i', $text ) ) {
			$text = (string) preg_replace( '/\R/u', "\n\n", $text );
		}

		$text = (string) preg_replace( '#<\s*br\s*/?\s*>#i', "\n", $text );
		$text = (string) preg_replace( '#<\s*li\b[^>]*>#i', "\n- ", $text );
		$text = (string) preg_replace( '#</\s*li\s*>#i', '', $text );
		$text = (string) preg_replace( '#</?\s*(?:p|div|ul|ol|h[1-6]|blockquote|tr|section|article)\b[^>]*>#i', "\n\n", $text );
		// Remove only tag-shaped markup: strip_tags() would drop everything after a bare "<" such as "<3" or "<$20".
		$text = (string) preg_replace( '#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $text );
		$text = (string) preg_replace( '#<!--.*?-->#s', '', $text );
		$text = (string) preg_replace( '#</?[a-z][a-z0-9-]*(?:\s[^>]*)?/?>#i', '', $text );

		// Trim each line, drop empty list markers, and fold any run of blank lines into one.
		$lines         = array();
		$pending_blank = false;
		foreach ( preg_split( '/\R/u', $text ) as $line ) {
			$line = trim( $line );
			if ( '-' === $line ) {
				continue;
			}
			if ( '' === $line ) {
				$pending_blank = array() !== $lines;
				continue;
			}
			if ( $pending_blank ) {
				$lines[] = '';
			}
			$lines[]       = $line;
			$pending_blank = false;
		}

		return implode( "\n", $lines );
	}
}
