/**
 * External dependencies
 */
import { describe, it, expect, beforeEach, afterEach, vi } from 'vitest';
import { act, cleanup, renderHook, waitFor } from '@testing-library/react';

/**
 * WordPress dependencies
 */
import apiFetch from '@wordpress/api-fetch';

/**
 * Internal dependencies
 */
import usePresenceUsers from '../use-presence-users';
import { subscribeToPresencePolling } from '../../utils/presence-poll-coordinator';

vi.mock( '@wordpress/api-fetch' );
vi.mock( '@wordpress/data', () => ( {
	useSelect: vi.fn( ( mapSelect ) => {
		const select = () => ( {
			getCurrentUser: () => ( { id: 1 } ),
		} );
		return mapSelect( select );
	} ),
} ) );

let heartbeatTickCallback = null;

vi.mock( '../../utils/heartbeat-events', () => ( {
	onHeartbeatTick: vi.fn( ( callback ) => {
		heartbeatTickCallback = callback;
		return () => {
			heartbeatTickCallback = null;
		};
	} ),
	isHeartbeatAvailable: vi.fn( () => true ),
} ) );

const DEFAULT_FIELDS = 'user_id,display_name,avatar_url';

const ALICE = {
	user_id: 2,
	display_name: 'Alice',
	avatar_url: 'https://example.com/alice.jpg',
};
const BOB = {
	user_id: 3,
	display_name: 'Bob',
	avatar_url: 'https://example.com/bob.jpg',
};
const CHARLIE = {
	user_id: 4,
	display_name: 'Charlie',
	avatar_url: 'https://example.com/charlie.jpg',
};
const DAVID = {
	user_id: 5,
	display_name: 'David',
	avatar_url: 'https://example.com/david.jpg',
};

function createPendingFetches() {
	const pending = new Map();

	apiFetch.mockImplementation( ( { path } ) => {
		const room = new URLSearchParams( path.split( '?' )[ 1 ] ).get(
			'room'
		);
		let resolve;
		let reject;
		const promise = new Promise( ( res, rej ) => {
			resolve = res;
			reject = rej;
		} );
		pending.set( room, { promise, resolve, reject } );
		return promise;
	} );

	return pending;
}

const userIds = ( result ) => result.current.users.map( ( user ) => user.id );

const flushMicrotasks = () =>
	act( async () => {
		await Promise.resolve();
	} );

describe( 'usePresenceUsers', () => {
	beforeEach( () => {
		heartbeatTickCallback = null;
		apiFetch.mockClear();
	} );

	afterEach( () => {
		cleanup();
		vi.clearAllMocks();
	} );

	it( 'should return empty state when room is null', () => {
		const { result } = renderHook( () => usePresenceUsers( null ) );

		expect( result.current.isPresent ).toBe( false );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.users ).toEqual( [] );
		expect( result.current.error ).toBe( null );
	} );

	it( 'should fetch presence data on mount', async () => {
		const mockData = [
			{
				user_id: 2,
				display_name: 'Alice',
				avatar_url: 'https://example.com/alice.jpg',
			},
			{
				user_id: 3,
				display_name: 'Bob',
				avatar_url: 'https://example.com/bob.jpg',
			},
		];

		apiFetch.mockResolvedValueOnce( mockData );

		const { result } = renderHook( () =>
			usePresenceUsers( 'postType/post:123' )
		);

		expect( result.current.isLoading ).toBe( true );

		await waitFor( () => {
			expect( result.current.isLoading ).toBe( false );
		} );

		expect( result.current.isPresent ).toBe( true );
		expect( result.current.users ).toHaveLength( 2 );
		expect( result.current.users[ 0 ] ).toEqual( {
			id: 2,
			displayName: 'Alice',
			avatarUrl: 'https://example.com/alice.jpg',
		} );
	} );

	it( 'should exclude current user by default', async () => {
		const mockData = [
			{
				user_id: 1,
				display_name: 'Current User',
				avatar_url: 'https://example.com/me.jpg',
			},
			{
				user_id: 2,
				display_name: 'Alice',
				avatar_url: 'https://example.com/alice.jpg',
			},
		];

		apiFetch.mockResolvedValueOnce( mockData );

		const { result } = renderHook( () =>
			usePresenceUsers( 'postType/post:123' )
		);

		await waitFor( () => {
			expect( result.current.isLoading ).toBe( false );
		} );

		expect( result.current.users ).toHaveLength( 1 );
		expect( result.current.users[ 0 ].id ).toBe( 2 );
	} );

	it( 'should include current user when includeSelf is true', async () => {
		const mockData = [
			{
				user_id: 1,
				display_name: 'Current User',
				avatar_url: 'https://example.com/me.jpg',
			},
			{
				user_id: 2,
				display_name: 'Alice',
				avatar_url: 'https://example.com/alice.jpg',
			},
		];

		apiFetch.mockResolvedValueOnce( mockData );

		const { result } = renderHook( () =>
			usePresenceUsers( 'postType/post:123', { includeSelf: true } )
		);

		await waitFor( () => {
			expect( result.current.isLoading ).toBe( false );
		} );

		expect( result.current.users ).toHaveLength( 2 );
	} );

	it( 'should deduplicate users by ID', async () => {
		const mockData = [
			{
				user_id: 2,
				display_name: 'Alice',
				avatar_url: 'https://example.com/alice.jpg',
			},
			{
				user_id: 2,
				display_name: 'Alice Duplicate',
				avatar_url: 'https://example.com/alice2.jpg',
			},
		];

		apiFetch.mockResolvedValueOnce( mockData );

		const { result } = renderHook( () =>
			usePresenceUsers( 'postType/post:123' )
		);

		await waitFor( () => {
			expect( result.current.isLoading ).toBe( false );
		} );

		expect( result.current.users ).toHaveLength( 1 );
		expect( result.current.users[ 0 ].displayName ).toBe( 'Alice' );
	} );

	it( 'should handle API errors gracefully', async () => {
		const mockError = new Error( 'Network error' );
		apiFetch.mockRejectedValueOnce( mockError );

		const { result } = renderHook( () =>
			usePresenceUsers( 'postType/post:123' )
		);

		await waitFor( () => {
			expect( result.current.isLoading ).toBe( false );
		} );

		expect( result.current.isPresent ).toBe( false );
		expect( result.current.users ).toEqual( [] );
		expect( result.current.error ).toBe( mockError );
	} );

	it( 'should refetch on heartbeat tick', async () => {
		const mockData1 = [
			{
				user_id: 2,
				display_name: 'Alice',
				avatar_url: 'https://example.com/alice.jpg',
			},
		];

		const mockData2 = [
			{
				user_id: 2,
				display_name: 'Alice',
				avatar_url: 'https://example.com/alice.jpg',
			},
			{
				user_id: 3,
				display_name: 'Bob',
				avatar_url: 'https://example.com/bob.jpg',
			},
		];

		apiFetch.mockResolvedValueOnce( mockData1 );

		const { result } = renderHook( () =>
			usePresenceUsers( 'postType/post:123' )
		);

		await waitFor( () => {
			expect( result.current.isLoading ).toBe( false );
		} );

		expect( result.current.users ).toHaveLength( 1 );

		apiFetch.mockResolvedValueOnce( mockData2 );
		heartbeatTickCallback();

		await waitFor( () => {
			expect( result.current.users ).toHaveLength( 2 );
		} );
	} );

	it( 'should not send duplicate requests during race condition', async () => {
		apiFetch.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					setTimeout( () => {
						resolve( [
							{
								user_id: 2,
								display_name: 'Alice',
								avatar_url: 'https://example.com/alice.jpg',
							},
						] );
					}, 100 );
				} )
		);

		renderHook( () => usePresenceUsers( 'postType/post:123' ) );

		heartbeatTickCallback();
		heartbeatTickCallback();
		heartbeatTickCallback();

		await waitFor(
			() => {
				expect( apiFetch ).toHaveBeenCalledTimes( 1 );
			},
			{ timeout: 200 }
		);
	} );

	it( 'should use custom fields parameter', async () => {
		const mockData = [
			{
				user_id: 2,
				display_name: 'Alice',
			},
		];

		apiFetch.mockResolvedValueOnce( mockData );

		renderHook( () =>
			usePresenceUsers( 'postType/post:123', {
				fields: 'user_id,display_name',
			} )
		);

		await waitFor( () => {
			expect( apiFetch ).toHaveBeenCalledWith(
				expect.objectContaining( {
					path: expect.stringContaining(
						'_fields=user_id%2Cdisplay_name'
					),
				} )
			);
		} );
	} );

	it( 'should clean up event listener on unmount', () => {
		const { unmount } = renderHook( () =>
			usePresenceUsers( 'postType/post:123' )
		);

		expect( heartbeatTickCallback ).not.toBe( null );

		unmount();

		expect( heartbeatTickCallback ).toBe( null );
	} );

	it( 'should provide fallback display name when missing', async () => {
		const mockData = [
			{
				user_id: 2,
				display_name: '',
				avatar_url: '',
			},
		];

		apiFetch.mockResolvedValueOnce( mockData );

		const { result } = renderHook( () =>
			usePresenceUsers( 'postType/post:123' )
		);

		await waitFor( () => {
			expect( result.current.isLoading ).toBe( false );
		} );

		expect( result.current.users[ 0 ].displayName ).toBe( 'User 2' );
	} );

	it( 'should clear the previous room users immediately when switching rooms', async () => {
		const pending = createPendingFetches();
		const { result, rerender } = renderHook(
			( { room } ) => usePresenceUsers( room ),
			{ initialProps: { room: 'room-a' } }
		);

		expect( result.current.isLoading ).toBe( true );
		expect( result.current.users ).toEqual( [] );

		await waitFor( () => expect( pending.has( 'room-a' ) ).toBe( true ) );
		await act( async () => {
			pending.get( 'room-a' ).resolve( [ ALICE, BOB ] );
		} );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( userIds( result ) ).toEqual( [ 2, 3 ] );

		rerender( { room: 'room-b' } );

		expect( result.current.users ).toEqual( [] );
		expect( result.current.isPresent ).toBe( false );
		expect( result.current.isLoading ).toBe( true );
		expect( result.current.error ).toBe( null );

		await waitFor( () => expect( pending.has( 'room-b' ) ).toBe( true ) );
		await act( async () => {
			pending.get( 'room-b' ).resolve( [ CHARLIE, DAVID ] );
		} );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.isPresent ).toBe( true );
		expect( userIds( result ) ).toEqual( [ 4, 5 ] );
	} );

	it( 'should clear state and stop polling when switching to a null room', async () => {
		const pending = createPendingFetches();
		const { result, rerender } = renderHook(
			( { room } ) => usePresenceUsers( room ),
			{ initialProps: { room: 'room-a' } }
		);

		await waitFor( () => expect( pending.has( 'room-a' ) ).toBe( true ) );
		await act( async () => {
			pending.get( 'room-a' ).resolve( [ ALICE, BOB ] );
		} );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );

		rerender( { room: null } );

		expect( result.current ).toEqual( {
			isPresent: false,
			isLoading: false,
			users: [],
			error: null,
		} );

		await flushMicrotasks();

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( heartbeatTickCallback ).toBe( null );
	} );

	it( 'should not carry a previous room error into a new room', async () => {
		const pending = createPendingFetches();
		const mockError = new Error( 'Room A failed' );
		const { result, rerender } = renderHook(
			( { room } ) => usePresenceUsers( room ),
			{ initialProps: { room: 'room-a' } }
		);

		await waitFor( () => expect( pending.has( 'room-a' ) ).toBe( true ) );
		await act( async () => {
			pending.get( 'room-a' ).reject( mockError );
		} );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );

		expect( result.current.error ).toBe( mockError );
		expect( result.current.users ).toEqual( [] );

		rerender( { room: 'room-b' } );

		expect( result.current.error ).toBe( null );
		expect( result.current.isLoading ).toBe( true );
		expect( result.current.users ).toEqual( [] );
		expect( result.current.isPresent ).toBe( false );

		await waitFor( () => expect( pending.has( 'room-b' ) ).toBe( true ) );
		await act( async () => {
			pending.get( 'room-b' ).resolve( [ CHARLIE ] );
		} );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );

		expect( result.current.error ).toBe( null );
		expect( userIds( result ) ).toEqual( [ 4 ] );
	} );

	it( 'should abort and ignore a late response from the previous room', async () => {
		const pending = createPendingFetches();
		const { result, rerender } = renderHook(
			( { room } ) => usePresenceUsers( room ),
			{ initialProps: { room: 'room-a' } }
		);

		await waitFor( () => expect( pending.has( 'room-a' ) ).toBe( true ) );
		const { signal } = apiFetch.mock.calls[ 0 ][ 0 ];

		rerender( { room: 'room-b' } );

		expect( signal.aborted ).toBe( true );

		await waitFor( () => expect( pending.has( 'room-b' ) ).toBe( true ) );
		await act( async () => {
			pending.get( 'room-b' ).resolve( [ CHARLIE ] );
		} );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( userIds( result ) ).toEqual( [ 4 ] );

		await act( async () => {
			pending.get( 'room-a' ).resolve( [ ALICE, BOB ] );
		} );
		await flushMicrotasks();

		expect( userIds( result ) ).toEqual( [ 4 ] );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBe( null );
	} );

	it( 'should ignore a late shared-subscriber response from the previous room', async () => {
		const pending = createPendingFetches();
		const sharedCallback = vi.fn();
		const { result, rerender } = renderHook(
			( { room } ) => usePresenceUsers( room ),
			{ initialProps: { room: 'room-a' } }
		);
		const unsubscribeShared = subscribeToPresencePolling(
			'room-a',
			DEFAULT_FIELDS,
			sharedCallback
		);

		try {
			await waitFor( () =>
				expect( pending.has( 'room-a' ) ).toBe( true )
			);
			const { signal } = apiFetch.mock.calls[ 0 ][ 0 ];

			rerender( { room: 'room-b' } );

			expect( signal.aborted ).toBe( false );

			await waitFor( () =>
				expect( pending.has( 'room-b' ) ).toBe( true )
			);
			await act( async () => {
				pending.get( 'room-b' ).resolve( [ CHARLIE ] );
			} );
			await waitFor( () =>
				expect( result.current.isLoading ).toBe( false )
			);
			expect( userIds( result ) ).toEqual( [ 4 ] );

			await act( async () => {
				pending.get( 'room-a' ).resolve( [ ALICE, BOB ] );
			} );
			await flushMicrotasks();

			expect( sharedCallback ).toHaveBeenCalledWith( {
				entries: [ ALICE, BOB ],
				error: null,
			} );
			expect( userIds( result ) ).toEqual( [ 4 ] );
			expect( result.current.isLoading ).toBe( false );
			expect( result.current.error ).toBe( null );
		} finally {
			unsubscribeShared();
		}
	} );

	it( 'should only expose the final room when switching rooms repeatedly', async () => {
		const pending = createPendingFetches();
		const mockError = new Error( 'Late room B error' );
		const { result, rerender } = renderHook(
			( { room } ) => usePresenceUsers( room ),
			{ initialProps: { room: 'room-a' } }
		);

		await waitFor( () => expect( pending.has( 'room-a' ) ).toBe( true ) );

		rerender( { room: 'room-b' } );
		expect( result.current.users ).toEqual( [] );
		expect( result.current.isLoading ).toBe( true );

		await waitFor( () => expect( pending.has( 'room-b' ) ).toBe( true ) );

		rerender( { room: 'room-c' } );
		expect( result.current.users ).toEqual( [] );
		expect( result.current.isLoading ).toBe( true );
		expect( result.current.error ).toBe( null );

		await waitFor( () => expect( pending.has( 'room-c' ) ).toBe( true ) );
		await act( async () => {
			pending.get( 'room-c' ).resolve( [ DAVID ] );
		} );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( userIds( result ) ).toEqual( [ 5 ] );

		await act( async () => {
			pending.get( 'room-a' ).resolve( [ ALICE, BOB ] );
			pending.get( 'room-b' ).reject( mockError );
		} );
		await flushMicrotasks();

		expect( userIds( result ) ).toEqual( [ 5 ] );
		expect( result.current.isPresent ).toBe( true );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBe( null );
	} );

	it( 'should abort a pending request and stay quiet after unmount', async () => {
		const pending = createPendingFetches();
		const consoleError = vi
			.spyOn( console, 'error' )
			.mockImplementation( () => {} );

		try {
			const { result, unmount } = renderHook( () =>
				usePresenceUsers( 'room-a' )
			);

			await waitFor( () =>
				expect( pending.has( 'room-a' ) ).toBe( true )
			);
			const { signal } = apiFetch.mock.calls[ 0 ][ 0 ];

			expect( result.current.isLoading ).toBe( true );

			unmount();

			expect( signal.aborted ).toBe( true );
			expect( heartbeatTickCallback ).toBe( null );

			await act( async () => {
				pending.get( 'room-a' ).resolve( [ ALICE ] );
			} );
			await flushMicrotasks();

			expect( consoleError ).not.toHaveBeenCalled();
			expect( result.current.users ).toEqual( [] );
			expect( result.current.isLoading ).toBe( true );
			expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		} finally {
			consoleError.mockRestore();
		}
	} );
} );
