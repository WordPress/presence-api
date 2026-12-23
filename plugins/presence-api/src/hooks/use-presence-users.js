/**
 * WordPress dependencies
 */
import { useState, useEffect } from '@wordpress/element';
import { useSelect } from '@wordpress/data';

/**
 * Internal dependencies
 */
import { isHeartbeatAvailable } from '../utils/heartbeat-events';
import { subscribeToPresencePolling } from '../utils/presence-poll-coordinator';

const EMPTY_USERS = [];

const EMPTY_STATE = {
	room: null,
	users: EMPTY_USERS,
	isLoading: false,
	error: null,
};

/**
 * Subscribes to WordPress Heartbeat to poll for presence room occupants.
 *
 * When `room` is null or undefined, no requests run and the hook reports
 * empty presence.
 *
 * @param {string|null|undefined} room                        Presence room id (e.g. `postType/post:123`).
 * @param {Object}                [options]
 * @param {boolean}               [options.includeSelf=false] When false, the current user is
 *                                                            excluded from `users`.
 * @param {string}                [options.fields]            Optional `_fields` parameter to
 *                                                            limit response fields.
 *
 * @return {{
 *   isPresent: boolean,
 *   isLoading: boolean,
 *   users: Array<{
 *     id: number,
 *     displayName: string,
 *     avatarUrl: string
 *   }>,
 *   error: Error|null
 * }} The room's occupants and the state of the poll behind them.
 */
export default function usePresenceUsers( room, options = {} ) {
	const { includeSelf = false, fields = 'user_id,display_name,avatar_url' } =
		options;

	const [ result, setResult ] = useState( EMPTY_STATE );

	const currentUserId = useSelect(
		( select ) => select( 'core' ).getCurrentUser()?.id,
		[]
	);

	useEffect( () => {
		if ( ! room ) {
			setResult( EMPTY_STATE );
			return;
		}

		if ( ! isHeartbeatAvailable() ) {
			setResult( {
				room,
				users: EMPTY_USERS,
				isLoading: false,
				error: null,
			} );
			return;
		}

		setResult( ( previous ) =>
			previous.room === room
				? previous
				: { room, users: EMPTY_USERS, isLoading: true, error: null }
		);

		let cancelled = false;

		const unsubscribe = subscribeToPresencePolling(
			room,
			fields,
			( { entries, error: fetchError } ) => {
				if ( cancelled ) {
					return;
				}

				if ( fetchError ) {
					setResult( {
						room,
						users: EMPTY_USERS,
						isLoading: false,
						error: fetchError,
					} );
					return;
				}

				if ( ! Array.isArray( entries ) ) {
					setResult( {
						room,
						users: EMPTY_USERS,
						isLoading: false,
						error: null,
					} );
					return;
				}

				const presentUsers = [];
				const seen = new Set();

				for ( const entry of entries ) {
					const userId = Number( entry.user_id );

					if (
						userId <= 0 ||
						seen.has( userId ) ||
						( ! includeSelf && userId === currentUserId )
					) {
						continue;
					}

					seen.add( userId );
					presentUsers.push( {
						id: userId,
						displayName: entry.display_name || `User ${ userId }`,
						avatarUrl: entry.avatar_url || '',
					} );
				}

				setResult( {
					room,
					users: presentUsers,
					isLoading: false,
					error: null,
				} );
			}
		);

		return () => {
			cancelled = true;
			unsubscribe();
		};
	}, [ room, currentUserId, includeSelf, fields ] );

	if ( ! room ) {
		return {
			isPresent: false,
			isLoading: false,
			users: EMPTY_USERS,
			error: null,
		};
	}

	if ( result.room !== room ) {
		return {
			isPresent: false,
			isLoading: true,
			users: EMPTY_USERS,
			error: null,
		};
	}

	return {
		isPresent: result.users.length > 0,
		isLoading: result.isLoading,
		users: result.users,
		error: result.error,
	};
}
