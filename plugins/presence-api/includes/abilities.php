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
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $output_schema,
				'execute_callback'    => static function ( $input ) {
					return wp_presence_get_room_for_ability( wp_presence_post_room( $input['post_id'] ) );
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
						'room' => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => WP_PRESENCE_MAX_KEY_LENGTH,
							'description' => __( 'The room name.', 'presence-api' ),
						),
					),
					'required'             => array( 'room' ),
					'additionalProperties' => false,
				),
				'output_schema'       => $output_schema,
				'execute_callback'    => static function ( $input ) {
					return wp_presence_get_room_for_ability( $input['room'] );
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
	 * Returns every page of a room from the REST route, so an ability shows only what the route would.
	 *
	 * @access private
	 *
	 * @since 0.21.0
	 *
	 * @param string $room Room name.
	 * @return array|WP_Error The room's entries, or the route's error.
	 */
	function wp_presence_get_room_for_ability( $room ) {
		$entries   = array();
		$after_id  = 0;
		$per_page  = 100;

		do {
			$request = new WP_REST_Request( 'GET', '/wp-presence/v1/presence' );
			$request->set_param( 'room', $room );
			$request->set_param( 'per_page', $per_page );
			$request->set_param( 'after_id', $after_id );

			$response = rest_do_request( $request );

			if ( $response->is_error() ) {
				return $response->as_error();
			}

			$page_entries = $response->get_data();
			$entries      = array_merge( $entries, $page_entries );
			if ( count( $page_entries ) < $per_page ) {
				break;
			}

			$after_id = (int) $response->get_headers()['X-WP-Next-Cursor'];
		} while ( $after_id );

		return $entries;
	}
}
