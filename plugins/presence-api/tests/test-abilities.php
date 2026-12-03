<?php
/**
 * Tests for the presence abilities.
 *
 * @package Presence_API
 *
 * @group presence
 */
class WP_Test_Presence_Abilities extends WP_Presence_UnitTestCase {

	private static $editor_id;
	private static $editor_2_id;
	private static $subscriber_id;
	private static $post_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$editor_id     = $factory->user->create( array( 'role' => 'editor' ) );
		self::$editor_2_id   = $factory->user->create( array( 'role' => 'editor' ) );
		self::$subscriber_id = $factory->user->create( array( 'role' => 'subscriber' ) );
		self::$post_id       = $factory->post->create();
	}

	// Dropped after each test, as core's REST tests do, so this file is not the one that registers every route for the run.
	public function tear_down() {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * @covers ::wp_presence_register_abilities
	 * @covers ::wp_presence_register_ability_category
	 */
	public function test_both_abilities_are_read_only() {
		foreach ( array( 'presence-api/get-post-presence', 'presence-api/get-room-presence' ) as $name ) {
			$this->assertTrue( wp_get_ability( $name )->get_meta_item( 'annotations' )['readonly'], $name );
		}
	}

	/**
	 * @covers ::wp_presence_register_abilities
	 * @covers ::wp_presence_get_room_for_ability
	 */
	public function test_the_post_ability_returns_who_is_in_the_post() {
		wp_set_presence( wp_presence_post_room( self::$post_id ), 'editor-2', array(), array( 'user_id' => self::$editor_2_id ) );
		wp_set_current_user( self::$editor_id );

		$entries = wp_get_ability( 'presence-api/get-post-presence' )->execute( array( 'post_id' => self::$post_id ) );

		$this->assertSame( array( 'editor-2' ), wp_list_pluck( $entries, 'client_id' ) );
	}

	/**
	 * @covers ::wp_presence_register_abilities
	 */
	public function test_a_caller_who_cannot_edit_the_post_is_refused() {
		wp_set_current_user( self::$subscriber_id );

		$result = wp_get_ability( 'presence-api/get-post-presence' )->execute( array( 'post_id' => self::$post_id ) );

		$this->assertWPError( $result );
	}

	/**
	 * A caller who cannot list users sees no other user's screen, just as over REST.
	 *
	 * @covers ::wp_presence_register_abilities
	 * @covers ::wp_presence_get_room_for_ability
	 */
	public function test_the_room_ability_hides_where_another_user_is() {
		wp_set_presence( wp_presence_admin_room(), 'user-' . self::$editor_2_id, array( 'screen' => 'dashboard' ), array( 'user_id' => self::$editor_2_id ) );
		wp_set_current_user( self::$editor_id );

		$entries = wp_get_ability( 'presence-api/get-room-presence' )->execute( array( 'room' => wp_presence_admin_room() ) );

		$this->assertCount( 1, $entries );
		$this->assertSame( array(), $entries[0]['data'] );
	}

	/**
	 * @covers ::wp_presence_register_abilities
	 * @covers ::wp_presence_get_room_for_ability
	 */
	public function test_the_room_ability_returns_the_route_error() {
		$refuse = static function () {
			return new WP_Error( 'rest_presence_unavailable', 'Unavailable.', array( 'status' => 503 ) );
		};
		add_filter( 'rest_pre_dispatch', $refuse );
		wp_set_current_user( self::$editor_id );

		$result = wp_get_ability( 'presence-api/get-room-presence' )->execute( array( 'room' => wp_presence_admin_room() ) );

		$this->assertWPError( $result );
		$this->assertSame( 'rest_presence_unavailable', $result->get_error_code() );
	}

	/**
	 * @covers ::wp_presence_register_abilities
	 * @covers ::wp_presence_get_room_for_ability
	 */
	public function test_the_room_ability_returns_more_than_one_page() {
		$room = wp_presence_post_room( self::$post_id );
		for ( $i = 0; $i < 101; $i++ ) {
			wp_set_presence( $room, 'editor-' . $i, array(), array( 'user_id' => self::$editor_2_id ) );
		}
		wp_set_current_user( self::$editor_id );

		$entries = wp_get_ability( 'presence-api/get-room-presence' )->execute( array( 'room' => $room ) );

		$this->assertCount( 101, $entries );
	}

	/**
	 * @covers ::wp_presence_register_abilities
	 * @covers ::wp_presence_get_room_for_ability
	 */
	public function test_a_heartbeat_between_pages_does_not_duplicate_or_omit_an_entry() {
		global $wpdb;

		$room = wp_presence_post_room( self::$post_id );
		for ( $i = 0; $i < 101; $i++ ) {
			wp_set_presence( $room, 'editor-' . $i, array(), array( 'user_id' => self::$editor_2_id ) );
			$wpdb->update(
				$wpdb->presence,
				array( 'date_gmt' => gmdate( 'Y-m-d H:i:s', time() - $i ) ),
				array(
					'room'      => $room,
					'client_id' => 'editor-' . $i,
				),
				array( '%s' ),
				array( '%s', '%s' )
			);
		}

		$page_count = 0;
		$heartbeat  = static function ( $response, $server, $request ) use ( &$page_count, $room, $wpdb ) {
			if ( '/wp-presence/v1/presence' !== $request->get_route() ) {
				return $response;
			}

			++$page_count;
			if ( 2 === $page_count ) {
				$wpdb->update(
					$wpdb->presence,
					array( 'date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 60 ) ),
					array(
						'room'      => $room,
						'client_id' => 'editor-100',
					),
					array( '%s' ),
					array( '%s', '%s' )
				);
			}

			return $response;
		};
		add_filter( 'rest_pre_dispatch', $heartbeat, 10, 3 );

		try {
			wp_set_current_user( self::$editor_id );
			$entries = wp_get_ability( 'presence-api/get-room-presence' )->execute( array( 'room' => $room ) );
		} finally {
			remove_filter( 'rest_pre_dispatch', $heartbeat, 10 );
		}

		$client_ids          = wp_list_pluck( $entries, 'client_id' );
		$expected_client_ids = array_map(
			static function ( $i ) {
				return 'editor-' . $i;
			},
			range( 0, 100 )
		);
		sort( $client_ids );
		sort( $expected_client_ids );
		$this->assertSame( $expected_client_ids, $client_ids );
		$this->assertSame( 2, $page_count );
	}
}
