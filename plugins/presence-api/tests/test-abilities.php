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

	/**
	 * @covers ::wp_presence_register_abilities
	 */
	public function test_both_abilities_are_read_only() {
		foreach ( array( 'presence-api/get-post-presence', 'presence-api/get-room-presence' ) as $name ) {
			$ability = wp_get_ability( $name );

			$this->assertInstanceOf( WP_Ability::class, $ability, $name );
			$this->assertTrue( $ability->get_meta_item( 'annotations' )['readonly'], $name );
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
		$this->assertSame( self::$editor_2_id, $entries[0]['user_id'] );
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
	 * The REST route blanks another user's screen for a caller who cannot list users, and the ability must too.
	 *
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
}
