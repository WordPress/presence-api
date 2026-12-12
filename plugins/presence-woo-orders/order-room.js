/**
 * Order room client.
 *
 * Joins the open order's presence room on every Heartbeat tick, for the order
 * read from `window.presenceWooOrdersRoom`, and shows who else has it open
 * beside the screen's heading: their avatars, and the first name with a count.
 *
 * @param {jQuery} $ The jQuery instance.
 * @package Presence_Woo_Orders
 */

( function ( $ ) {
	'use strict';

	const config = window.presenceWooOrdersRoom;

	if ( ! config || ! config.orderId ) {
		return;
	}

	const { __, _n, sprintf } = wp.i18n;

	// The avatars and label are for sight; screen readers hear every name from the status text instead.
	const viewers = $(
		'<span class="presence-woo-orders-viewers">' +
			'<span class="presence-woo-orders-avatars" aria-hidden="true" hidden>' +
			'<span class="presence-woo-orders-faces"></span>' +
			'<span class="presence-woo-orders-names"></span>' +
			'</span>' +
			'<span class="screen-reader-text" role="status"></span>' +
			'</span>'
	);
	let shown = '';

	$( function () {
		const heading = $( '.wrap h1.wp-heading-inline' ).first();
		const actions = heading.nextAll( '.page-title-action' ).last();

		if ( actions.length ) {
			viewers.insertAfter( actions );
		} else if ( heading.length ) {
			viewers.insertAfter( heading );
		} else {
			viewers.insertBefore( $( '.wp-header-end' ).first() );
		}
	} );

	$( document )
		.on( 'heartbeat-send', function ( event, data ) {
			data[ 'presence-woo-orders' ] = config.orderId;
		} )
		.on( 'heartbeat-tick', function ( event, data ) {
			const people = data[ 'presence-woo-orders' ];
			if ( ! Array.isArray( people ) ) {
				return;
			}

			const names = people.map( ( person ) => person.name ).join( ', ' );

			// Only a change is redrawn and announced, so the status doesn't repeat itself every tick.
			if ( names === shown ) {
				return;
			}
			shown = names;

			const faces = viewers.find( '.presence-woo-orders-faces' ).empty();
			viewers
				.find( '.presence-woo-orders-avatars' )
				.prop( 'hidden', ! people.length );
			people.forEach( ( person ) => {
				$( '<img>' )
					.attr( {
						src: person.avatar,
						alt: '',
						title: person.name,
						width: 24,
						height: 24,
					} )
					.css( 'border-color', person.color )
					.appendTo( faces );
			} );

			let label = '';
			if ( people.length > 1 ) {
				label = sprintf(
					/* translators: 1: Name of someone who also has the order open. 2: How many others do. */
					_n(
						'%1$s and %2$d other',
						'%1$s and %2$d others',
						people.length - 1,
						'presence-woo-orders'
					),
					people[ 0 ].name,
					people.length - 1
				);
			} else if ( people.length ) {
				label = people[ 0 ].name;
			}
			viewers.find( '.presence-woo-orders-names' ).text( label );

			viewers.find( '[role="status"]' ).text(
				people.length
					? sprintf(
							/* translators: %s: Comma-separated names of the people who also have the order open. */
							__(
								'Also on this order: %s',
								'presence-woo-orders'
							),
							names
						)
					: ''
			);
		} );
} )( jQuery );
