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
 * Presence API's `post/{id}` key would credit an HPOS-off save to whoever last clicked Update.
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
 * Limits who may read or mark an order's screen revision, which names who changed it, to people who can edit orders.
 *
 * @param bool   $can_access Whether Presence API would let the current user in.
 * @param string $screen_key Normalized screen key.
 * @return bool Whether the current user may read or mark the key.
 */
function wp_presence_woo_orders_can_access_screen( $can_access, $screen_key ) {
	return wp_presence_woo_orders_is_order_screen_key( $screen_key ) ? current_user_can( 'edit_shop_orders' ) : $can_access;
}
