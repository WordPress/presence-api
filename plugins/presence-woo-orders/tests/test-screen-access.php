<?php
/**
 * Tests that only people who can edit orders read or mark an order's screen revision.
 *
 * @package Presence_Woo_Orders
 *
 * @group presence
 */

class WP_Test_Presence_Woo_Orders_Screen_Access extends WP_Presence_UnitTestCase {

	/**
	 * Someone who can edit orders.
	 *
	 * @var int
	 */
	private static $manager_id;

	/**
	 * A Contributor, who edits posts but not orders.
	 *
	 * @var int
	 */
	private static $contributor_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$manager_id = $factory->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Sam Manager',
			)
		);
		get_userdata( self::$manager_id )->add_cap( 'edit_shop_orders' );
		self::$contributor_id = $factory->user->create( array( 'role' => 'contributor' ) );
	}

	public function set_up() {
		parent::set_up();
		// The base class's TRUNCATE commits, so a revision saved by an earlier test outlives its rollback.
		delete_option( 'wp_presence_screen_revisions' );
	}

	/**
	 * Sends a Heartbeat tick pinging a screen key as a user.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $screen_key Screen key.
	 * @return array The Heartbeat response.
	 */
	private function ping( $user_id, $screen_key ) {
		wp_set_current_user( $user_id );

		return apply_filters( 'heartbeat_received', array(), array( 'presence-screen-ping' => array( 'key' => $screen_key ) ), 'dashboard' );
	}

	/**
	 * Asks the REST API to mark a screen stale as a user.
	 *
	 * @param int    $user_id    User ID.
	 * @param string $screen_key Screen key.
	 * @param string $route      Route, which WordPress matches whatever its case.
	 * @return WP_REST_Response The response.
	 */
	private function mark_stale( $user_id, $screen_key, $route = '/wp-presence/v1/presence/screen-revisions/stale' ) {
		wp_set_current_user( $user_id );
		$request = new WP_REST_Request( 'POST', $route );
		$request->set_param( 'screen_key', $screen_key );

		return rest_do_request( $request );
	}

	/**
	 * @covers ::wp_presence_woo_orders_withhold_screen_revision
	 * @covers ::wp_presence_woo_orders_is_order_screen_key
	 */
	public function test_heartbeat_withholds_who_changed_an_order_from_someone_who_cant_edit_orders() {
		wp_set_current_user( self::$manager_id );
		do_action( 'woocommerce_update_order', 72 );

		$this->assertArrayNotHasKey( 'presence-screen-rev', $this->ping( self::$contributor_id, 'wc/order/72' ) );
	}

	/**
	 * @covers ::wp_presence_woo_orders_withhold_screen_revision
	 */
	public function test_heartbeat_tells_someone_who_can_edit_orders_who_changed_it() {
		wp_set_current_user( self::$manager_id );
		do_action( 'woocommerce_update_order', 72 );

		$response = $this->ping( self::$manager_id, 'wc/order/72' );

		$this->assertSame( 'Sam Manager', $response['presence-screen-rev']['actor_name'] );
	}

	/**
	 * Otherwise anyone who edits posts could warn about a change nobody made.
	 *
	 * @covers ::wp_presence_woo_orders_guard_stale_route
	 */
	public function test_rest_wont_let_someone_who_cant_edit_orders_mark_an_order_stale() {
		$response = $this->mark_stale( self::$contributor_id, 'wc/order/72' );

		$this->assertSame( 403, $response->get_status() );
		$this->assertNull( wp_presence_get_screen_revision( 'wc/order/72' ) );
	}

	/**
	 * @covers ::wp_presence_woo_orders_guard_stale_route
	 */
	public function test_rest_wont_be_sidestepped_by_the_routes_case() {
		$this->assertSame( 403, $this->mark_stale( self::$contributor_id, 'wc/order/72', '/WP-Presence/v1/Presence/Screen-Revisions/Stale' )->get_status() );
	}

	/**
	 * @covers ::wp_presence_woo_orders_guard_stale_route
	 */
	public function test_rest_lets_someone_who_can_edit_orders_mark_an_order_stale() {
		$this->assertSame( 200, $this->mark_stale( self::$manager_id, 'wc/order/72' )->get_status() );
	}

	/**
	 * @covers ::wp_presence_woo_orders_guard_stale_route
	 * @covers ::wp_presence_woo_orders_is_order_screen_key
	 */
	public function test_rest_leaves_other_plugins_keys_to_presence_api() {
		$this->assertSame( 200, $this->mark_stale( self::$contributor_id, 'my-plugin/thing/1' )->get_status() );
	}
}
