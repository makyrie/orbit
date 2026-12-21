<?php
/**
 * Tests for the poster's Edit links outside the Manage page: the owner bar
 * on their own activity page and the Edit link on their own dashboard cards.
 *
 * @package Orbit
 */

class OrbitOwnerEditLinksTest extends WP_UnitTestCase {

	/**
	 * The poster who owns the activities.
	 *
	 * @var int
	 */
	private $owner_id;

	/**
	 * The owner's profile ID.
	 *
	 * @var int
	 */
	private $profile_id;

	/**
	 * An active activity belonging to the owner.
	 *
	 * @var int
	 */
	private $activity_id;

	public function set_up() {
		parent::set_up();

		$this->owner_id   = self::factory()->user->create( array( 'role' => 'orbit_poster' ) );
		$this->profile_id = Orbit_Profile::create(
			array(
				'user_id'      => $this->owner_id,
				'slug'         => 'edit-links-poster',
				'display_name' => 'Edit Links Poster',
			)
		);

		$this->activity_id = $this->create_activity( $this->profile_id, 'Owner picnic' );
	}

	public function tear_down() {
		set_query_var( 'orbit_current_activity', null );
		wp_set_current_user( 0 );
		parent::tear_down();
	}

	/**
	 * Create an upcoming activity for a profile.
	 *
	 * @param int    $profile_id Profile ID.
	 * @param string $title      Activity title.
	 * @return int Activity ID.
	 */
	private function create_activity( $profile_id, $title ) {
		return Orbit_Activity::create(
			array(
				'profile_id' => $profile_id,
				'tier'       => 2,
				'title'      => $title,
				'date_time'  => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);
	}

	/**
	 * Render the activity page for an activity as a given user.
	 *
	 * @param int $activity_id Activity ID.
	 * @param int $user_id     Viewer, or 0 for logged out.
	 * @return string
	 */
	private function render_activity_page( $activity_id, $user_id ) {
		wp_set_current_user( $user_id );
		set_query_var( 'orbit_current_activity', Orbit_Activity::get( $activity_id ) );
		return Orbit_Shortcodes::activity( array() );
	}

	/**
	 * The edit URL for an activity, as the page escapes it.
	 *
	 * @param int $activity_id Activity ID.
	 * @return string
	 */
	private function edit_href( $activity_id ) {
		return esc_url( home_url( '/edit-activity/?id=' . $activity_id ) );
	}

	public function test_owner_sees_edit_and_cancel_on_their_activity_page() {
		$output = $this->render_activity_page( $this->activity_id, $this->owner_id );

		$this->assertStringContainsString( 'orbit-notice-owner', $output );
		$this->assertStringContainsString( 'This is your activity.', $output );
		$this->assertStringContainsString( 'href="' . $this->edit_href( $this->activity_id ) . '"', $output );
		$this->assertStringContainsString( 'data-orbit-cancel="' . $this->activity_id . '"', $output );
	}

	public function test_cancelled_activity_keeps_edit_but_drops_cancel() {
		Orbit_Activity::cancel( $this->activity_id );

		$output = $this->render_activity_page( $this->activity_id, $this->owner_id );

		$this->assertStringContainsString( 'href="' . $this->edit_href( $this->activity_id ) . '"', $output );
		$this->assertStringNotContainsString( 'data-orbit-cancel', $output );
	}

	public function test_subscriber_and_visitor_see_no_owner_controls() {
		$subscriber_id = self::factory()->user->create( array( 'role' => 'orbit_subscriber' ) );
		$subscription  = Orbit_Subscription::subscribe(
			array(
				'user_id'    => $subscriber_id,
				'profile_id' => $this->profile_id,
			)
		);
		Orbit_Subscription::approve( $subscription );

		foreach ( array( $subscriber_id, 0 ) as $viewer_id ) {
			$output = $this->render_activity_page( $this->activity_id, $viewer_id );

			$this->assertStringNotContainsString( 'orbit-notice-owner', $output );
			$this->assertStringNotContainsString( '/edit-activity/', $output );
			$this->assertStringNotContainsString( 'data-orbit-cancel', $output );
		}
	}

	public function test_dashboard_shows_edit_only_on_the_viewers_own_activities() {
		$other_poster_id  = self::factory()->user->create( array( 'role' => 'orbit_poster' ) );
		$other_profile_id = Orbit_Profile::create(
			array(
				'user_id'      => $other_poster_id,
				'slug'         => 'edit-links-other',
				'display_name' => 'Other Poster',
			)
		);
		$other_activity   = $this->create_activity( $other_profile_id, 'Someone else picnic' );

		$subscription = Orbit_Subscription::subscribe(
			array(
				'user_id'    => $this->owner_id,
				'profile_id' => $other_profile_id,
			)
		);
		Orbit_Subscription::approve( $subscription );

		wp_set_current_user( $this->owner_id );
		$output = Orbit_Shortcodes::dashboard( array() );

		// Both cards render; only the owner's carries an Edit link.
		$this->assertStringContainsString( 'Someone else picnic', $output );
		$this->assertStringContainsString( 'href="' . $this->edit_href( $this->activity_id ) . '"', $output );
		$this->assertStringContainsString( 'aria-label="Edit Owner picnic"', $output );
		$this->assertStringNotContainsString( $this->edit_href( $other_activity ), $output );
	}
}
