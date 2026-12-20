<?php
/**
 * Tests for Orbit_Event_Import_Parser.
 *
 * @package Orbit
 */

class OrbitEventImportParserTest extends WP_UnitTestCase {

	/**
	 * Final URL used for most parses.
	 *
	 * @var string
	 */
	const FINAL_URL = 'https://example-events.test/spring-maker';

	/**
	 * Load the class under test, since the autoloader may not know it yet.
	 */
	public function set_up() {
		parent::set_up();
		require_once dirname( __DIR__ ) . '/includes/class-orbit-event-import-parser.php';
	}

	/**
	 * Read a fixture file.
	 *
	 * @param string $name File name under tests/fixtures/event-import/.
	 * @return string
	 */
	private function fixture( $name ) {
		return (string) file_get_contents( __DIR__ . '/fixtures/event-import/' . $name );
	}

	/**
	 * Wrap one or more JSON-LD payloads in a minimal page.
	 *
	 * @param string|string[] $json_blocks Raw JSON text, one per script tag.
	 * @return string
	 */
	private function page_with_json_ld( $json_blocks ) {
		$html = '<!DOCTYPE html><html><head><title>Page</title>';
		foreach ( (array) $json_blocks as $block ) {
			$html .= '<script type="application/ld+json">' . $block . '</script>';
		}
		return $html . '</head><body></body></html>';
	}

	/**
	 * Parse a single Event built from the given fields.
	 *
	 * @param array $event Event fields merged over a base Event.
	 * @return array
	 */
	private function parse_event( array $event ) {
		$event = array_merge(
			array(
				'@type' => 'Event',
				'name'  => 'Test Event',
			),
			$event
		);
		return Orbit_Event_Import_Parser::parse( $this->page_with_json_ld( wp_json_encode( $event ) ), self::FINAL_URL );
	}

	/**
	 * A Luma-shaped page fills title, time, venue and plain description, but
	 * never the street address, which can go stale or be withheld.
	 */
	public function test_luma_shaped_page_fills_all_fields_but_the_address() {
		$result = Orbit_Event_Import_Parser::parse( $this->fixture( 'luma-event.html' ), self::FINAL_URL );

		$this->assertTrue( $result['found'] );
		$this->assertSame( 'ok', $result['reason'] );
		$this->assertSame( array(), $result['notes'] );
		$this->assertSame( 'Spring Maker Meetup', $result['prefill']['title'] );
		$this->assertSame( '2026-05-23T09:00', $result['prefill']['date_time'] );
		$this->assertSame( 'Harbor Workshop', $result['prefill']['location_name'] );
		$this->assertArrayNotHasKey( 'location_address', $result['prefill'] );
		$this->assertSame(
			"Join us for demos & coffee.\n\nBring something you made.\n\n- Lightning talks\n- Open bench",
			$result['prefill']['description']
		);
	}

	/**
	 * A London 7 PM event keeps 19:00 regardless of the offset.
	 */
	public function test_offset_is_dropped_and_clock_time_kept() {
		$result = $this->parse_event( array( 'startDate' => '2026-06-12T19:00:00+01:00' ) );
		$this->assertSame( '2026-06-12T19:00', $result['prefill']['date_time'] );
		$this->assertSame( array(), $result['notes'] );
	}

	/**
	 * Offset without a colon, lowercase t and space separators keep the written time.
	 */
	public function test_offset_and_separator_variants_keep_written_time() {
		$cases = array(
			'2026-06-12T19:30:00+0530' => '2026-06-12T19:30',
			'2026-06-12t08:15:00'      => '2026-06-12T08:15',
			'2026-06-12 21:45'         => '2026-06-12T21:45',
		);
		foreach ( $cases as $written => $expected ) {
			$result = $this->parse_event( array( 'startDate' => $written ) );
			$this->assertSame( $expected, $result['prefill']['date_time'], $written );
		}
	}

	/**
	 * A UTC-only start leaves the time empty and notes it.
	 */
	public function test_utc_only_start_yields_empty_time_and_note() {
		$result = $this->parse_event( array( 'startDate' => '2026-06-12T18:00:00Z' ) );

		$this->assertTrue( $result['found'] );
		$this->assertArrayNotHasKey( 'date_time', $result['prefill'] );
		$this->assertSame( 'Test Event', $result['prefill']['title'] );
		$this->assertSame( array( 'time_not_provided' ), $result['notes'] );
	}

	/**
	 * A date with no time leaves the time empty and notes it.
	 */
	public function test_date_only_start_yields_empty_time_and_note() {
		$result = $this->parse_event( array( 'startDate' => '2026-06-12' ) );

		$this->assertArrayNotHasKey( 'date_time', $result['prefill'] );
		$this->assertSame( array( 'time_not_provided' ), $result['notes'] );
	}

	/**
	 * Impossible dates and times are rejected rather than rolled over.
	 */
	public function test_invalid_dates_and_times_yield_empty_time() {
		foreach ( array( '2026-02-30T10:00', '2026-06-12T24:00:00', '2026-06-12T10:60' ) as $written ) {
			$result = $this->parse_event( array( 'startDate' => $written ) );
			$this->assertArrayNotHasKey( 'date_time', $result['prefill'], $written );
			$this->assertSame( array( 'time_not_provided' ), $result['notes'], $written );
		}
	}

	/**
	 * Events inside @graph, with array @type and with specific subtypes are recognized.
	 */
	public function test_event_type_shapes_are_recognized() {
		$graph = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => array(
					array(
						'@type' => 'WebSite',
						'name'  => 'Site',
					),
					array(
						'@type' => 'Event',
						'name'  => 'Graph Event',
					),
				),
			)
		);
		$result = Orbit_Event_Import_Parser::parse( $this->page_with_json_ld( $graph ), self::FINAL_URL );
		$this->assertSame( 'Graph Event', $result['prefill']['title'] );

		$result = $this->parse_event(
			array(
				'@type' => array( 'Event', 'SocialEvent' ),
				'name'  => 'Array Type',
			)
		);
		$this->assertSame( 'Array Type', $result['prefill']['title'] );

		$result = $this->parse_event(
			array(
				'@type' => 'https://schema.org/MusicEvent',
				'name'  => 'Concert',
			)
		);
		$this->assertTrue( $result['found'] );
		$this->assertSame( 'Concert', $result['prefill']['title'] );
	}

	/**
	 * With several Events the one matching the final URL wins.
	 */
	public function test_multiple_events_choose_url_match() {
		$json   = wp_json_encode(
			array(
				array(
					'@type' => 'Event',
					'name'  => 'Other',
					'url'   => 'https://example-events.test/other',
				),
				array(
					'@type' => 'Event',
					'name'  => 'Mine',
					'url'   => self::FINAL_URL,
				),
			)
		);
		$result = Orbit_Event_Import_Parser::parse( $this->page_with_json_ld( $json ), self::FINAL_URL );

		$this->assertTrue( $result['found'] );
		$this->assertSame( 'Mine', $result['prefill']['title'] );
	}

	/**
	 * With several non-matching Events there is no event data.
	 */
	public function test_multiple_non_matching_events_yield_no_event_data() {
		$json   = wp_json_encode(
			array(
				array(
					'@type' => 'Event',
					'name'  => 'One',
					'url'   => 'https://example-events.test/one',
				),
				array(
					'@type' => 'Event',
					'name'  => 'Two',
					'url'   => 'https://example-events.test/two',
				),
			)
		);
		$result = Orbit_Event_Import_Parser::parse( $this->page_with_json_ld( $json ), self::FINAL_URL );

		$this->assertFalse( $result['found'] );
		$this->assertSame( 'no_event_data', $result['reason'] );
		$this->assertArrayNotHasKey( 'description', $result['prefill'] );
	}

	/**
	 * A broken JSON-LD block does not hide a valid one.
	 */
	public function test_invalid_json_ld_block_is_skipped() {
		$valid  = wp_json_encode(
			array(
				'@type' => 'Event',
				'name'  => 'Valid One',
			)
		);
		$result = Orbit_Event_Import_Parser::parse( $this->page_with_json_ld( array( '{ not json,,', $valid ) ), self::FINAL_URL );

		$this->assertTrue( $result['found'] );
		$this->assertSame( 'Valid One', $result['prefill']['title'] );
	}

	/**
	 * Online-only events get the name "Online" and no address.
	 */
	public function test_virtual_location_yields_online() {
		$result = $this->parse_event(
			array(
				'location' => array(
					'@type' => 'VirtualLocation',
					'url'   => 'https://meet.example.test/join/abc',
				),
			)
		);

		$this->assertSame( 'Online', $result['prefill']['location_name'] );
		$this->assertArrayNotHasKey( 'location_address', $result['prefill'] );
	}

	/**
	 * A plain string location fills the location name.
	 */
	public function test_string_location_fills_name() {
		$result = $this->parse_event( array( 'location' => 'Town Hall, Main Street' ) );

		$this->assertSame( 'Town Hall, Main Street', $result['prefill']['location_name'] );
		$this->assertArrayNotHasKey( 'location_address', $result['prefill'] );
	}

	/**
	 * Entities decode once and HTML becomes newline-separated plain text.
	 */
	public function test_entities_decode_once_and_html_becomes_text() {
		$result = $this->parse_event(
			array(
				'name'        => 'Fish &amp;amp; Chips',
				'description' => 'Line one<br>Line two<br/><ul><li>Item A</li><li>Item B</li></ul><p>Para &lt;b&gt;bold&lt;/b&gt;</p>',
			)
		);

		$this->assertSame( 'Fish &amp; Chips', $result['prefill']['title'] );
		$this->assertSame( "Line one\nLine two\n\n- Item A\n- Item B\n\nPara bold", $result['prefill']['description'] );
	}

	/**
	 * Plain text gets a paragraph per line, the way Luma shows it: one blank
	 * line between lines, with extra blank lines and edge whitespace folded away.
	 */
	public function test_plain_text_lines_become_paragraphs() {
		$result = $this->parse_event(
			array(
				'name'        => 'Picnic',
				'description' => "\n\nBring a blanket.\r\nSnacks provided.\n\n\n\n  Rain plan: the gazebo.  \n\n",
			)
		);

		$this->assertSame( "Bring a blanket.\n\nSnacks provided.\n\nRain plan: the gazebo.", $result['prefill']['description'] );
	}

	/**
	 * In an HTML description the markup decides the paragraphs; a raw newline
	 * stays a single line break instead of becoming a paragraph.
	 */
	public function test_newlines_inside_html_follow_the_markup() {
		$result = $this->parse_event(
			array(
				'name'        => 'Talk',
				'description' => "<p>Doors at 6,\nstart at 7.</p>\n<p>Free.</p>",
			)
		);

		$this->assertSame( "Doors at 6,\nstart at 7.\n\nFree.", $result['prefill']['description'] );
	}

	/**
	 * Empty list items and back-to-back block tags never leave stray markers or
	 * doubled blank lines.
	 */
	public function test_empty_list_items_and_nested_blocks_leave_no_gaps() {
		$result = $this->parse_event(
			array(
				'name'        => 'Swap',
				'description' => '<div><p>Intro</p></div><ul><li></li><li>One</li><li> </li><li>Two</li></ul><div><div><p>End</p></div></div>',
			)
		);

		$this->assertSame( "Intro\n\n- One\n- Two\n\nEnd", $result['prefill']['description'] );
	}

	/**
	 * A bare "<" in text is kept, while real tags, comments and script bodies are removed.
	 */
	public function test_bare_less_than_is_kept_and_only_markup_is_removed() {
		$result = $this->parse_event(
			array(
				'name'        => 'We <3 bugs',
				'description' => 'Tickets <$20 each, free for kids < 5.<!-- note --><script>alert(1)</script><em>Bring</em> friends',
			)
		);

		$this->assertSame( 'We <3 bugs', $result['prefill']['title'] );
		$this->assertSame( 'Tickets <$20 each, free for kids < 5.Bring friends', $result['prefill']['description'] );
	}

	/**
	 * Long names are cut to 300 characters and long descriptions to 5000, counting characters.
	 */
	public function test_long_values_are_truncated() {
		$result = $this->parse_event(
			array(
				'name'        => str_repeat( 'é', 400 ),
				'description' => str_repeat( 'ü', 6000 ),
				'location'    => array(
					'@type' => 'Place',
					'name'  => str_repeat( 'ñ', 400 ),
				),
			)
		);

		$this->assertSame( 300, mb_strlen( $result['prefill']['title'], 'UTF-8' ) );
		$this->assertSame( 300, mb_strlen( $result['prefill']['location_name'], 'UTF-8' ) );
		$this->assertSame( 5000, mb_strlen( $result['prefill']['description'], 'UTF-8' ) );
	}

	/**
	 * A page with only Open Graph data supplies just the title.
	 */
	public function test_og_only_page_yields_title_only() {
		$result = Orbit_Event_Import_Parser::parse( $this->fixture( 'og-only.html' ), self::FINAL_URL );

		$this->assertFalse( $result['found'] );
		$this->assertSame( 'no_event_data', $result['reason'] );
		$this->assertSame( array( 'title' => 'Riverside Night Market' ), $result['prefill'] );
	}

	/**
	 * A page with only a title element supplies that title untrimmed.
	 */
	public function test_title_element_only_page_yields_title() {
		$result = Orbit_Event_Import_Parser::parse( $this->fixture( 'venue-page.html' ), self::FINAL_URL );

		$this->assertFalse( $result['found'] );
		$this->assertSame( 'no_event_data', $result['reason'] );
		$this->assertSame( array( 'title' => 'The Corner Hall | Events & Rentals' ), $result['prefill'] );
	}

	/**
	 * An empty body yields no event data, no title and no PHP warnings or libxml state change.
	 */
	public function test_empty_body_yields_no_event_data() {
		$previous = libxml_use_internal_errors( false );

		$result = Orbit_Event_Import_Parser::parse( '', self::FINAL_URL );

		$this->assertFalse( libxml_use_internal_errors( $previous ) );
		$this->assertFalse( $result['found'] );
		$this->assertSame( 'no_event_data', $result['reason'] );
		$this->assertSame( array(), $result['prefill'] );
		$this->assertSame( array(), $result['notes'] );
	}

	/**
	 * Malformed markup does not leak libxml warnings.
	 */
	public function test_malformed_markup_does_not_warn() {
		$result = Orbit_Event_Import_Parser::parse( '<html><div><p>unclosed <b></i><section>', self::FINAL_URL );

		$this->assertFalse( $result['found'] );
	}

	/**
	 * Input over 1 MB is refused as no event data.
	 */
	public function test_oversized_input_is_refused() {
		$html   = $this->page_with_json_ld( wp_json_encode( array( '@type' => 'Event', 'name' => 'Big' ) ) ) . str_repeat( ' ', 1048577 );
		$result = Orbit_Event_Import_Parser::parse( $html, self::FINAL_URL );

		$this->assertFalse( $result['found'] );
		$this->assertSame( 'no_event_data', $result['reason'] );
		$this->assertSame( array(), $result['prefill'] );
	}
}
