<?php
/**
 * Asset cache-busting version.
 *
 * Front-end assets are cached for 7 days, so their `?ver=` has to follow the
 * file, not ORBIT_VERSION (which only moves for policy changes).
 *
 * @package Orbit
 */

class OrbitAssetVersionTest extends WP_UnitTestCase {

	public function test_version_is_the_files_modified_time() {
		$path = 'assets/js/orbit-forms.js';

		$this->assertSame( (string) filemtime( ORBIT_PLUGIN_DIR . $path ), orbit_asset_version( $path ) );
	}

	public function test_missing_file_falls_back_to_the_plugin_version() {
		$this->assertSame( ORBIT_VERSION, orbit_asset_version( 'assets/js/does-not-exist.js' ) );
	}

	public function test_enqueued_assets_carry_their_file_version() {
		$page_id = self::factory()->post->create(
			array(
				'post_type' => 'page',
				'post_name' => 'new-activity',
			)
		);
		$this->go_to( get_permalink( $page_id ) );

		orbit_enqueue_scripts();

		$this->assertSame( orbit_asset_version( 'assets/js/orbit-forms.js' ), wp_scripts()->registered['orbit-forms']->ver );
		$this->assertSame( orbit_asset_version( 'assets/css/orbit.css' ), wp_styles()->registered['orbit']->ver );
	}
}
