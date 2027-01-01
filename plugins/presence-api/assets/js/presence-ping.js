( function ( $ ) {
	if (
		typeof wp === 'undefined' ||
		typeof wp.heartbeat === 'undefined' ||
		typeof wp.hooks === 'undefined'
	) {
		return;
	}

	const config = window.wpPresenceConfig || {};
	const entries = Array.isArray( config.entries ) ? config.entries : [];
	const pageContext = config.pageContext || null;
	const editorPostId = parseInt( config.editorPostId, 10 ) || 0;
	const editorRoom = config.editorRoom || '';
	const initialCollaboratorCount =
		parseInt( config.initialCollaboratorCount, 10 ) || 0;
	const restUrl = config.restUrl || '';
	const nonce = config.nonce || '';
	const handoffUrls = Array.isArray( config.handoffUrls )
		? config.handoffUrls
		: [];
	const handoffSkipUrls = Array.isArray( config.handoffSkipUrls )
		? config.handoffSkipUrls
		: [];
	const idleTicks = parseInt( config.idleTicks, 10 ) || 0;
	const idleInterval = parseInt( config.idleInterval, 10 ) || 0;
	const ttl = parseInt( config.ttl, 10 ) || 150;
	const ttlMargin = parseInt( config.ttlMargin, 10 ) || 15;
	const backoffEnabled = idleTicks > 0 && idleInterval > 0;
	const usersList =
		[ 'users', 'users-network' ].includes( window.pagenow ) &&
		new URLSearchParams( window.location.search ).get(
			'presence_status'
		) === 'online'
			? window.location.search
			: '';

	if ( editorRoom ) {
		/**
		 * Fires synchronously, before Heartbeat's first tick, so a listener can tell "presence-api isn't here" from "here, no tick yet".
		 *
		 * @since 0.6.0
		 *
		 * @param {string} room The editor's room.
		 */
		wp.hooks.doAction( 'presence-api.watchingRoom', editorRoom );
	}

	// Guards against duplicate leave() invocations.
	let hasLeft = false;

	let unchangedTicks = 0;
	let lastOnlineHash = '';
	let normalInterval = null;
	// Seeded from the room's actual state at page load, so a reload or late
	// join into an already 2+ room doesn't re-fire an edge the PHP side
	// already crossed.
	let hasCollaborators = initialCollaboratorCount > 1;

	// Reads the interval lazily (not at page load) so it reflects whatever
	// another script, e.g. post.js's lock-refresh interval, already set.
	function widenInterval() {
		if ( normalInterval !== null ) {
			return;
		}
		const current = wp.heartbeat.interval();
		// Stay under the TTL, or an idle-but-open tab would drop out of its own room between ticks.
		const target = Math.min( idleInterval, ttl - ttlMargin );
		if ( target <= current ) {
			return;
		}
		normalInterval = current;
		wp.heartbeat.interval( target );
	}

	function resetBackoff() {
		unchangedTicks = 0;
		if ( normalInterval !== null ) {
			wp.heartbeat.interval( normalInterval );
			normalInterval = null;
		}
	}

	// Tabs on the same screen and post send an identical ping. Key by both
	// so a different post or screen never gets coalesced with this one.
	const pingContextKey =
		'wp-presence-ping:' +
		JSON.stringify( {
			restUrl,
			screen: window.pagenow || 'front',
			editorPostId,
			pageTitle: ( pageContext && pageContext.title ) || '',
			pagePostId: ( pageContext && pageContext.post_id ) || 0,
			pageObjectId: ( pageContext && pageContext.object_id ) || 0,
			usersList,
		} );

	// Response keys other presence-api features read off heartbeat-tick.
	// Followers relay these from the leader instead of going stale. This
	// includes the backoff's own hash/unchanged fields, so followers count
	// idle ticks and widen their own interval in step with the leader.
	const RELAYED_TICK_KEYS = [
		'presence-online-hash',
		'presence-online-unchanged',
		'presence-heartbeat-collaborators',
		'presence-fragments',
	];

	// True while the leader's answer replays, which the tick handler reads to keep each tab's own surface answers.
	let replaying = false;

	// Set when a tick is asked for while Heartbeat is already in flight, so the answer can send another.
	let roomChangedSinceSend = false;

	const tabCoordinator = window.wpPresenceCreateTabCoordinator(
		pingContextKey,
		{
			relayedKeys: RELAYED_TICK_KEYS,
			onMessage( data ) {
				replaying = true;
				try {
					$( document ).trigger( 'heartbeat-tick', [ data ] );
				} finally {
					replaying = false;
				}
			},
			// The first lead on a reload can arrive after tickNow() already sent without a ping, so taking the lead ticks again.
			onLeader() {
				roomChangedSinceSend = true;
				tickNow();
			},
		}
	);

	// Each surface the server keeps current, by the key its Heartbeat feed answers under.
	const SURFACES = [
		{
			key: 'admin-bar',
			target: () =>
				document.getElementById( 'wp-admin-bar-presence-online' ),
			// An open menu re-renders in place; only a swap under the keyboard's focus would throw it out.
			busy: ( node ) => node.contains( document.activeElement ),
			// Keep the list item itself, which core's admin-bar.js bound its hover and Enter handlers to, and its open state.
			apply( node, html ) {
				const template = document.createElement( 'template' );
				template.innerHTML = html.trim();
				const fresh = template.content.firstElementChild;
				if ( ! fresh ) {
					return;
				}
				const open = node.classList.contains( 'hover' );
				node.className = fresh.className;
				node.innerHTML = fresh.innerHTML;
				node.classList.toggle( 'hover', open );
			},
		},
		{
			key: 'users-list',
			target: () => usersList && document.getElementById( 'the-list' ),
			request: () => usersList,
		},
		{
			key: 'users-online-count',
			target: () =>
				document.querySelector( '.subsubsub .presence_online .count' ),
		},
		{
			// Core's own lock check asks for these, from every tab, with the row IDs.
			key: 'editors',
			target: ( id ) =>
				document.querySelector(
					'#' + CSS.escape( id ) + ' .column-presence_editors'
				),
			request: () => false,
		},
		{
			key: 'active-posts',
			target: () =>
				document.getElementById( 'presence-active-posts-list' ),
		},
		{
			key: 'network-widget',
			target: () =>
				document.getElementById( 'presence-network-widget-list' ),
		},
	];

	function liveSurfaces() {
		/**
		 * Filters the surfaces kept current over Heartbeat.
		 *
		 * @since 0.11.0
		 *
		 * @param {Object[]} surfaces Each with a `key`, a `target()` lookup, and an optional `request()` and `apply()`.
		 */
		// A copy, since this runs every tick and a callback may push onto what it is given.
		return wp.hooks.applyFilters(
			'presence-api.liveSurfaces',
			SURFACES.slice()
		);
	}

	/**
	 * Adds this tab's surface asks to an outgoing Heartbeat, or only those with a `request()` when another tab leads.
	 *
	 * @param {Object}  data        The outgoing Heartbeat data.
	 * @param {boolean} requestOnly Whether to skip surfaces without a `request()`.
	 */
	function addSurfaceAsks( data, requestOnly ) {
		const asks = {};
		liveSurfaces().forEach( function ( surface ) {
			if ( requestOnly && ! surface.request ) {
				return;
			}
			const ask = surface.request
				? surface.request()
				: !! surface.target();
			if ( ask ) {
				asks[ surface.key ] = ask;
			}
		} );
		if ( Object.keys( asks ).length ) {
			data[ 'presence-fragments' ] = asks;
		}
	}

	// Remembered while the page is alive, since a browser can close a transport's connection before pagehide.
	let heldByTransport = false;

	function keepsAlive() {
		/**
		 * Filters whether this tab keeps its own presence rows alive over Heartbeat.
		 *
		 * Return false only while a push transport writes and removes those rows itself.
		 *
		 * @since 0.19.0
		 *
		 * @param {boolean} keepalive Whether to keep the rows alive. Default true.
		 */
		const keepalive = wp.hooks.applyFilters(
			'presence-api.keepalive',
			true
		);
		heldByTransport = ! keepalive;
		return keepalive;
	}

	// A transport that connects after the first tick adds its filter then; removal is left to the next tick, since a transport often removes it while the page unloads.
	wp.hooks.addAction( 'hookAdded', 'presence-api', function ( hookName ) {
		if ( hookName === 'presence-api.keepalive' ) {
			keepsAlive();
		}
	} );

	const lastFragments = {};

	// Swapping under the pointer or focus would drop a selection or move the caret; the next tick catches up.
	function isBusy( element ) {
		return (
			element.matches( ':hover' ) ||
			element.classList.contains( 'hover' ) ||
			element.contains( document.activeElement ) ||
			!! element.querySelector( 'input:checked' )
		);
	}

	function swapFragment( surface, element, html, slot ) {
		if (
			! element ||
			lastFragments[ slot ] === html ||
			( surface.busy || isBusy )( element )
		) {
			return;
		}
		if ( surface.apply ) {
			surface.apply( element, html );
		} else {
			element.innerHTML = html;
		}
		lastFragments[ slot ] = html;
		/**
		 * Fires after a live surface is swapped for fresh markup.
		 *
		 * @since 0.11.0
		 *
		 * @param {string}      key     The surface's key.
		 * @param {HTMLElement} element The element that was swapped.
		 */
		wp.hooks.doAction(
			'presence-api.surfaceUpdated',
			surface.key,
			element
		);
	}

	// The Site Editor switches what it edits without a reload, so this is read on every tick.
	function siteEditorPostId() {
		if (
			window.pagenow !== 'site-editor' ||
			! wp.data ||
			new URLSearchParams( window.location.search ).get( 'canvas' ) !==
				'edit'
		) {
			return 0;
		}
		const editor = wp.data.select( 'core/editor' );
		const id = editor.getCurrentPostId();
		if ( typeof id === 'number' ) {
			return id;
		}
		// A template's ID is "theme//slug"; wp_id is 0 until it is saved to the database.
		const record =
			id &&
			wp.data
				.select( 'core' )
				.getEntityRecord( 'postType', editor.getCurrentPostType(), id );
		return ( record && record.wp_id ) || 0;
	}

	// Defer registration to document ready to ensure it runs after WP Core's post.js handler.
	$( function () {
		$( document ).on( 'heartbeat-send', function ( event, data ) {
			// Every tab reads it, hidden or following, so its own unload knows.
			keepsAlive();

			// Skip while the document is hidden (background tab, minimized
			// window, app switched away) so the existing entries expire via
			// the default TTL. One early-return suppresses both presence-ping
			// and presence-editor-ping, since the consolidated handler emits
			// both. Core's lock refresh goes too, or core would keep the hidden
			// tab's lock alive and the post-lock bridge its editor row.
			if ( document.visibilityState === 'hidden' ) {
				delete data[ 'wp-refresh-post-lock' ];
				return;
			}

			hasLeft = false;

			// A follower still asks for the surfaces whose request() may differ from the leader's.
			if ( ! tabCoordinator.isLeader() ) {
				addSurfaceAsks( data, true );
				return;
			}

			const ping = {
				screen: window.pagenow || 'front',
				token: config.screenToken || '',
			};
			// Both pings still go, since live surfaces, the idle backoff and the collaborator count read the room through them.
			if ( heldByTransport ) {
				ping.keepalive = false;
			}
			if ( pageContext ) {
				if ( pageContext.title ) {
					ping.title = pageContext.title;
				}
				if ( pageContext.post_id ) {
					ping.post_id = pageContext.post_id;
				}
				if ( pageContext.object_id ) {
					ping.object_id = pageContext.object_id;
				}
			}
			data[ 'presence-ping' ] = ping;

			addSurfaceAsks( data, false );

			const postId = editorPostId || siteEditorPostId();
			if ( postId ) {
				data[ 'presence-editor-ping' ] = { post_id: postId };
				if ( heldByTransport ) {
					data[ 'presence-editor-ping' ].keepalive = false;
				}
			}
		} );

		$( document ).on( 'heartbeat-tick', function ( event, data ) {
			const minted = data[ 'presence-screen-token' ];
			if ( minted && minted.screen === ( window.pagenow || 'front' ) ) {
				config.screenToken = minted.token;
			}

			const fragments = data[ 'presence-fragments' ];
			if ( ! fragments ) {
				return;
			}
			liveSurfaces().forEach( function ( surface ) {
				// Every tab asks for these itself, so the leader's replayed answer is for its own page.
				if ( replaying && surface.request ) {
					return;
				}
				const value = fragments[ surface.key ];
				if ( typeof value === 'string' ) {
					swapFragment(
						surface,
						surface.target(),
						value,
						surface.key
					);
				} else if ( value ) {
					Object.keys( value ).forEach( function ( id ) {
						swapFragment(
							surface,
							surface.target( id ),
							value[ id ],
							surface.key + '/' + id
						);
					} );
				}
			} );
		} );

		const adminBarNode = document.getElementById(
			'wp-admin-bar-presence-online'
		);

		if ( adminBarNode ) {
			// Core binds Escape to each .ab-item at load, which the swapped rows no longer are.
			adminBarNode.addEventListener( 'keydown', function ( event ) {
				if ( event.key !== 'Escape' ) {
					return;
				}
				adminBarNode.querySelector( '.ab-item' ).focus();
				adminBarNode.classList.remove( 'hover' );
			} );

			// Core closes the menu only on Escape or when the pointer leaves, so one left open by Tab would hold its refresh.
			adminBarNode.addEventListener( 'focusout', function ( event ) {
				if (
					adminBarNode.contains( event.relatedTarget ) ||
					adminBarNode.matches( ':hover' )
				) {
					return;
				}
				adminBarNode.classList.remove( 'hover' );
			} );

			// Core toggles aria-expanded on the first link inside, which is a row, not this toggle.
			new window.MutationObserver( function () {
				adminBarNode
					.querySelector( ':scope > .ab-item' )
					.setAttribute(
						'aria-expanded',
						String( adminBarNode.classList.contains( 'hover' ) )
					);
			} ).observe( adminBarNode, { attributeFilter: [ 'class' ] } );
		}

		if ( editorRoom ) {
			$( document ).on( 'heartbeat-tick', function ( event, data ) {
				if (
					! Object.prototype.hasOwnProperty.call(
						data,
						'presence-heartbeat-collaborators'
					)
				) {
					return;
				}

				const count = data[ 'presence-heartbeat-collaborators' ];
				const nowHasCollaborators = count > 1;

				if ( nowHasCollaborators === hasCollaborators ) {
					return;
				}

				hasCollaborators = nowHasCollaborators;
				/**
				 * Fires `presence-api.collaborationStarted` when a second person joins the editor's room, and `presence-api.collaborationEnded` when one is left.
				 *
				 * @since 0.6.0
				 *
				 * @param {string} room  The editor's room.
				 * @param {number} count How many editors are in the room, you included.
				 */
				wp.hooks.doAction(
					nowHasCollaborators
						? 'presence-api.collaborationStarted'
						: 'presence-api.collaborationEnded',
					editorRoom,
					count
				);
			} );
		}

		if ( backoffEnabled ) {
			// The server answers with a new hash only when the room changed.
			$( document ).on( 'heartbeat-send', function ( event, data ) {
				if ( lastOnlineHash ) {
					data[ 'presence-online-hash' ] = lastOnlineHash;
				}
			} );

			$( document ).on( 'heartbeat-tick', function ( event, data ) {
				if ( data[ 'presence-online-unchanged' ] ) {
					unchangedTicks++;
					if ( unchangedTicks >= idleTicks ) {
						widenInterval();
					}
					return;
				}
				if ( data[ 'presence-online-hash' ] ) {
					lastOnlineHash = data[ 'presence-online-hash' ];
					resetBackoff();
				}
			} );

			document.addEventListener( 'keydown', resetBackoff );
		}
	} );

	function removeEntries( url, list ) {
		// keepalive lets the DELETE outlive the unload; sendBeacon is POST-only.
		if ( ! url || typeof window.fetch !== 'function' ) {
			return;
		}

		list.forEach( function ( entry ) {
			if ( ! entry || ! entry.room || ! entry.client_id ) {
				return;
			}
			const request = new URL( url );
			request.searchParams.set( 'room', entry.room );
			request.searchParams.set( 'client_id', entry.client_id );
			try {
				window.fetch( request, {
					method: 'DELETE',
					credentials: 'same-origin',
					keepalive: true,
					headers: { 'X-WP-Nonce': nonce },
				} );
			} catch {
				// Best-effort: TTL cleanup will catch entries we couldn't remove.
			}
		} );
	}

	// The next page in this tab removes what it does not write itself, since a DELETE from here can land after it writes the same row (#927).
	const HANDOFF_KEY = 'wpPresenceHandoff';
	let handedOff = false;

	function handOff() {
		if ( ! restUrl || ! entries.length || heldByTransport ) {
			return;
		}
		try {
			window.sessionStorage.setItem(
				HANDOFF_KEY,
				JSON.stringify( { restUrl, entries, at: Date.now() } )
			);
			handedOff = true;
		} catch {
			// No storage, so the unload DELETE stays.
		}
	}

	// Anywhere else, such as a file in uploads, nothing would take the handoff, so the rows go on the way out.
	function loadsThisScript( url ) {
		const starts = function ( prefix ) {
			return url.startsWith( prefix );
		};
		return handoffUrls.some( starts ) && ! handoffSkipUrls.some( starts );
	}

	// Written when the navigation starts, because the old page's pagehide can run after the new page has loaded.
	if ( typeof window.navigation?.addEventListener === 'function' ) {
		window.navigation.addEventListener( 'navigate', function ( event ) {
			if (
				event.hashChange ||
				event.downloadRequest ||
				event.destination.sameDocument ||
				! loadsThisScript( event.destination.url )
			) {
				return;
			}
			handOff();
			// Stopped, or replaced by a later navigation that hands off its own.
			event.signal?.addEventListener( 'abort', function () {
				handedOff = false;
				try {
					window.sessionStorage.removeItem( HANDOFF_KEY );
				} catch {
					// No storage, so nothing was handed off.
				}
			} );
		} );
	}

	function takeHandoff() {
		let handoff = null;
		try {
			handoff = JSON.parse(
				window.sessionStorage.getItem( HANDOFF_KEY ) || 'null'
			);
			window.sessionStorage.removeItem( HANDOFF_KEY );
		} catch {
			return;
		}
		if (
			! handoff ||
			! Array.isArray( handoff.entries ) ||
			Date.now() - handoff.at > ttl * 1000
		) {
			return;
		}
		// Another site in the network keeps nothing, since this page wrote its rows somewhere else.
		const kept = handoff.restUrl === restUrl ? entries : [];
		// Known gap: reopening the page just left can write its row before these DELETE requests land, which only a conditional delete on the server would close.
		removeEntries(
			handoff.restUrl,
			handoff.entries.filter( function ( entry ) {
				return ! kept.some( function ( own ) {
					return (
						own.room === entry?.room &&
						own.client_id === entry?.client_id
					);
				} );
			} )
		);
	}
	takeHandoff();

	function leave() {
		if (
			hasLeft ||
			handedOff ||
			! restUrl ||
			! entries.length ||
			heldByTransport
		) {
			return;
		}
		hasLeft = true;
		removeEntries( restUrl, entries );
	}

	// Re-establish presence on every page load, so an unload DELETE that no handoff covered, such as a reload's, is repaired now rather than on the first scheduled tick.
	function tickNow() {
		if ( typeof wp?.heartbeat?.connectNow === 'function' ) {
			wp.heartbeat.connectNow();
		}
	}
	$( tickNow );
	// bfcache restore: DOMContentLoaded won't fire.
	window.addEventListener( 'pageshow', function ( event ) {
		if ( event.persisted ) {
			handedOff = false;
			// The script does not run again, so the page left for this one is cleaned up here.
			takeHandoff();
			tickNow();
		}
	} );

	// When the tab becomes visible again, re-establish presence so the user
	// does not sit out the next heartbeat interval.
	document.addEventListener( 'visibilitychange', function () {
		if ( document.visibilityState === 'visible' ) {
			resetBackoff();
			tickNow();
		}
	} );

	/**
	 * Fire `presence-api.roomChanged` to refresh presence now instead of on the next Heartbeat tick, such as when a push transport hears a room change.
	 *
	 * @since 0.19.0
	 *
	 * @param {string} room The room that changed.
	 */
	wp.hooks.addAction(
		'presence-api.roomChanged',
		'presence-api',
		function () {
			// Only a visible leader asks; followers get its answer replayed.
			if (
				document.visibilityState === 'hidden' ||
				! tabCoordinator.isLeader()
			) {
				return;
			}
			roomChangedSinceSend = true;
			tickNow();
		}
	);

	// Core ignores connectNow() mid-request, and that request may have read the room before the change.
	$( document ).on( 'heartbeat-send', function () {
		roomChangedSinceSend = false;
	} );
	$( document ).on( 'heartbeat-tick', function () {
		if ( roomChangedSinceSend ) {
			tickNow();
		}
	} );

	window.addEventListener( 'pagehide', function () {
		leave();
	} );
} )( jQuery );
