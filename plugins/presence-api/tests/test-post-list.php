<?php
/**
 * Tests for the post list "Editors" column.
 *
 * @package Presence_API
 *
 * @group presence
 *
 * @covers ::wp_presence_register_post_list_columns
 * @covers ::wp_presence_add_editors_column
 * @covers ::wp_presence_render_editors_column
 * @covers ::wp_presence_editors_column_css
 * @covers ::wp_presence_post_list_editors
 * @covers ::wp_presence_editors_stack
 * @covers ::wp_presence_editors_column_heartbeat_received
 */
class WP_Test_Presence_Post_List extends WP_Presence_UnitTestCase {

	private static $editor_id;
	private static $subscriber_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$editor_id     = $factory->user->create( array( 'role' => 'editor' ) );
		self::$subscriber_id = $factory->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * Renders the column for a post and returns the buffered output.
	 *
	 * @param int $post_id The post to render the column for.
	 * @return string The rendered markup.
	 */
	private function render_column( $post_id ) {
		ob_start();
		wp_presence_render_editors_column( 'presence_editors', $post_id );
		return ob_get_clean();
	}

	public function test_registers_columns_only_for_presence_supporting_post_types() {
		// Public, but does not support presence: excluded by the in-loop check.
		register_post_type(
			'no_presence',
			array(
				'public'   => true,
				'supports' => array( 'title' ),
			)
		);
		// Not public, but has a list screen, as core's list tables key off show_ui.
		register_post_type( 'private_type', array( 'show_ui' => true ) );
		register_post_type( 'no_ui', array( 'show_ui' => false ) );
		add_post_type_support( 'no_ui', 'presence' );

		wp_set_current_user( self::$editor_id );
		wp_presence_register_post_list_columns();

		$this->assertNotFalse( has_filter( 'manage_post_posts_columns', 'wp_presence_add_editors_column' ) );
		$this->assertNotFalse( has_action( 'manage_post_posts_custom_column', 'wp_presence_render_editors_column' ) );
		$this->assertFalse( has_filter( 'manage_no_presence_posts_columns', 'wp_presence_add_editors_column' ) );
		$this->assertNotFalse( has_filter( 'manage_private_type_posts_columns', 'wp_presence_add_editors_column' ) );
		$this->assertFalse( has_filter( 'manage_no_ui_posts_columns', 'wp_presence_add_editors_column' ) );
		$this->assertNotFalse( has_action( 'admin_enqueue_scripts', 'wp_presence_editors_column_css' ) );

		unregister_post_type( 'no_presence' );
		unregister_post_type( 'private_type' );
		unregister_post_type( 'no_ui' );
	}

	public function test_does_not_register_columns_without_edit_posts_capability() {
		wp_set_current_user( self::$subscriber_id );
		wp_presence_register_post_list_columns();

		$this->assertFalse( has_filter( 'manage_post_posts_columns', 'wp_presence_add_editors_column' ) );
	}

	public function test_add_editors_column_inserts_before_date_and_preserves_others() {
		$columns = array(
			'cb'    => '<input type="checkbox" />',
			'title' => 'Title',
			'date'  => 'Date',
		);

		$result = wp_presence_add_editors_column( $columns );
		$keys   = array_keys( $result );

		$this->assertSame( array( 'cb', 'title', 'presence_editors', 'date' ), $keys );
		$this->assertSame( 'Title', $result['title'] );
	}

	public function test_add_editors_column_appends_when_no_date_column() {
		$columns = array(
			'cb'    => '<input type="checkbox" />',
			'title' => 'Title',
		);

		$result = wp_presence_add_editors_column( $columns );
		$keys   = array_keys( $result );

		$this->assertSame( 'presence_editors', end( $keys ) );
	}

	/**
	 * The column caches presence for the whole page load in a function-local
	 * static that is never reset, including between test methods in the same
	 * process. Every case — no presence, one editor, several editors,
	 * escaping, and the column-name guard — is exercised in one pass here,
	 * matching how the list table actually calls it: once per row within a
	 * single request.
	 */
	public function test_render_editors_column() {
		wp_set_current_user( self::$editor_id );

		$post_none    = self::factory()->post->create();
		$post_one     = self::factory()->post->create();
		$post_many    = self::factory()->post->create();
		$post_deleted = self::factory()->post->create();

		$editor_2_id = self::factory()->user->create(
			array(
				'role'         => 'editor',
				'display_name' => 'Bob "><script>alert(1)</script>',
			)
		);
		$deleted_id  = self::factory()->user->create( array( 'role' => 'editor' ) );
		$agent_id    = self::factory()->user->create( array( 'role' => 'editor' ) );
		add_filter(
			'wp_presence_is_agent_user',
			static function ( $is_agent, $user_id ) use ( $agent_id ) {
				return $agent_id === $user_id ? true : $is_agent;
			},
			10,
			2
		);

		wp_set_presence( wp_presence_post_room( $post_one ), 'lock-1', array(), array( 'user_id' => self::$editor_id ) );
		wp_set_presence( wp_presence_post_room( $post_many ), 'lock-1', array(), array( 'user_id' => self::$editor_id ) );
		wp_set_presence( wp_presence_post_room( $post_many ), 'lock-2', array(), array( 'user_id' => $editor_2_id ) );
		wp_set_presence(
			wp_presence_post_room( $post_one ),
			'agent-' . $agent_id,
			array(),
			array(
				'user_id'    => $agent_id,
				'expires_in' => 60,
			)
		);
		wp_set_presence( wp_presence_post_room( $post_deleted ), 'lock-3', array(), array( 'user_id' => $deleted_id ) );

		// Matches the postType/ prefix query but not the room format, so it is
		// skipped while the map is built rather than mapped to a post.
		wp_set_presence( 'postType/malformed', 'lock-4', array(), array( 'user_id' => self::$editor_id ) );

		if ( is_multisite() ) {
			require_once ABSPATH . 'wp-admin/includes/ms.php';
			wpmu_delete_user( $deleted_id );
		} else {
			wp_delete_user( $deleted_id );
		}

		// Deletion now clears this row; re-write it to test the fallback rendering.
		wp_set_presence( wp_presence_post_room( $post_deleted ), 'lock-3', array(), array( 'user_id' => $deleted_id ) );

		$this->assertSame( '', $this->render_column( $post_none ) );

		$agent = get_userdata( $agent_id );

		$one_output = $this->render_column( $post_one );
		$this->assertSame( 2, substr_count( $one_output, '<img' ) );
		$this->assertStringContainsString( 'title="' . esc_attr( $agent->display_name ) . ' (agent)"', $one_output );

		$many_output = $this->render_column( $post_many );
		$this->assertSame( 2, substr_count( $many_output, '<img' ) );
		$this->assertStringNotContainsString( '<script>', $many_output );

		// The row survives its user, so the stack renders but holds no avatar.
		$deleted_output = $this->render_column( $post_deleted );
		$this->assertStringContainsString( 'presence-editors-stack', $deleted_output );
		$this->assertStringNotContainsString( '<img', $deleted_output );

		ob_start();
		wp_presence_render_editors_column( 'some_other_column', $post_many );
		$this->assertSame( '', ob_get_clean() );

		wp_set_current_user( self::$subscriber_id );
		$this->assertSame( '', $this->render_column( $post_many ), 'Who is editing stays with those who could edit it too.' );
	}

	/**
	 * Four faces fit the column; a fifth editor folds the rest into a count that names them.
	 */
	public function test_more_than_four_editors_show_three_faces_and_a_count() {
		$four = self::factory()->post->create();
		$five = self::factory()->post->create();

		foreach ( array( 'Ana', 'Ben', 'Cy', 'Dee', 'Eli' ) as $index => $name ) {
			$user_id = self::factory()->user->create(
				array(
					'role'         => 'editor',
					'display_name' => $name,
				)
			);
			wp_set_presence( wp_presence_post_room( $five ), 'editor-' . $user_id, array(), array( 'user_id' => $user_id ) );
			if ( $index < 4 ) {
				wp_set_presence( wp_presence_post_room( $four ), 'editor-' . $user_id, array(), array( 'user_id' => $user_id ) );
			}
		}

		$map    = wp_presence_post_list_editors();
		$output = wp_presence_editors_stack( $map[ $four ] );
		$this->assertSame( 4, substr_count( $output, '<img' ) );
		$this->assertStringNotContainsString( 'presence-editors-more', $output );

		$output = wp_presence_editors_stack( $map[ $five ] );
		$this->assertSame( 3, substr_count( $output, '<img' ) );
		// Databases return the room in different orders, so check the folded names are the two without a face.
		$this->assertMatchesRegularExpression( '#<span class="presence-editors-more" title="(\w+) and (\w+)" aria-hidden="true">\+2</span><span class="screen-reader-text">\1 and \2</span>#', $output, 'Screen readers hear the folded names, not "+2".' );
		preg_match( '#title="(\w+) and (\w+)"#', $output, $matches );
		$this->assertStringNotContainsString( 'alt="' . $matches[1] . '"', $output );
		$this->assertStringNotContainsString( 'alt="' . $matches[2] . '"', $output );
	}

	public function test_editors_column_css_enqueues_only_on_edit_php() {
		wp_presence_editors_column_css( 'upload.php' );
		$this->assertFalse( wp_style_is( 'presence-post-list', 'enqueued' ) );

		wp_presence_editors_column_css( 'edit.php' );
		$this->assertTrue( wp_style_is( 'presence-post-list', 'enqueued' ) );
	}

	public function test_each_heartbeat_sends_fresh_editors_cells_for_the_rows_on_screen() {
		wp_set_current_user( self::$editor_id );

		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$empty = self::factory()->post->create();
		register_post_type(
			'no_presence',
			array(
				'show_ui'  => true,
				'supports' => array( 'title' ),
			)
		);
		$other = self::factory()->post->create( array( 'post_type' => 'no_presence' ) );

		wp_set_presence( wp_presence_post_room( $page ), 'editor-1', array(), array( 'user_id' => self::$editor_id ) );

		$response = wp_presence_editors_column_heartbeat_received(
			array(),
			array( 'wp-check-locked-posts' => array( 'post-' . $page, 'post-' . $empty, 'post-' . $other, array( 'post-1' ) ) )
		);
		$cells    = $response['presence-fragments']['editors'];

		$this->assertSame( 1, substr_count( $cells[ 'post-' . $page ], '<img' ) );
		$this->assertSame( '', $cells[ 'post-' . $empty ], 'An empty cell clears whoever left.' );
		$this->assertArrayNotHasKey( 'post-' . $other, $cells );
		$this->assertSame( array( 'kept' => 1 ), wp_presence_editors_column_heartbeat_received( array( 'kept' => 1 ), array( 'wp-check-locked-posts' => 'post-' . $page ) ) );

		wp_set_current_user( self::$subscriber_id );
		$this->assertSame( array(), wp_presence_editors_column_heartbeat_received( array(), array( 'wp-check-locked-posts' => array( 'post-' . $page ) ) ) );

		unregister_post_type( 'no_presence' );
	}

	/**
	 * @covers ::wp_presence_editors_column_heartbeat_received
	 */
	public function test_heartbeat_respects_room_access_filter() {
		wp_set_current_user( self::$editor_id );
		$post_id = self::factory()->post->create();
		$room    = wp_presence_post_room( $post_id );
		wp_set_presence( $room, 'editor-1', array(), array( 'user_id' => self::$editor_id ) );

		add_filter(
			'wp_can_access_presence_room',
			static function ( $can_access, $checked_room ) use ( $room ) {
				return $checked_room === $room ? false : $can_access;
			},
			10,
			2
		);

		$response = wp_presence_editors_column_heartbeat_received(
			array(),
			array( 'wp-check-locked-posts' => array( 'post-' . $post_id ) )
		);

		$this->assertSame( array(), $response );
	}
}
