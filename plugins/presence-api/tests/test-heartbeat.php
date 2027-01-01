<?php
/**
 * Tests for the heartbeat presence write path.
 *
 * @package Presence_API
 *
 * @group presence
 */
class WP_Test_Presence_Heartbeat extends WP_Presence_UnitTestCase {

	private static $editor_id;
	private static $subscriber_id;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$editor_id     = $factory->user->create( array( 'role' => 'editor' ) );
		self::$subscriber_id = $factory->user->create( array( 'role' => 'subscriber' ) );
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_admin_heartbeat_writes_presence() {
		wp_set_current_user( self::$editor_id );

		$response = wp_presence_admin_heartbeat_received(
			array( 'existing' => true ),
			array(
				'presence-ping' => array(
					'screen' => 'dashboard',
				),
			),
			'dashboard'
		);

		$entries = wp_get_presence( 'admin/online' );

		$this->assertCount( 1, $entries );
		$this->assertSame( self::$editor_id, (int) $entries[0]->user_id );
		$this->assertSame( 'user-' . self::$editor_id, $entries[0]->client_id );
		$this->assertSame( 'dashboard', $entries[0]->data['screen'] );

		// The write path must not touch the response payload.
		$this->assertSame( array( 'existing' => true ), $response );
	}

	/**
	 * Any author can send the ping, and the title lands in every other admin's
	 * admin bar, so an uncapped one makes their pages as heavy as the sender likes.
	 *
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_an_oversized_ping_is_cut_to_size_before_it_is_stored() {
		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping' => array(
					'screen' => 'front' . str_repeat( 'a', 1000 ),
					'title'  => str_repeat( 'A', 100000 ),
				),
			),
			'front'
		);

		$entries = wp_get_presence( wp_presence_admin_room() );

		$this->assertSame( WP_PRESENCE_MAX_KEY_LENGTH, strlen( $entries[0]->data['screen'] ) );
		$this->assertSame( 200, strlen( $entries[0]->data['title'] ) );
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_a_role_that_edits_only_pages_writes_presence() {
		$user = self::factory()->user->create_and_get( array( 'role' => 'subscriber' ) );
		$user->add_cap( 'edit_pages' );
		wp_set_current_user( $user->ID );

		wp_presence_admin_heartbeat_received(
			array(),
			array( 'presence-ping' => array( 'screen' => 'edit-page' ) ),
			'edit-page'
		);

		$this->assertCount( 1, wp_get_presence( wp_presence_admin_room() ) );
	}

	/**
	 * Core pins an unfocused tab to a 120-second interval no client-side call can
	 * shorten, leaving the TTL as the only thing holding it in its room.
	 *
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_presence_outlives_the_unfocused_heartbeat_interval() {
		global $wpdb;

		// scheduleNextTick() in wp-includes/js/heartbeat.js.
		$unfocused_interval = 120;

		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array( 'presence-ping' => array( 'screen' => 'dashboard' ) ),
			'dashboard'
		);

		$wpdb->update(
			$wpdb->presence,
			array( 'date_gmt' => gmdate( 'Y-m-d H:i:s', time() - $unfocused_interval ) ),
			array( 'client_id' => 'user-' . self::$editor_id ),
			array( '%s' ),
			array( '%s' )
		);

		$this->assertCount(
			1,
			wp_get_presence( wp_presence_admin_room() ),
			'A tab pinging at the unfocused interval must not expire between ticks.'
		);
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_admin_heartbeat_ignores_without_ping() {
		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received( array(), array(), 'dashboard' );

		$this->assertCount( 0, wp_get_presence( 'admin/online' ) );
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 * @covers ::wp_presence_ping_keeps_alive
	 */
	public function test_admin_heartbeat_leaves_the_row_to_a_transport_holding_it() {
		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping' => array(
					'screen'    => 'dashboard',
					'keepalive' => 'false',
				),
			),
			'dashboard'
		);

		$this->assertCount( 0, wp_get_presence( 'admin/online' ) );
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_admin_heartbeat_requires_edit_posts() {
		wp_set_current_user( self::$subscriber_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping' => array(
					'screen' => 'dashboard',
				),
			),
			'dashboard'
		);

		$this->assertCount( 0, wp_get_presence( 'admin/online' ) );
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_admin_heartbeat_records_post_status() {
		register_post_type( 'book', array( 'show_ui' => true ) );
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'book',
				'post_status' => 'draft',
			)
		);

		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping'        => array(
					'screen' => 'book',
				),
				'wp-refresh-post-lock' => array(
					'post_id' => $post_id,
				),
			),
			'book'
		);

		$entries = wp_get_presence( 'admin/online' );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'draft', $entries[0]->data['post_status'] );

		unregister_post_type( 'book' );
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 * @covers ::wp_presence_admin_state
	 */
	public function test_admin_heartbeat_records_front_end_context() {
		$post_id = self::factory()->post->create();

		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping' => array(
					'screen'  => 'front',
					'title'   => 'Hello world!',
					'post_id' => $post_id,
				),
			),
			'front'
		);

		$entries = wp_get_presence( 'admin/online' );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'Hello world!', $entries[0]->data['title'] );
		$this->assertSame( $post_id, $entries[0]->data['post_id'] );
	}

	/**
	 * @covers ::wp_presence_admin_heartbeat_received
	 * @covers ::wp_presence_screen_object_id
	 */
	public function test_admin_heartbeat_records_only_an_object_the_user_can_edit() {
		$comment_id = self::factory()->comment->create();
		$admin_id   = self::factory()->user->create( array( 'role' => 'administrator' ) );

		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping' => array(
					'screen'    => 'comment',
					'object_id' => $comment_id,
				),
			),
			'comment'
		);
		$this->assertSame( $comment_id, wp_get_presence( 'admin/online' )[0]->data['object_id'] );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping' => array(
					'screen'    => 'user-edit',
					'object_id' => $admin_id,
				),
			),
			'user-edit'
		);
		$this->assertArrayNotHasKey( 'object_id', wp_get_presence( 'admin/online' )[0]->data );
	}

	/**
	 * A relay writes with no one signed in, so the user it names decides what is stored.
	 *
	 * @covers ::wp_presence_admin_state
	 * @covers ::wp_presence_screen_object_id
	 */
	public function test_admin_state_stores_what_the_named_user_can_see() {
		$post_id    = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$comment_id = self::factory()->comment->create();
		wp_set_current_user( 0 );

		$this->assertSame(
			array(
				'screen'      => 'post',
				'post_status' => 'draft',
			),
			wp_presence_admin_state(
				'post',
				array(
					'post_id' => $post_id,
					'user_id' => self::$editor_id,
				)
			)
		);
		$this->assertSame(
			array(
				'screen'    => 'comment',
				'object_id' => $comment_id,
			),
			wp_presence_admin_state(
				'comment',
				array(
					'object_id' => $comment_id,
					'user_id'   => self::$editor_id,
				)
			)
		);
		$this->assertSame(
			array( 'screen' => 'post' ),
			wp_presence_admin_state(
				'post',
				array(
					'post_id' => $post_id,
					'user_id' => self::$subscriber_id,
				)
			)
		);
	}

	/**
	 * The write must land before the hash reads the room on the same filter.
	 *
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_admin_heartbeat_runs_before_the_online_hash() {
		$this->assertLessThan(
			has_filter( 'heartbeat_received', 'wp_presence_online_hash_heartbeat_received' ),
			has_filter( 'heartbeat_received', 'wp_presence_admin_heartbeat_received' )
		);
	}

	/**
	 * Writes a ping and returns the hash handler's reply, as heartbeat_received does.
	 *
	 * @param string $hash The hash the client last saw.
	 * @return array The Heartbeat response.
	 */
	private function hash_tick( $hash = '' ) {
		$data = array( 'presence-ping' => array( 'screen' => 'dashboard' ) );
		if ( $hash ) {
			$data['presence-online-hash'] = $hash;
		}

		wp_presence_admin_heartbeat_received( array(), $data, 'dashboard' );

		return wp_presence_online_hash_heartbeat_received( array(), $data );
	}

	/**
	 * @covers ::wp_presence_online_hash_heartbeat_received
	 */
	public function test_the_online_hash_skips_subscribers() {
		wp_set_current_user( self::$subscriber_id );

		$this->assertSame( array(), $this->hash_tick() );
	}

	/**
	 * @covers ::wp_presence_online_hash_heartbeat_received
	 */
	public function test_the_online_hash_reports_unchanged_until_the_room_changes() {
		$other_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_presence( wp_presence_admin_room(), 'user-' . $other_id, array( 'screen' => 'edit' ), array( 'user_id' => $other_id ) );
		wp_set_current_user( self::$editor_id );

		$hash = $this->hash_tick()['presence-online-hash'];

		$this->assertSame( array( 'presence-online-unchanged' => true ), $this->hash_tick( $hash ) );

		wp_remove_presence( wp_presence_admin_room(), 'user-' . $other_id );

		$this->assertNotSame( $hash, $this->hash_tick( $hash )['presence-online-hash'] );
	}

	/**
	 * @covers ::wp_presence_online_hash_heartbeat_received
	 */
	public function test_the_online_hash_changes_when_someone_moves_to_another_term() {
		$other_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_presence(
			wp_presence_admin_room(),
			'user-' . $other_id,
			array(
				'screen'    => 'edit-category',
				'object_id' => 1,
			),
			array( 'user_id' => $other_id )
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$hash = $this->hash_tick()['presence-online-hash'];
		wp_set_presence(
			wp_presence_admin_room(),
			'user-' . $other_id,
			array(
				'screen'    => 'edit-category',
				'object_id' => 2,
			),
			array( 'user_id' => $other_id )
		);

		$this->assertArrayHasKey( 'presence-online-hash', $this->hash_tick( $hash ) );
	}

	/**
	 * @covers ::wp_presence_online_hash_heartbeat_received
	 */
	public function test_the_online_hash_hides_where_a_hidden_user_moves() {
		$other_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_presence(
			wp_presence_admin_room(),
			'user-' . $other_id,
			array(
				'screen'  => 'front',
				'post_id' => 1,
			),
			array( 'user_id' => $other_id )
		);
		wp_set_current_user( self::$editor_id );

		$hash = $this->hash_tick()['presence-online-hash'];
		wp_set_presence(
			wp_presence_admin_room(),
			'user-' . $other_id,
			array(
				'screen'  => 'front',
				'post_id' => 2,
			),
			array( 'user_id' => $other_id )
		);

		$this->assertArrayHasKey( 'presence-online-unchanged', $this->hash_tick( $hash ) );
	}

	/**
	 * Every tick rewrites the pinging user's timestamp, which wp_get_presence() orders by.
	 *
	 * @covers ::wp_presence_online_hash_heartbeat_received
	 */
	public function test_the_online_hash_ignores_timestamps() {
		global $wpdb;

		$other_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_presence( wp_presence_admin_room(), 'user-' . $other_id, array( 'screen' => 'edit' ), array( 'user_id' => $other_id ) );
		wp_set_current_user( self::$editor_id );

		$hash = $this->hash_tick()['presence-online-hash'];

		$wpdb->update( $wpdb->presence, array( 'date_gmt' => gmdate( 'Y-m-d H:i:s', time() + 5 ) ), array( 'client_id' => 'user-' . $other_id ) );

		$this->assertArrayHasKey( 'presence-online-unchanged', $this->hash_tick( $hash ) );
	}

	/**
	 * @covers ::wp_presence_online_hash_heartbeat_received
	 */
	public function test_the_online_hash_skips_moves_the_viewer_cannot_see() {
		$other_id = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_presence( wp_presence_admin_room(), 'user-' . $other_id, array( 'screen' => 'edit' ), array( 'user_id' => $other_id ) );
		wp_set_current_user( self::$editor_id );

		$hash = $this->hash_tick()['presence-online-hash'];

		wp_set_presence( wp_presence_admin_room(), 'user-' . $other_id, array( 'screen' => 'upload' ), array( 'user_id' => $other_id ) );

		$this->assertArrayHasKey( 'presence-online-unchanged', $this->hash_tick( $hash ) );
	}

	/**
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_wp_presence_enqueue_heartbeat_ping() {
		wp_set_current_user( self::$editor_id );

		// Reset enqueued scripts.
		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();

		wp_presence_enqueue_heartbeat_ping();

		$this->assertTrue( wp_script_is( 'wp-presence-ping', 'enqueued' ) );

		$wp_scripts = wp_scripts();
		$this->assertArrayHasKey( 'wp-presence-ping', $wp_scripts->registered );

		// `presence-api.watchingRoom` and `presence-api.collaboratorsChanged`
		// go out through wp.hooks, so it has to be loaded first.
		$this->assertContains( 'wp-hooks', $wp_scripts->registered['wp-presence-ping']->deps );

		$extra = $wp_scripts->registered['wp-presence-ping']->extra;
		$this->assertArrayHasKey( 'before', $extra );

		$found_config = false;
		foreach ( $extra['before'] as $script ) {
			if ( $script && strpos( $script, 'window.wpPresenceConfig =' ) !== false ) {
				$found_config = true;
				break;
			}
		}
		$this->assertTrue( $found_config );
	}

	/**
	 * @covers ::wp_presence_register_packages_scripts
	 */
	public function test_wp_presence_register_packages_scripts() {
		$asset_file = WP_PRESENCE_PLUGIN_DIR . 'build/index.asset.php';
		$build_dir  = dirname( $asset_file );
		$fixture    = ! file_exists( $asset_file );
		$new_dir    = ! is_dir( $build_dir );
		if ( $fixture ) {
			wp_mkdir_p( $build_dir );
			file_put_contents( $asset_file, "<?php return array( 'dependencies' => array( 'react' ), 'version' => 'test' );" );
		}

		try {
			$scripts = new WP_Scripts();
			wp_presence_register_packages_scripts( $scripts );
		} finally {
			if ( $fixture ) {
				unlink( $asset_file );
			}
			if ( $new_dir ) {
				rmdir( $build_dir );
			}
		}

		$this->assertArrayHasKey( 'wp-presence', $scripts->registered );
		$this->assertContains( 'heartbeat', $scripts->registered['wp-presence']->deps );
		$this->assertContains( 'wp-core-data', $scripts->registered['wp-presence']->deps );
		$this->assertSame( 1, $scripts->get_data( 'wp-presence', 'group' ) );
	}

	/**
	 * @covers ::wp_presence_register_packages_scripts
	 */
	public function test_wp_presence_register_packages_scripts_without_build() {
		$asset_file = WP_PRESENCE_PLUGIN_DIR . 'build/index.asset.php';
		$moved      = file_exists( $asset_file ) && rename( $asset_file, $asset_file . '.bak' );

		try {
			$scripts = new WP_Scripts();
			wp_presence_register_packages_scripts( $scripts );
		} finally {
			if ( $moved ) {
				rename( $asset_file . '.bak', $asset_file );
			}
		}

		$this->assertArrayNotHasKey( 'wp-presence', $scripts->registered );
	}

	/**
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 * @covers ::wp_presence_get_heartbeat_idle_ticks
	 * @covers ::wp_presence_get_heartbeat_idle_interval
	 */
	public function test_ping_config_carries_idle_backoff_settings() {
		wp_set_current_user( self::$editor_id );

		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();
		wp_deregister_script( 'wp-presence-ping' );

		wp_presence_enqueue_heartbeat_ping();

		$config = $this->get_ping_config();

		$this->assertSame( 5, $config['idleTicks'] );
		$this->assertSame( 45, $config['idleInterval'] );
		$this->assertSame( WP_PRESENCE_DEFAULT_TTL, $config['ttl'] );
	}

	/**
	 * @covers ::wp_presence_get_heartbeat_idle_ticks
	 */
	public function test_idle_ticks_filter_overrides_default() {
		add_filter(
			'wp_presence_heartbeat_idle_ticks',
			function () {
				return 3;
			}
		);

		$this->assertSame( 3, wp_presence_get_heartbeat_idle_ticks() );
	}

	/**
	 * @covers ::wp_presence_get_heartbeat_idle_interval
	 */
	public function test_idle_interval_filter_overrides_default() {
		add_filter(
			'wp_presence_heartbeat_idle_interval',
			function () {
				return 90;
			}
		);

		$this->assertSame( 90, wp_presence_get_heartbeat_idle_interval() );
	}

	/**
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_writes_presence() {
		$post_id = self::factory()->post->create();

		wp_set_current_user( self::$editor_id );

		$response = wp_presence_editor_heartbeat_received(
			array( 'existing' => true ),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$entries = wp_get_presence( wp_presence_post_room( $post_id ) );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'editor-' . self::$editor_id, $entries[0]->client_id );
		$this->assertSame( 'editing', $entries[0]->data['action'] );
		$this->assertSame( 'post', $entries[0]->data['screen'] );

		$this->assertSame(
			array(
				'existing'                         => true,
				'presence-heartbeat-collaborators' => 1,
			),
			$response
		);
	}

	/**
	 * Runs one editor tick for the current user and returns the queries it made.
	 *
	 * @param int  $post_id The post being edited.
	 * @param bool $locked  Whether the tick refreshes the post lock.
	 * @return string[] The queries.
	 */
	private function editor_tick_queries( $post_id, $locked = false ) {
		$data = array( 'presence-editor-ping' => array( 'post_id' => $post_id ) );

		if ( $locked ) {
			$data['wp-refresh-post-lock'] = array( 'post_id' => $post_id );
		}

		$queries = array();
		$capture = static function ( $query ) use ( &$queries ) {
			$queries[] = $query;

			return $query;
		};

		add_filter( 'query', $capture );
		wp_presence_editor_heartbeat_received( array(), $data, 'post' );
		remove_filter( 'query', $capture );

		return $queries;
	}

	/**
	 * An editor sitting on a post re-sends the same state every tick. The
	 * room is read for the editor count either way, and the editor's own row
	 * is in it, so the tick can tell the write would change nothing.
	 *
	 * @covers ::wp_presence_editor_heartbeat_received
	 * @covers ::wp_presence_set_presence_in_rows
	 * @covers ::wp_presence_check_collaboration_threshold
	 */
	public function test_an_unchanged_editor_tick_reads_the_room_and_writes_nothing() {
		$post_id = self::factory()->post->create();
		wp_set_current_user( self::$editor_id );
		$this->editor_tick_queries( $post_id );

		$queries = $this->editor_tick_queries( $post_id );

		$this->assertCount( 1, $queries, 'Only the room read should remain.' );
		$this->assertStringStartsWith( 'SELECT', ltrim( $queries[0] ) );
	}

	/**
	 * @covers ::wp_presence_editor_heartbeat_received
	 * @covers ::wp_presence_set_presence_in_rows
	 */
	public function test_a_changed_editor_tick_writes_and_counts_the_new_state() {
		$post_id = self::factory()->post->create();
		wp_set_current_user( self::$editor_id );
		$this->editor_tick_queries( $post_id );

		$queries = $this->editor_tick_queries( $post_id, true );

		// Without a persistent object cache, a new state also moves the room's version row.
		$this->assertCount( wp_using_ext_object_cache() ? 2 : 3, $queries, 'The room read, the write and the version.' );
		$this->assertTrue( wp_get_presence( wp_presence_post_room( $post_id ) )[0]->data['locked'] );
	}

	/**
	 * Skipping on data alone would let an idle editor's row age out of the
	 * room, so an old enough row is written even when nothing changed.
	 *
	 * @covers ::wp_presence_set_presence_in_rows
	 */
	public function test_an_unchanged_editor_row_past_the_refresh_cutoff_is_written() {
		$post_id = self::factory()->post->create();
		$room    = wp_presence_post_room( $post_id );
		wp_set_current_user( self::$editor_id );

		wp_set_presence(
			$room,
			'editor-' . self::$editor_id,
			wp_presence_editor_state( 'post', false ),
			array(
				'user_id'  => self::$editor_id,
				'date_gmt' => gmdate( 'Y-m-d H:i:s', time() - wp_presence_refresh_threshold() - 1 ),
			)
		);

		$rows = wp_presence_set_presence_in_rows(
			wp_presence_room_rows( $room ),
			$room,
			'editor-' . self::$editor_id,
			wp_presence_editor_state( 'post', false ),
			self::$editor_id
		);

		$this->assertGreaterThanOrEqual( wp_presence_refresh_cutoff( $room ), $rows[0]->date_gmt );
		$this->assertGreaterThanOrEqual( wp_presence_refresh_cutoff( $room ), wp_get_presence( $room )[0]->date_gmt );
	}

	/**
	 * Gutenberg reads this to decide whether to start its sync loop, so the
	 * count has to reflect everyone in the room, not just the ticking client.
	 *
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_response_carries_the_room_s_editor_count() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );

		wp_set_current_user( $editor_2 );
		wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		wp_set_current_user( self::$editor_id );
		$response = wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		$this->assertSame( 2, $response['presence-heartbeat-collaborators'] );
	}

	/**
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_counts_the_room_without_writing_for_a_transport_holding_the_row() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_presence( wp_presence_post_room( $post_id ), 'editor-' . $editor_2, array(), array( 'user_id' => $editor_2 ) );

		wp_set_current_user( self::$editor_id );
		$response = wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id'   => $post_id,
					'keepalive' => 'false',
				),
			),
			'post'
		);

		$this->assertSame( 1, $response['presence-heartbeat-collaborators'] );
	}

	/**
	 * A ping that never reaches the write path (no post ID, missing
	 * capability) has no count to report, so the key must not appear.
	 *
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_omits_collaborator_count_without_a_post_id() {
		wp_set_current_user( self::$editor_id );

		$response = wp_presence_editor_heartbeat_received( array(), array(), 'post' );

		$this->assertArrayNotHasKey( 'presence-heartbeat-collaborators', $response );
	}

	/**
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_respects_room_access_filter() {
		$post_id = self::factory()->post->create();
		$room    = wp_presence_post_room( $post_id );
		wp_set_current_user( self::$editor_id );

		add_filter(
			'wp_can_access_presence_room',
			static function ( $can_access, $checked_room, $user_id ) use ( $room ) {
				return $checked_room === $room && self::$editor_id === $user_id ? false : $can_access;
			},
			10,
			3
		);

		$response = wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		$this->assertArrayNotHasKey( 'presence-heartbeat-collaborators', $response );
		$this->assertSame( array(), wp_get_presence( $room ) );
	}

	/**
	 * The admin heartbeat handler is a different write path (admin/online,
	 * not a post room), so it has no editor count of its own to report.
	 *
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_admin_heartbeat_omits_collaborator_count() {
		wp_set_current_user( self::$editor_id );

		$response = wp_presence_admin_heartbeat_received(
			array(),
			array( 'presence-ping' => array( 'screen' => 'dashboard' ) ),
			'dashboard'
		);

		$this->assertArrayNotHasKey( 'presence-heartbeat-collaborators', $response );
	}

	/**
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_requires_edit_cap() {
		$post_id = self::factory()->post->create();

		wp_set_current_user( self::$subscriber_id );

		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$this->assertCount( 0, wp_get_presence( wp_presence_post_room( $post_id ) ) );
	}

	/**
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_marks_locked_when_the_post_lock_refreshes() {
		$post_id = self::factory()->post->create();

		wp_set_current_user( self::$editor_id );

		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
				'wp-refresh-post-lock' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$entries = wp_get_presence( wp_presence_post_room( $post_id ) );

		$this->assertCount( 1, $entries );
		$this->assertTrue( $entries[0]->data['locked'] );
	}

	/**
	 * A tick without a lock refresh is what a stale lock now looks like, so the
	 * flag has to go back to false rather than linger from the previous write.
	 *
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_clears_locked_without_a_post_lock_refresh() {
		$post_id = self::factory()->post->create();
		$payload = array(
			'presence-editor-ping' => array(
				'post_id' => $post_id,
			),
			'wp-refresh-post-lock' => array(
				'post_id' => $post_id,
			),
		);

		wp_set_current_user( self::$editor_id );

		wp_presence_editor_heartbeat_received( array(), $payload, 'post' );

		unset( $payload['wp-refresh-post-lock'] );
		wp_presence_editor_heartbeat_received( array(), $payload, 'post' );

		$entries = wp_get_presence( wp_presence_post_room( $post_id ) );

		$this->assertCount( 1, $entries );
		$this->assertFalse( $entries[0]->data['locked'] );
	}

	/**
	 * The lock refresh is for a post other than the one being pinged, so it says
	 * nothing about this room.
	 *
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_ignores_a_lock_refresh_for_another_post() {
		$post_id  = self::factory()->post->create();
		$other_id = self::factory()->post->create();

		wp_set_current_user( self::$editor_id );

		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
				'wp-refresh-post-lock' => array(
					'post_id' => $other_id,
				),
			),
			'post'
		);

		$entries = wp_get_presence( wp_presence_post_room( $post_id ) );

		$this->assertCount( 1, $entries );
		$this->assertFalse( $entries[0]->data['locked'] );
	}

	/**
	 * Regression guard for the double entry: one person in one editor is one
	 * row in the post room, however many heartbeat handlers see the tick.
	 *
	 * @covers ::wp_presence_editor_heartbeat_received
	 * @covers ::wp_presence_bridge_post_lock
	 */
	public function test_one_editing_user_occupies_one_row() {
		$post_id = self::factory()->post->create();
		$payload = array(
			'presence-editor-ping' => array(
				'post_id' => $post_id,
			),
			'wp-refresh-post-lock' => array(
				'post_id' => $post_id,
			),
		);

		wp_set_current_user( self::$editor_id );

		wp_presence_editor_heartbeat_received( array(), $payload, 'post' );
		wp_presence_bridge_post_lock( array(), $payload, 'post' );

		$this->assertCount( 1, wp_get_presence( wp_presence_post_room( $post_id ) ) );
	}

	/**
	 * With one entry per editing user there is no second client to clean up on
	 * pagehide, and registering one would DELETE a row that never existed.
	 *
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_pagehide_entries_omit_a_separate_lock_client() {
		global $post;

		$post_id = self::factory()->post->create();

		wp_set_current_user( self::$editor_id );

		$post = get_post( $post_id );
		set_current_screen( 'post' );

		// wp_add_inline_script() appends, so a config printed by an earlier test
		// would still be sitting in `extra` and would be the one read back.
		wp_deregister_script( 'wp-presence-ping' );

		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();

		wp_presence_enqueue_heartbeat_ping();

		$config     = $this->get_ping_config();
		$client_ids = wp_list_pluck( $config['entries'], 'client_id' );

		$this->assertContains( 'editor-' . self::$editor_id, $client_ids );
		$this->assertNotContains( 'lock-' . self::$editor_id, $client_ids );
	}

	/**
	 * presence-ping.js builds `presence-api.watchingRoom` from this rather than
	 * re-deriving postType/{type}:{id} client-side.
	 *
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 * @covers ::wp_presence_admin_state
	 */
	public function test_ping_config_carries_editor_room() {
		global $post;

		$post_id = self::factory()->post->create();

		wp_set_current_user( self::$editor_id );

		$post = get_post( $post_id );
		set_current_screen( 'post' );

		wp_deregister_script( 'wp-presence-ping' );

		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();

		wp_presence_enqueue_heartbeat_ping();

		$config = $this->get_ping_config();

		$this->assertSame( wp_presence_post_room( $post_id ), $config['editorRoom'] );
		$this->assertSame( 'publish', wp_get_presence( 'admin/online' )[0]->data['post_status'], 'The page-render write stores what a tick would.' );
	}

	/**
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 * @covers ::wp_presence_screen_object_id
	 */
	public function test_ping_config_carries_the_user_being_edited() {
		$admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $admin_id );
		wp_set_current_user( $admin_id );

		set_current_screen( 'user-edit' );
		$_GET['user_id'] = (string) self::$editor_id;

		wp_deregister_script( 'wp-presence-ping' );

		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();

		wp_presence_enqueue_heartbeat_ping();
		unset( $_GET['user_id'] );

		$this->assertSame( self::$editor_id, $this->get_ping_config()['pageContext']['object_id'] );
		$this->assertSame( self::$editor_id, wp_get_presence( 'admin/online' )[0]->data['object_id'] );

		// A key filtered to another kind of object is not taken for the user being edited.
		add_filter( 'wp_presence_current_screen_key', fn() => 'term/category/' . self::$editor_id );
		wp_deregister_script( 'wp-presence-ping' );
		wp_presence_enqueue_heartbeat_ping();

		$this->assertArrayNotHasKey( 'object_id', $this->get_ping_config()['pageContext'] );
	}

	/**
	 * presence-ping.js seeds `hasCollaborators` from this, so a reload into
	 * an already 2+ room doesn't re-fire `collaboratorsChanged` for an edge
	 * the PHP side already crossed.
	 *
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_ping_config_carries_initial_collaborator_count() {
		global $post;

		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$room     = wp_presence_post_room( $post_id );

		wp_set_presence( $room, 'editor-' . $editor_2, array( 'screen' => 'post' ), array( 'user_id' => $editor_2 ) );

		wp_set_current_user( self::$editor_id );

		$post = get_post( $post_id );
		set_current_screen( 'post' );

		wp_deregister_script( 'wp-presence-ping' );

		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();

		wp_presence_enqueue_heartbeat_ping();

		$config = $this->get_ping_config();

		// $editor_2 was already there; this request's own entry makes two.
		$this->assertSame( 2, $config['initialCollaboratorCount'] );
	}

	/**
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_ping_config_editor_room_empty_outside_editor() {
		wp_set_current_user( self::$editor_id );
		set_current_screen( 'dashboard' );

		wp_deregister_script( 'wp-presence-ping' );

		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();

		wp_presence_enqueue_heartbeat_ping();

		$config = $this->get_ping_config();

		$this->assertSame( '', $config['editorRoom'] );
	}

	/**
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_state_filter() {
		$post_id = self::factory()->post->create();

		wp_set_current_user( self::$editor_id );

		$filter_ran = false;
		add_filter(
			'wp_presence_editor_state',
			function ( $state, $passed_post_id, $passed_user_id ) use ( $post_id, &$filter_ran ) {
				$filter_ran           = true;
				$state['custom_data'] = 'test';
				$this->assertSame( $post_id, $passed_post_id );
				$this->assertSame( self::$editor_id, $passed_user_id );
				return $state;
			},
			10,
			3
		);

		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$this->assertTrue( $filter_ran );

		$entries = wp_get_presence( wp_presence_post_room( $post_id ) );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'test', $entries[0]->data['custom_data'] );
	}

	/**
	 * @covers ::wp_presence_check_collaboration_threshold
	 * @covers ::wp_presence_count_editors
	 * @covers ::wp_presence_collaboration_state_row
	 * @covers ::wp_presence_collaboration_state_client_id
	 * @covers ::wp_presence_store_collaboration_state
	 */
	public function test_collaboration_started_action() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );

		$room = wp_presence_post_room( $post_id );

		$action_ran     = false;
		$passed_room    = null;
		$passed_entries = null;

		add_action(
			'wp_presence_collaboration_started',
			function ( $room, $entries ) use ( &$action_ran, &$passed_room, &$passed_entries ) {
				$action_ran     = true;
				$passed_room    = $room;
				$passed_entries = $entries;
			},
			10,
			2
		);

		// First editor joins.
		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$this->assertFalse( $action_ran, 'Action should not fire with only 1 editor' );

		// Second editor joins.
		wp_set_current_user( $editor_2 );
		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$this->assertTrue( $action_ran, 'Action should fire when 2nd editor joins' );
		$this->assertSame( $room, $passed_room );
		$this->assertCount( 2, $passed_entries );
	}

	/**
	 * @covers ::wp_presence_check_collaboration_threshold
	 */
	public function test_collaboration_ended_action() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );

		$room = wp_presence_post_room( $post_id );

		// Set up 2 editors.
		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		wp_set_current_user( $editor_2 );
		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$action_ran     = false;
		$passed_room    = null;
		$passed_entries = null;

		add_action(
			'wp_presence_collaboration_ended',
			function ( $room, $entries ) use ( &$action_ran, &$passed_room, &$passed_entries ) {
				$action_ran     = true;
				$passed_room    = $room;
				$passed_entries = $entries;
			},
			10,
			2
		);

		// Remove second editor by letting their presence expire.
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete(
			$wpdb->presence,
			array( 'client_id' => 'editor-' . $editor_2 ),
			array( '%s' )
		);

		// First editor ticks again (now alone).
		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array(
				'presence-editor-ping' => array(
					'post_id' => $post_id,
				),
			),
			'post'
		);

		$this->assertTrue( $action_ran, 'Action should fire when going from 2 to 1 editor' );
		$this->assertSame( $room, $passed_room );
		$this->assertCount( 1, $passed_entries );
	}

	/**
	 * A tick is its own request, so the previous editor count has to be read
	 * back from storage rather than from anything held in memory. Seeding that
	 * storage is what stands in for "an earlier request already ran".
	 *
	 * @covers ::wp_presence_check_collaboration_threshold
	 */
	public function test_collaboration_ended_fires_on_state_left_by_an_earlier_request() {
		$post_id = self::factory()->post->create();
		$room    = wp_presence_post_room( $post_id );

		wp_set_presence( $room, wp_presence_collaboration_state_client_id(), array( 'count' => 2 ) );

		$action_ran = false;
		add_action(
			'wp_presence_collaboration_ended',
			function () use ( &$action_ran ) {
				$action_ran = true;
			}
		);

		// One editor present, where an earlier request saw two.
		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		$this->assertTrue( $action_ran, 'Going 2 to 1 across requests should fire the end action' );
	}

	/**
	 * @covers ::wp_presence_check_collaboration_threshold
	 * @covers ::wp_presence_collaboration_state_row
	 * @covers ::wp_presence_store_collaboration_state
	 */
	public function test_collaboration_started_does_not_refire_while_two_editors_stay() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$room     = wp_presence_post_room( $post_id );

		wp_set_presence( $room, 'editor-' . $editor_2, array( 'screen' => 'post' ), array( 'user_id' => $editor_2 ) );
		wp_set_presence( $room, wp_presence_collaboration_state_client_id(), array( 'count' => 2 ) );

		$times_fired = 0;
		add_action(
			'wp_presence_collaboration_started',
			function () use ( &$times_fired ) {
				++$times_fired;
			}
		);

		// Three more ticks with both editors still here.
		for ( $i = 0; $i < 3; $i++ ) {
			wp_set_current_user( self::$editor_id );
			wp_presence_editor_heartbeat_received(
				array(),
				array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
				'post'
			);
		}

		$this->assertSame( 0, $times_fired, 'Collaboration already started should not re-announce' );
	}

	/**
	 * @covers ::wp_presence_check_collaboration_threshold
	 */
	public function test_collaboration_ended_does_not_refire_on_the_next_tick() {
		$post_id = self::factory()->post->create();
		$room    = wp_presence_post_room( $post_id );

		// Two editors already recorded, one of whom has since gone.
		wp_set_presence( $room, wp_presence_collaboration_state_client_id(), array( 'count' => 2 ) );

		$times_fired = 0;
		add_action(
			'wp_presence_collaboration_ended',
			function () use ( &$times_fired ) {
				++$times_fired;
			}
		);

		wp_set_current_user( self::$editor_id );
		for ( $tick = 0; $tick < 2; $tick++ ) {
			wp_presence_editor_heartbeat_received(
				array(),
				array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
				'post'
			);
		}

		$this->assertSame( 1, $times_fired, 'The 2 has to be cleared, or every later tick reads as another ending' );
	}

	/**
	 * @covers ::wp_presence_check_collaboration_threshold
	 * @covers ::wp_presence_count_editors
	 * @covers ::wp_presence_collaboration_state_row
	 */
	public function test_a_lone_editor_stores_no_collaboration_state() {
		$post_id = self::factory()->post->create();
		$room    = wp_presence_post_room( $post_id );

		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		// Absent already reads back as 1, so storing it is a row a tick that
		// changes no later decision.
		$this->assertNull(
			wp_presence_collaboration_state_row( wp_presence_room_rows( $room ) ),
			'A solo editing session should leave nothing behind'
		);
	}

	/**
	 * @covers ::wp_presence_check_collaboration_threshold
	 */
	public function test_collaboration_state_survives_the_request_that_wrote_it() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$room     = wp_presence_post_room( $post_id );

		wp_set_presence( $room, 'editor-' . $editor_2, array( 'screen' => 'post' ), array( 'user_id' => $editor_2 ) );

		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		$state = wp_presence_collaboration_state_row( wp_presence_room_rows( $room ) );

		$this->assertSame(
			2,
			$state ? (int) $state->data['count'] : null,
			'The count a request observed has to outlive it'
		);
	}

	/**
	 * The state row shares the room with the people in it, so anything reading
	 * the room would otherwise count the bookkeeping as a participant.
	 *
	 * @covers ::wp_get_presence
	 * @covers ::wp_presence_check_collaboration_threshold
	 */
	public function test_the_collaboration_state_row_is_not_a_participant() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$room     = wp_presence_post_room( $post_id );

		wp_set_presence( $room, 'editor-' . $editor_2, array( 'screen' => 'post' ), array( 'user_id' => $editor_2 ) );

		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		$this->assertNotNull(
			wp_presence_collaboration_state_row( wp_presence_room_rows( $room ) ),
			'The state row has to be there for the rest of this to mean anything'
		);
		$this->assertCount( 2, wp_get_presence( $room ), 'Two editors, and only the two' );
	}

	/**
	 * @covers ::wp_presence_check_collaboration_threshold
	 */
	public function test_collaboration_state_expiry_is_pushed_forward_on_every_tick() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$room     = wp_presence_post_room( $post_id );
		$aged     = gmdate( 'Y-m-d H:i:s', time() - ( wp_presence_refresh_threshold() + 5 ) );

		wp_set_presence( $room, 'editor-' . $editor_2, array( 'screen' => 'post' ), array( 'user_id' => $editor_2 ) );

		// Two editors already recorded, but about to lapse.
		wp_set_presence( $room, wp_presence_collaboration_state_client_id(), array( 'count' => 2 ), array( 'date_gmt' => $aged ) );

		wp_set_current_user( self::$editor_id );
		wp_presence_editor_heartbeat_received(
			array(),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'post'
		);

		// Writing only when the count moves would leave the old timestamp in
		// place, and the pair would re-announce itself once the row aged out.
		$state = wp_presence_collaboration_state_row( wp_presence_room_rows( $room ) );

		$this->assertGreaterThan(
			$aged,
			$state ? $state->date_gmt : '',
			'An unchanged count still has to push the row forward'
		);
	}

	/**
	 * The switch gates the client rows, so leaving the plugin's own row outside
	 * it would put the per-tick write back on a site that turned presence off.
	 *
	 * @covers ::wp_presence_store_collaboration_state
	 * @covers ::wp_presence_write_row
	 */
	public function test_recording_off_writes_no_collaboration_state() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$room     = wp_presence_post_room( $post_id );

		wp_set_presence( $room, 'editor-' . self::$editor_id, array( 'screen' => 'post' ), array( 'user_id' => self::$editor_id ) );
		wp_set_presence( $room, 'editor-' . $editor_2, array( 'screen' => 'post' ), array( 'user_id' => $editor_2 ) );

		add_filter( 'wp_presence_recording_enabled', '__return_false' );
		wp_presence_check_collaboration_threshold( $room );
		remove_filter( 'wp_presence_recording_enabled', '__return_false' );

		$this->assertNull(
			wp_presence_collaboration_state_row( wp_presence_room_rows( $room ) ),
			'Recording off has to hold back the plugin\'s own row too'
		);
	}

	/**
	 * The row came back with the room, so re-reading it to decide the write
	 * would put back the query this whole change exists to remove.
	 *
	 * @covers ::wp_presence_check_collaboration_threshold
	 * @covers ::wp_presence_store_collaboration_state
	 * @covers ::wp_presence_write_row
	 */
	public function test_storing_collaboration_state_does_not_re_read_the_row() {
		$post_id  = self::factory()->post->create();
		$editor_2 = self::factory()->user->create( array( 'role' => 'editor' ) );
		$room     = wp_presence_post_room( $post_id );

		wp_set_presence( $room, 'editor-' . self::$editor_id, array( 'screen' => 'post' ), array( 'user_id' => self::$editor_id ) );
		wp_set_presence( $room, 'editor-' . $editor_2, array( 'screen' => 'post' ), array( 'user_id' => $editor_2 ) );

		$selects = array();
		$capture = static function ( $query ) use ( &$selects ) {
			if ( 0 === stripos( ltrim( $query ), 'SELECT' )
				&& false !== strpos( $query, wp_presence_collaboration_state_client_id() )
			) {
				$selects[] = $query;
			}

			return $query;
		};

		add_filter( 'query', $capture );
		wp_presence_check_collaboration_threshold( $room );
		remove_filter( 'query', $capture );

		$this->assertNotNull(
			wp_presence_collaboration_state_row( wp_presence_room_rows( $room ) ),
			'The state row has to have been written for the rest of this to mean anything'
		);
		$this->assertSame( array(), $selects, 'Writing the state row must not SELECT it back first' );
	}

	/**
	 * @covers ::wp_presence_site_status_tests
	 */
	public function test_heartbeat_check_registers_only_when_presence_is_available() {
		$this->assertArrayHasKey( 'presence_heartbeat', wp_presence_site_status_tests( array() )['direct'] );

		add_filter( 'wp_presence_recording_enabled', '__return_false' );
		$this->assertArrayNotHasKey( 'direct', wp_presence_site_status_tests( array() ) );
	}

	/**
	 * The last interval that still refreshes a row inside the TTL's margin passes.
	 *
	 * @covers ::wp_presence_site_health_heartbeat_test
	 */
	public function test_heartbeat_check_flags_an_interval_past_the_ttl() {
		$limit    = wp_presence_get_timeout() - wp_presence_ttl_margin();
		$interval = $limit;
		add_filter(
			'heartbeat_settings',
			static function ( $settings ) use ( &$interval ) {
				$settings['interval'] = $interval;
				return $settings;
			}
		);

		// Core filters the settings once, when it registers the script.
		unset( $GLOBALS['wp_scripts'] );
		$this->assertSame( 'good', wp_presence_site_health_heartbeat_test()['status'] );

		++$interval;
		unset( $GLOBALS['wp_scripts'] );
		$status = wp_presence_site_health_heartbeat_test()['status'];
		unset( $GLOBALS['wp_scripts'] );

		$this->assertSame( 'recommended', $status );
	}

	/**
	 * @covers ::wp_presence_site_health_heartbeat_test
	 */
	public function test_heartbeat_check_flags_a_ttl_shorter_than_a_background_tick() {
		add_filter( 'wp_presence_default_ttl', fn() => 120 );

		$this->assertSame( 'recommended', wp_presence_site_health_heartbeat_test()['status'] );
	}

	/**
	 * @covers ::wp_presence_site_health_heartbeat_test
	 */
	public function test_heartbeat_check_flags_a_missing_script() {
		wp_deregister_script( 'heartbeat' );
		$status = wp_presence_site_health_heartbeat_test()['status'];
		unset( $GLOBALS['wp_scripts'] );

		$this->assertSame( 'recommended', $status );
	}

	/**
	 * Decodes the wpPresenceConfig object handed to presence-ping.js.
	 *
	 * @return array The decoded config.
	 */
	private function get_ping_config() {
		$extra = wp_scripts()->registered['wp-presence-ping']->extra;

		foreach ( $extra['before'] as $script ) {
			if ( ! $script || false === strpos( $script, 'window.wpPresenceConfig =' ) ) {
				continue;
			}

			$json = trim( substr( $script, strpos( $script, '=' ) + 1 ) );

			return json_decode( rtrim( $json, ';' ), true );
		}

		$this->fail( 'The presence ping config was not printed.' );
	}

	/**
	 * A signed-out visitor occupies no room, so nothing loads and nothing is written.
	 *
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_a_signed_out_visitor_gets_no_ping() {
		wp_set_current_user( 0 );
		$this->reset_scripts();

		wp_presence_enqueue_heartbeat_ping();

		$this->assertFalse( wp_script_is( 'wp-presence-ping', 'enqueued' ) );
		$this->assertEmpty( wp_get_presence( wp_presence_admin_room() ) );
	}

	/**
	 * On the front end the ping rides on the admin bar, so a page without one stays quiet.
	 *
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_the_front_end_without_the_admin_bar_gets_no_ping() {
		wp_set_current_user( self::$editor_id );
		add_filter( 'show_admin_bar', '__return_false' );
		$this->reset_scripts();

		wp_presence_enqueue_heartbeat_ping();

		$this->assertFalse( wp_script_is( 'wp-presence-ping', 'enqueued' ) );
		$this->assertEmpty( wp_get_presence( wp_presence_admin_room() ) );
	}

	/**
	 * The front page has no title of its own once the site name is stripped, so it reads as Home.
	 *
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_the_front_page_is_recorded_as_home() {
		wp_set_current_user( self::$editor_id );
		add_filter( 'show_admin_bar', '__return_true' );
		$this->go_to( home_url( '/' ) );
		$this->reset_scripts();

		wp_presence_enqueue_heartbeat_ping();

		$entries = wp_get_presence( wp_presence_admin_room() );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'front', $entries[0]->data['screen'] );
		$this->assertSame( 'Home', $entries[0]->data['title'] );
		$this->assertArrayNotHasKey( 'post_id', $entries[0]->data );
	}

	/**
	 * A single post records its own title, without the site name, and the post it is.
	 *
	 * @covers ::wp_presence_enqueue_heartbeat_ping
	 */
	public function test_a_single_post_records_its_title_and_id() {
		$post_id = self::factory()->post->create( array( 'post_title' => 'Presence on the front end' ) );

		wp_set_current_user( self::$editor_id );
		add_filter( 'show_admin_bar', '__return_true' );
		$this->go_to( get_permalink( $post_id ) );
		$this->reset_scripts();

		wp_presence_enqueue_heartbeat_ping();

		$entries = wp_get_presence( wp_presence_admin_room() );

		$this->assertCount( 1, $entries );
		$this->assertSame( 'Presence on the front end', $entries[0]->data['title'] );
		$this->assertSame( $post_id, $entries[0]->data['post_id'] );
	}

	/**
	 * A client that sends the editor ping without refreshing the lock still has its post status recorded.
	 *
	 * @covers ::wp_presence_admin_heartbeat_received
	 */
	public function test_admin_heartbeat_reads_the_post_from_the_editor_ping() {
		register_post_type( 'book', array( 'show_ui' => true ) );
		$post_id = self::factory()->post->create(
			array(
				'post_type'   => 'book',
				'post_status' => 'pending',
			)
		);

		wp_set_current_user( self::$editor_id );

		wp_presence_admin_heartbeat_received(
			array(),
			array(
				'presence-ping'        => array( 'screen' => 'book' ),
				'presence-editor-ping' => array( 'post_id' => $post_id ),
			),
			'book'
		);

		$entries = wp_get_presence( wp_presence_admin_room() );

		$this->assertSame( 'pending', $entries[0]->data['post_status'] );

		unregister_post_type( 'book' );
	}

	/**
	 * A type without presence support has no room for the editor to occupy.
	 *
	 * @covers ::wp_presence_editor_heartbeat_received
	 */
	public function test_editor_heartbeat_skips_a_type_without_presence() {
		register_post_type(
			'no_presence',
			array(
				'show_ui'  => true,
				'supports' => array( 'title' ),
			)
		);
		$post_id = self::factory()->post->create( array( 'post_type' => 'no_presence' ) );

		wp_set_current_user( self::$editor_id );

		$response = wp_presence_editor_heartbeat_received(
			array( 'kept' => true ),
			array( 'presence-editor-ping' => array( 'post_id' => $post_id ) ),
			'no_presence'
		);

		$this->assertSame( array( 'kept' => true ), $response );
		$this->assertEmpty( wp_get_presence( 'postType/no_presence:' . $post_id ) );

		unregister_post_type( 'no_presence' );
	}

	/**
	 * Only a comment, user or term screen names an object, and only a positive ID can be one.
	 *
	 * @covers ::wp_presence_screen_object_id
	 */
	public function test_the_screen_object_id_is_zero_outside_an_object_screen() {
		wp_set_current_user( self::$editor_id );

		$this->assertSame( 0, wp_presence_screen_object_id( 'dashboard', self::$editor_id ) );
		$this->assertSame( 0, wp_presence_screen_object_id( 'user-edit', 0 ) );
		$this->assertSame( 0, wp_presence_screen_object_id( 'user-edit', 'not-a-number' ) );
	}

	/**
	 * A surface that did not ask gets null, so the feed can skip building its HTML.
	 *
	 * @covers ::wp_presence_fragment_request
	 */
	public function test_a_fragment_request_is_read_by_its_key() {
		$data = array( 'presence-fragments' => array( 'admin-bar' => array( 'room' => 'admin/online' ) ) );

		$this->assertSame( array( 'room' => 'admin/online' ), wp_presence_fragment_request( $data, 'admin-bar' ) );
		$this->assertNull( wp_presence_fragment_request( $data, 'dashboard' ) );
		$this->assertNull( wp_presence_fragment_request( array(), 'admin-bar' ) );
	}

	/**
	 * Empties the script queue so a test sees only what it enqueued.
	 */
	private function reset_scripts() {
		$wp_scripts        = wp_scripts();
		$wp_scripts->queue = array();
		$wp_scripts->done  = array();
	}
}
