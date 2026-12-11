<?php
/**
 * Screen keys for WooCommerce orders, so Presence API's stale-screen notice watches them.
 *
 * @package Presence_Woo_Orders
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the screen key for an order.
 *
 * @param int $order_id Order ID.
 * @return string The screen key.
 */
function wp_presence_woo_orders_screen_key( $order_id ) {
	return 'wc/order/' . (int) $order_id;
}

/**
 * Returns the order an order edit screen shows, with HPOS on or off.
 *
 * @param WP_Screen $screen The screen.
 * @return int The order ID, or 0 when the screen doesn't edit an order.
 */
function wp_presence_woo_orders_screen_order_id( $screen ) {
	// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Only reads which order the screen shows.
	if ( 'woocommerce_page_wc-orders' === $screen->id ) {
		// The Orders list shares this screen, so only an edit with an order ID counts.
		$order_id = isset( $_GET['action'], $_GET['id'] ) && 'edit' === $_GET['action'] ? absint( $_GET['id'] ) : 0;
	} elseif ( 'shop_order' === $screen->id && 'post' === $screen->base ) {
		$order_id = isset( $_GET['post'] ) ? absint( $_GET['post'] ) : 0;
	} else {
		$order_id = 0;
	}
	// phpcs:enable WordPress.Security.NonceVerification.Recommended

	return $order_id;
}

/**
 * Gives an order's edit screen its order's key, with HPOS on or off.
 *
 * With HPOS off the order is a post, but Presence API's `post/{id}` key names whoever last clicked Update rather than whoever changed the order.
 *
 * @param string    $key    Screen key Presence API computed, or '' when none applies.
 * @param WP_Screen $screen Current screen.
 * @return string The screen key.
 */
function wp_presence_woo_orders_current_screen_key( $key, $screen ) {
	$order_id = wp_presence_woo_orders_screen_order_id( $screen );

	return $order_id ? wp_presence_woo_orders_screen_key( $order_id ) : $key;
}

/**
 * Marks an order's screen stale whenever the order saves, including refunds.
 *
 * Every save counts, not only ones from wp-admin, since a payment or the REST API can change an order someone has open.
 *
 * @param int $order_id Order ID.
 */
function wp_presence_woo_orders_on_update_order( $order_id ) {
	wp_presence_bump_screen_revision( wp_presence_woo_orders_screen_key( $order_id ) );
}

/**
 * Whether a screen key is an order's.
 *
 * @param string $screen_key Screen key.
 * @return bool True for an order's key.
 */
function wp_presence_woo_orders_is_order_screen_key( $screen_key ) {
	return 0 === strpos( wp_presence_normalize_screen_key( (string) $screen_key ), 'wc/order/' );
}

/**
 * Withholds an order screen's revision, which names who changed the order, from anyone who can't edit orders.
 *
 * Presence API lets anyone who edits any post type read a plugin's screen key, so this runs after its handler at priority 12.
 *
 * @param array $response The Heartbeat response.
 * @return array The Heartbeat response.
 */
function wp_presence_woo_orders_withhold_screen_revision( $response ) {
	if ( isset( $response['presence-screen-rev']['key'] ) && wp_presence_woo_orders_is_order_screen_key( $response['presence-screen-rev']['key'] ) && ! current_user_can( 'edit_shop_orders' ) ) {
		unset( $response['presence-screen-rev'] );
	}

	return $response;
}

/**
 * Refuses to mark an order's screen stale over REST for anyone who can't edit orders, who could otherwise warn people about a change nobody made.
 *
 * @param WP_REST_Response|WP_HTTP_Response|WP_Error|mixed $response Result to send, usually empty so far.
 * @param array                                            $handler  Route handler.
 * @param WP_REST_Request                                  $request  The request.
 * @return WP_REST_Response|WP_HTTP_Response|WP_Error|mixed The result, or an error for someone who can't edit orders.
 */
function wp_presence_woo_orders_guard_stale_route( $response, $handler, $request ) {
	// The handler, unlike the route, can't be dodged by changing the path's case, which WordPress ignores.
	$callback = $handler['callback'] ?? null;
	$is_stale = is_array( $callback ) && $callback[0] instanceof WP_REST_Presence_Controller && 'bump_screen_revision' === $callback[1];

	if ( ! $is_stale || ! wp_presence_woo_orders_is_order_screen_key( $request->get_param( 'screen_key' ) ) || current_user_can( 'edit_shop_orders' ) ) {
		return $response;
	}

	return new WP_Error(
		'rest_forbidden',
		__( 'Sorry, you are not allowed to update this order.', 'presence-woo-orders' ),
		array( 'status' => rest_authorization_required_code() )
	);
}
