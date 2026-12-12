'use strict';

const MARKER = '<!-- presence-api:release-props -->';
const RELEASE_BRANCH = 'release-please--';
// Only the Presence API release collects props.
const PLUGIN_RELEASE_BRANCH = `${ RELEASE_BRANCH }branches--main--components--presence-api`;
// Plugin releases are tagged vX.Y.Z. The releases list also holds Playground
// preview releases (preview-pr-N) and release-please drafts, neither of which
// may set the cutoff.
const RELEASE_TAG = /^v\d+\.\d+\.\d+$/;
const WPORG_LOOKUP =
	'https://profiles.wordpress.org/wp-json/wporg-github/v1/lookup/';
// props-bot writes this sentence under an "## Unlinked Accounts" heading for
// every contributor with no WordPress.org account linked to their GitHub one.
// See commentProps() in WordPress/props-bot-action, src/github.js. Logins
// cannot contain a period, so the sentence ends at the first one.
const UNLINKED =
	/^The following contributors have not linked their GitHub and WordPress\.org accounts: ([^.]+)\./m;

function findCutoff( releases ) {
	return releases
		.filter(
			( r ) =>
				! r.draft &&
				r.published_at &&
				RELEASE_TAG.test( r.tag_name || '' )
		)
		.map( ( r ) => r.published_at )
		.sort()
		.pop();
}

// Pull requests merged before the comment switched to Co-authored-by lines still carry this line, and only the WordPress.org username is known for them.
const SVN_PROPS = /^Props (.+)\.$/m;

// Reads only WordPress.org addresses, since any other one is redacted in the comment and credits nobody.
function parseCoAuthors( body ) {
	const lines = [
		...body.matchAll(
			/^Co-authored-by: \S+ <[^@>]+@git\.wordpress\.org>$/gm
		),
	].map( ( m ) => m[ 0 ] );
	if ( lines.length > 0 ) {
		return lines;
	}
	return ( body.match( SVN_PROPS )?.[ 1 ] ?? '' )
		.split( ',' )
		.map( ( n ) => n.trim() )
		.filter( Boolean )
		.map(
			( slug ) =>
				`Co-authored-by: ${ slug } <${ slug }@git.wordpress.org>`
		);
}

function coAuthorSlugs( body ) {
	return [ ...body.matchAll( /<([^@>]+)@git\.wordpress\.org>/g ) ].map(
		( m ) => m[ 1 ]
	);
}

// A pull request whose only contributor is unlinked gets no Co-authored-by line, and those are the ones the recovery below exists for.
function isPropsBotComment( comment ) {
	return (
		comment.user.login === 'github-actions[bot]' &&
		( comment.body.includes( 'Co-authored-by: ' ) ||
			SVN_PROPS.test( comment.body ) ||
			UNLINKED.test( comment.body ) )
	);
}

function parseUnlinkedLogins( body ) {
	const match = body.match( UNLINKED );
	if ( ! match ) {
		return [];
	}
	return match[ 1 ]
		.split( ',' )
		.map( ( n ) => n.trim().replace( /^@/, '' ) )
		.filter( Boolean );
}

// Asks WordPress.org which of these GitHub logins now have a linked profile.
// Same endpoint props-bot uses, so a login resolves here exactly when it would
// have resolved there.
async function resolveWPOrgLogins( logins, { userAgent, fetchImpl = fetch } ) {
	if ( logins.length === 0 ) {
		return [];
	}

	const response = await fetchImpl( WPORG_LOOKUP, {
		method: 'POST',
		headers: {
			'Content-Type': 'application/json',
			'User-Agent': userAgent,
		},
		body: JSON.stringify( { github_user: logins } ),
	} );

	if ( ! response.ok ) {
		throw new Error(
			`WordPress.org lookup responded ${ response.status }.`
		);
	}

	const data = await response.json();

	// An unlinked login comes back as `false` rather than an object.
	return logins
		.filter( ( login ) => data?.[ login ]?.slug )
		.map(
			( login ) =>
				`Co-authored-by: ${ login } <${ data[ login ].slug }@git.wordpress.org>`
		);
}

// PROPS_SORT_LAST lists the maintainers' WordPress.org usernames in order, comma-separated.
function maintainersFrom( value = '' ) {
	return value
		.split( ',' )
		.map( ( n ) => n.trim().toLowerCase() )
		.filter( Boolean );
}

function slugOf( line ) {
	return ( line.match( /<([^@>]+)@git\.wordpress\.org>/ )?.[ 1 ] ?? line )
		.trim()
		.toLowerCase();
}

// Keeps everyone else in their order and moves the maintainers to the end, in PROPS_SORT_LAST's order.
function maintainersLast( items, maintainers ) {
	const rank = new Map( maintainers.map( ( m, i ) => [ m, i ] ) );
	return [
		...items.filter( ( item ) => ! rank.has( slugOf( item ) ) ),
		...items
			.filter( ( item ) => rank.has( slugOf( item ) ) )
			.sort(
				( a, b ) => rank.get( slugOf( a ) ) - rank.get( slugOf( b ) )
			),
	];
}

// Keeps the first line for each email, since the email is what WordPress.org credits.
function dedupeCoAuthors( lines ) {
	const seen = new Set();
	return lines.filter( ( line ) => {
		const email = line.match( /<([^>]+)>$/ )[ 1 ].toLowerCase();
		if ( seen.has( email ) ) {
			return false;
		}
		seen.add( email );
		return true;
	} );
}

function buildComment( lines ) {
	return [
		MARKER,
		'',
		'Everyone credited on a pull request merged since the last release:',
		'',
		'```',
		...lines,
		'```',
	].join( '\n' );
}

async function run( {
	github,
	context,
	core,
	env = process.env,
	fetchImpl = fetch,
} ) {
	const { owner, repo } = context.repo;

	// 1. Look the release PR up, since release-please only reports it on runs that touched it.
	const { data: openPRs } = await github.rest.pulls.list( {
		owner,
		repo,
		state: 'open',
		base: 'main',
		per_page: 100,
	} );
	const prNumber =
		openPRs.find( ( pr ) => pr.head.ref === PLUGIN_RELEASE_BRANCH )
			?.number ?? 0;
	if ( ! prNumber ) {
		core.info( 'No open release PR; skipping comment.' );
		return;
	}

	// 2. Get cutoff from the latest published plugin release.
	const { data: releases } = await github.rest.repos.listReleases( {
		owner,
		repo,
		per_page: 100,
	} );
	const cutoff = findCutoff( releases );

	// 3. List merged PRs since cutoff, skipping the release PR and bot-managed branches.
	const allClosed = await github.paginate( github.rest.pulls.list, {
		owner,
		repo,
		state: 'closed',
		base: 'main',
		per_page: 100,
	} );
	const mergedPRs = allClosed.filter(
		( pr ) =>
			pr.merged_at &&
			pr.number !== prNumber &&
			! pr.head.ref.startsWith( RELEASE_BRANCH ) &&
			! pr.head.ref.startsWith( 'docs/add-' ) &&
			( ! cutoff || pr.merged_at >= cutoff )
	);

	// 4. Collect each merged PR's latest props-bot comment.
	const propsBodies = (
		await Promise.all(
			mergedPRs.map( ( pr ) =>
				github.rest.issues.listComments( {
					owner,
					repo,
					issue_number: pr.number,
					per_page: 100,
				} )
			)
		)
	)
		.map( ( { data: comments } ) => comments.findLast( isPropsBotComment ) )
		.filter( Boolean )
		.map( ( c ) => c.body );

	const propped = propsBodies.flatMap( parseCoAuthors );
	const unlinked = [
		...new Set( propsBodies.flatMap( parseUnlinkedLogins ) ),
	];

	if ( propped.length === 0 && unlinked.length === 0 ) {
		core.info( 'No props found across merged PRs; skipping comment.' );
		return;
	}

	// 5. Re-resolve anyone props-bot recorded as unlinked. That comment is a
	//    snapshot taken while the pull request was open, and every trigger in
	//    props-bot.yml requires an open pull request, so nothing refreshes it
	//    after merge. Without this, linking a WordPress.org account any time
	//    after your own pull request merges drops you from the release props
	//    permanently. Checking here moves the deadline to the release.
	let recovered = [];
	try {
		recovered = await resolveWPOrgLogins( unlinked, {
			userAgent: `${ owner }/${ repo }`,
			fetchImpl,
		} );
	} catch ( error ) {
		// Losing a late linker is better than losing the whole props comment.
		core.warning(
			`Could not re-check unlinked accounts: ${ error.message }`
		);
	}

	if ( recovered.length > 0 ) {
		core.info(
			`Contributors linked since their pull request merged: ${ recovered.join(
				', '
			) }.`
		);
	}

	const lines = maintainersLast(
		dedupeCoAuthors( [ ...propped, ...recovered ] ),
		maintainersFrom( env.PROPS_SORT_LAST )
	);

	if ( lines.length === 0 ) {
		core.info(
			'Every contributor since the last release is still unlinked; skipping comment.'
		);
		return;
	}

	// 6. Find or create sticky comment on the release PR.
	const { data: releaseComments } = await github.rest.issues.listComments( {
		owner,
		repo,
		issue_number: prNumber,
	} );
	const existing = releaseComments.find( ( c ) => c.body.includes( MARKER ) );
	const body = buildComment( lines );

	if ( existing ) {
		await github.rest.issues.updateComment( {
			owner,
			repo,
			comment_id: existing.id,
			body,
		} );
	} else {
		await github.rest.issues.createComment( {
			owner,
			repo,
			issue_number: prNumber,
			body,
		} );
	}
}

module.exports = run;
module.exports.findCutoff = findCutoff;
module.exports.parseCoAuthors = parseCoAuthors;
module.exports.coAuthorSlugs = coAuthorSlugs;
module.exports.parseUnlinkedLogins = parseUnlinkedLogins;
module.exports.isPropsBotComment = isPropsBotComment;
module.exports.resolveWPOrgLogins = resolveWPOrgLogins;
module.exports.dedupeCoAuthors = dedupeCoAuthors;
module.exports.maintainersFrom = maintainersFrom;
module.exports.maintainersLast = maintainersLast;
module.exports.buildComment = buildComment;
module.exports.MARKER = MARKER;
