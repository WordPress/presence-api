<?php
/**
 * Abilities that let an agent read a room before it writes.
 *
 * @package Presence_API
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'wp_presence_register_ability_category' ) ) {
	/**
	 * Registers the presence ability category.
	 *
	 * @since 0.21.0
	 */
	function wp_presence_register_ability_category() {
		wp_register_ability_category(
			'presence',
			array(
				'label'       => __( 'Presence', 'presence-api' ),
				'description' => __( 'Abilities that retrieve who is in a room.', 'presence-api' ),
			)
		);
	}
}

if ( ! function_exists( 'wp_presence_register_abilities' ) ) {
	/**
	 * Registers the read-only presence abilities.
	 *
	 * @since 0.21.0
	 */
	function wp_presence_register_abilities() {
		$schema = ( new WP_REST_Presence_Controller() )->get_item_schema();

		// The route stores whatever a client sends under these keys, so typing them would fail a whole room over one row.
		unset( $schema['properties']['data']['properties'] );

		$limit = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'maximum'     => 1000,
			'default'     => 100,
			'description' => __( 'The most entries to return, most recently active first.', 'presence-api' ),
		);

		$output_schema = array(
			'type'  => 'array',
			'items' => array(
				'type'       => 'object',
				'properties' => $schema['properties'],
			),
		);

		$meta = array(
			'annotations'  => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'public'       => true,
			// WordPress 7.0 predates `public`, so the REST flag is set as well.
			'show_in_rest' => true,
		);

		wp_register_ability(
			'presence-api/get-post-presence',
			array(
				'label'               => __( 'Get Post Presence', 'presence-api' ),
				'description'         => __( 'Returns who is in a post right now, so a caller can check before saving it.', 'presence-api' ),
				'category'            => 'presence',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => array(
							'type'        => 'integer',
							'minimum'     => 1,
							'description' => __( 'The post ID.', 'presence-api' ),
						),
						'limit'   => $limit,
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $output_schema,
				'execute_callback'    => static function ( $input ) {
					return wp_presence_get_room_for_ability( wp_presence_post_room( $input['post_id'] ), $input['limit'] ?? 100 );
				},
				'permission_callback' => static function ( $input ) {
					$room = wp_presence_post_room( $input['post_id'] );

					return $room && wp_can_access_presence_room( $room );
				},
				'meta'                => $meta,
			)
		);

		wp_register_ability(
			'presence-api/get-room-presence',
			array(
				'label'               => __( 'Get Room Presence', 'presence-api' ),
				'description'         => __( 'Returns who is in a presence room right now, such as postType/post:42 or admin/online.', 'presence-api' ),
				'category'            => 'presence',
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'room'  => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => WP_PRESENCE_MAX_KEY_LENGTH,
							'description' => __( 'The room name.', 'presence-api' ),
						),
						'limit' => $limit,
					),
					'required'             => array( 'room' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $output_schema,
				'execute_callback'    => static function ( $input ) {
					return wp_presence_get_room_for_ability( $input['room'], $input['limit'] ?? 100 );
				},
				'permission_callback' => static function ( $input ) {
					return wp_can_access_presence_room( $input['room'] );
				},
				'meta'                => $meta,
			)
		);
	}
}

if ( ! function_exists( 'wp_presence_get_room_for_ability' ) ) {
	/**
	 * Returns a room's entries as the REST route would show them to the current user, who must already be allowed in the room.
	 *
	 * @access private
	 *
	 * @since 0.21.0
	 *
	 * @param string $room  Room name.
	 * @param int    $limit The most entries to return.
	 * @return array[] The room's entries, most recently active first.
	 */
	function wp_presence_get_room_for_ability( $room, $limit ) {
		$controller = new WP_REST_Presence_Controller();
		$request    = new WP_REST_Request( 'GET', '/wp-presence/v1/presence' );
		$rows       = array_slice( wp_get_presence( $room ), 0, $limit );
		$entries    = array();

		cache_users( wp_list_pluck( $rows, 'user_id' ) );

		foreach ( $rows as $row ) {
			$entries[] = $controller->prepare_item_for_response( $row, $request )->get_data();
		}

		return $entries;
	}
}
