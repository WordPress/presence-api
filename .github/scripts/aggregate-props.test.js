'use strict';

const { test, mock } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const run = require( './aggregate-props.js' );
const {
	findCutoff,
	parseCoAuthors,
	coAuthorSlugs,
	parseUnlinkedLogins,
	resolveWPOrgLogins,
	isPropsBotComment,
	dedupeCoAuthors,
	maintainersFrom,
	maintainersLast,
	buildComment,
	MARKER,
} = run;

// ---------------------------------------------------------------------------
// Fixtures
// ---------------------------------------------------------------------------

const RELEASE_PR = 99;
const context = { repo: { owner: 'WordPress', repo: 'presence-api' } };

function makePR( number, ref, merged_at = '2026-07-10T00:00:00Z' ) {
	return { number, merged_at, head: { ref } };
}

function propsComment( body ) {
	return { id: 1, user: { login: 'github-actions[bot]' }, body };
}

function makeRelease( tag_name, published_at, draft = false ) {
	return { tag_name, published_at, draft };
}

function buildGithub( {
	releases = [],
	prs = [],
	openPRs = [
		{
			number: RELEASE_PR,
			head: {
				ref: 'release-please--branches--main--components--presence-api',
			},
		},
	],
	commentsByPR = {},
} = {} ) {
	return {
		rest: {
			repos: {
				listReleases: async () => ( { data: releases } ),
			},
			pulls: {
				list: async ( { state } ) => ( {
					data: state === 'open' ? openPRs : prs,
				} ),
			},
			issues: {
				listComments: async ( { issue_number } ) => ( {
					data: commentsByPR[ issue_number ] ?? [],
				} ),
				createComment: mock.fn( async () => {} ),
				updateComment: mock.fn( async () => {} ),
			},
		},
		paginate: async ( _fn, _params ) => prs,
	};
}

function makeEnv( overrides = {} ) {
	return {
		PROPS_SORT_LAST: '',
		...overrides,
	};
}

function coAuthor( slug, login = slug ) {
	return `Co-authored-by: ${ login } <${ slug }@git.wordpress.org>`;
}

// Reproduces what commentProps() in WordPress/props-bot-action posts for the default `git` format.
function propsBotBody( { linked = [], unlinked = [] } = {} ) {
	let body =
		'<!-- props-bot -->\n' +
		'The following accounts have interacted with this PR and/or linked issues.' +
		' I will continue to update these lists as activity occurs.\n\n';

	if ( unlinked.length > 0 ) {
		body +=
			'## Unlinked Accounts\n\n' +
			'The following contributors have not linked their GitHub and WordPress.org accounts: @' +
			unlinked.join( ', @' ) +
			'.\n\n' +
			'Contributors, please [read how to link your accounts](https://make.wordpress.org/core/2020/03/19/associating-github-accounts-with-wordpress-org-profiles/)' +
			' to ensure your work is properly credited in WordPress releases.\n\n';
	}

	body +=
		"If you're merging code through a pull request on GitHub, copy and paste the following into the bottom of the merge commit message.\n\n" +
		'```\n';
	if ( unlinked.length > 0 ) {
		body += 'Unlinked contributors: ' + unlinked.join( ', ' ) + '.\n\n';
	}
	body += linked.map( ( slug ) => coAuthor( slug ) ).join( '\n' );
	body += '\n```\n\n';

	return (
		body +
		"**To understand the WordPress project's expectations around crediting contributors, please [review the Contributor Attribution page in the Core Handbook](https://make.wordpress.org/core/handbook/best-practices/contributor-attribution-props/).**\n" +
		'\n---\n\n<details>\n<summary>Props Bot commands</summary>\n<br />\n\n' +
		'You can trigger Props Bot actions by commenting on this PR:\n\n' +
		'- `@propsbot add <username>` to give props to a GitHub or WordPress.org user. Requires write access.\n\n' +
		'</details>\n'
	);
}

// `slugs` maps a GitHub login to the WordPress.org slug it now resolves to.
// Anything absent comes back as `false`, which is what the real endpoint sends
// for an account that is still unlinked.
function fakeLookup( slugs = {}, { ok = true, status = 200 } = {} ) {
	return mock.fn( async ( _url, options ) => {
		const { github_user: logins } = JSON.parse( options.body );
		const data = Object.fromEntries(
			logins.map( ( login ) => [
				login,
				slugs[ login ] ? { slug: slugs[ login ] } : false,
			] )
		);
		return { ok, status, json: async () => data };
	} );
}

// ---------------------------------------------------------------------------
// parseCoAuthors
// ---------------------------------------------------------------------------

test( 'parseCoAuthors: returns each Co-authored-by line', () => {
	assert.deepEqual(
		parseCoAuthors( propsBotBody( { linked: [ 'alice', 'bob' ] } ) ),
		[ coAuthor( 'alice' ), coAuthor( 'bob' ) ]
	);
} );

test( 'parseCoAuthors: returns empty array when nobody is credited', () => {
	assert.deepEqual(
		parseCoAuthors( propsBotBody( { unlinked: [ 'alice-gh' ] } ) ),
		[]
	);
} );

test( 'parseCoAuthors: skips a line whose address is not a WordPress.org one', () => {
	const body = [
		coAuthor( 'alice' ),
		'Co-authored-by: Carol <[redacted]>',
		'Co-authored-by: dave <dave@example.com>',
	].join( '\n' );
	assert.deepEqual( parseCoAuthors( body ), [ coAuthor( 'alice' ) ] );
} );

test( 'parseCoAuthors: reads the Props line of a comment posted before the switch', () => {
	const body =
		'Core Committers: Use this line as a base for the props when committing in SVN:\n' +
		'```\nProps alice, bob.\n```\n';
	assert.deepEqual( parseCoAuthors( body ), [
		coAuthor( 'alice' ),
		coAuthor( 'bob' ),
	] );
} );

test( 'parseCoAuthors: does not read the "Props Bot commands" heading as a Props line', () => {
	assert.deepEqual( parseCoAuthors( propsBotBody() ), [] );
} );

// ---------------------------------------------------------------------------
// coAuthorSlugs
// ---------------------------------------------------------------------------

test( 'coAuthorSlugs: returns the WordPress.org username from each line', () => {
	assert.deepEqual(
		coAuthorSlugs(
			[ coAuthor( 'alice', 'alice-gh' ), coAuthor( 'bob' ) ].join( '\n' )
		),
		[ 'alice', 'bob' ]
	);
} );

// ---------------------------------------------------------------------------
// parseUnlinkedLogins
// ---------------------------------------------------------------------------

test( 'parseUnlinkedLogins: extracts the logins, stripping the @ and ignoring the period in WordPress.org', () => {
	const body = propsBotBody( {
		linked: [ 'joefusco' ],
		unlinked: [ 'alice-gh', 'bob', 'carol99' ],
	} );
	assert.deepEqual( parseUnlinkedLogins( body ), [
		'alice-gh',
		'bob',
		'carol99',
	] );
} );

test( 'parseUnlinkedLogins: returns empty array when there is no unlinked section', () => {
	assert.deepEqual(
		parseUnlinkedLogins( propsBotBody( { linked: [ 'alice' ] } ) ),
		[]
	);
} );

// ---------------------------------------------------------------------------
// isPropsBotComment
// ---------------------------------------------------------------------------

test( 'isPropsBotComment: matches a comment that only has an unlinked section', () => {
	const body = propsBotBody( { unlinked: [ 'alice-gh' ] } );
	assert.ok( ! body.includes( 'Co-authored-by: ' ) );
	assert.ok( isPropsBotComment( propsComment( body ) ) );
} );

// ---------------------------------------------------------------------------
// resolveWPOrgLogins
// ---------------------------------------------------------------------------

test( 'resolveWPOrgLogins: returns a Co-authored-by line for logins that resolve and drops the rest', async () => {
	const fetchImpl = fakeLookup( { 'alice-gh': 'alice' } );
	assert.deepEqual(
		await resolveWPOrgLogins( [ 'alice-gh', 'bob' ], {
			userAgent: 'test',
			fetchImpl,
		} ),
		[ coAuthor( 'alice', 'alice-gh' ) ]
	);
} );

test( 'resolveWPOrgLogins: throws when the endpoint fails', async () => {
	const fetchImpl = fakeLookup( {}, { ok: false, status: 503 } );
	await assert.rejects(
		() =>
			resolveWPOrgLogins( [ 'alice-gh' ], {
				userAgent: 'test',
				fetchImpl,
			} ),
		/503/
	);
} );

// ---------------------------------------------------------------------------
// findCutoff
// ---------------------------------------------------------------------------

test( 'findCutoff: returns the newest published plugin release', () => {
	assert.equal(
		findCutoff( [
			makeRelease( 'v0.1.8', '2026-07-24T17:51:03Z' ),
			makeRelease( 'v0.1.9', '2026-07-26T15:22:39Z' ),
		] ),
		'2026-07-26T15:22:39Z'
	);
} );

test( 'findCutoff: ignores Playground preview releases', () => {
	assert.equal(
		findCutoff( [
			makeRelease( 'preview-pr-149', '2026-07-27T18:01:25Z' ),
			makeRelease( 'v0.1.9', '2026-07-26T15:22:39Z' ),
		] ),
		'2026-07-26T15:22:39Z'
	);
} );

test( 'findCutoff: ignores draft releases', () => {
	assert.equal(
		findCutoff( [
			makeRelease( 'v0.2.0', '2026-08-01T00:00:00Z', true ),
			makeRelease( 'v0.1.9', '2026-07-26T15:22:39Z' ),
		] ),
		'2026-07-26T15:22:39Z'
	);
} );

test( 'findCutoff: returns undefined when there is no published release', () => {
	assert.equal(
		findCutoff( [ makeRelease( 'preview-pr-1', '2026-07-01T00:00:00Z' ) ] ),
		undefined
	);
	assert.equal( findCutoff( [] ), undefined );
} );

// ---------------------------------------------------------------------------
// dedupeCoAuthors
// ---------------------------------------------------------------------------

test( 'dedupeCoAuthors: keeps the first line for each email', () => {
	assert.deepEqual(
		dedupeCoAuthors( [
			coAuthor( 'alice', 'alice-gh' ),
			coAuthor( 'bob' ),
			coAuthor( 'alice' ),
		] ),
		[ coAuthor( 'alice', 'alice-gh' ), coAuthor( 'bob' ) ]
	);
} );

// ---------------------------------------------------------------------------
// maintainersFrom / maintainersLast
// ---------------------------------------------------------------------------

test( 'maintainersFrom: splits, trims and lowercases the list', () => {
	assert.deepEqual( maintainersFrom( ' Alice, bob ,' ), [ 'alice', 'bob' ] );
	assert.deepEqual( maintainersFrom( undefined ), [] );
} );

test( 'maintainersLast: moves maintainers to the end in the listed order', () => {
	assert.deepEqual(
		maintainersLast(
			[
				coAuthor( 'second' ),
				coAuthor( 'alice' ),
				coAuthor( 'first', 'first-gh' ),
				coAuthor( 'bob' ),
			],
			[ 'first', 'second' ]
		),
		[
			coAuthor( 'alice' ),
			coAuthor( 'bob' ),
			coAuthor( 'first', 'first-gh' ),
			coAuthor( 'second' ),
		]
	);
} );

test( 'maintainersLast: leaves the order alone when no maintainer is listed', () => {
	const lines = [ coAuthor( 'alice' ), coAuthor( 'bob' ) ];
	assert.deepEqual( maintainersLast( lines, [] ), lines );
} );

// ---------------------------------------------------------------------------
// buildComment
// ---------------------------------------------------------------------------

test( 'buildComment: starts with the sticky marker', () => {
	assert.ok( buildComment( [ coAuthor( 'alice' ) ] ).startsWith( MARKER ) );
} );

test( 'buildComment: puts the lines in a fenced code block', () => {
	assert.ok(
		buildComment( [ coAuthor( 'alice' ), coAuthor( 'bob' ) ] ).includes(
			'```\n' + coAuthor( 'alice' ) + '\n' + coAuthor( 'bob' ) + '\n```'
		)
	);
} );

test( 'buildComment: keeps the usernames readable by coAuthorSlugs', () => {
	assert.deepEqual(
		coAuthorSlugs(
			buildComment( [
				coAuthor( 'alice', 'alice-gh' ),
				coAuthor( 'bob' ),
			] )
		),
		[ 'alice', 'bob' ]
	);
} );

// ---------------------------------------------------------------------------
// run()
// ---------------------------------------------------------------------------

test( 'run: creates a new comment when no sticky comment exists', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [ propsComment( 'Props alice, bob.' ) ],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: () => {}, setFailed: mock.fn() };

	await run( { github, context, core, env: makeEnv() } );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 1 );
	const { issue_number, body } =
		github.rest.issues.createComment.mock.calls[ 0 ].arguments[ 0 ];
	assert.equal( issue_number, RELEASE_PR );
	assert.ok( body.startsWith( MARKER ) );
	assert.ok(
		body.includes( coAuthor( 'alice' ) + '\n' + coAuthor( 'bob' ) )
	);
} );

test( 'run: updates an existing sticky comment', async () => {
	const stale = {
		id: 55,
		user: { login: 'github-actions[bot]' },
		body: `${ MARKER }\n\nProps old.`,
	};
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [ propsComment( 'Props carol.' ) ],
			[ RELEASE_PR ]: [ stale ],
		},
	} );
	const core = { info: () => {}, setFailed: mock.fn() };

	await run( { github, context, core, env: makeEnv() } );

	assert.equal( github.rest.issues.updateComment.mock.calls.length, 1 );
	const { comment_id, body } =
		github.rest.issues.updateComment.mock.calls[ 0 ].arguments[ 0 ];
	assert.equal( comment_id, 55 );
	assert.ok( body.includes( coAuthor( 'carol' ) ) );
	assert.ok( ! body.includes( 'Props old.' ) );
} );

test( 'run: skips posting when no merged PRs have props comments', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: { 10: [], [ RELEASE_PR ]: [] },
	} );
	const core = { info: mock.fn(), setFailed: mock.fn() };

	await run( { github, context, core, env: makeEnv() } );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 0 );
	assert.equal( github.rest.issues.updateComment.mock.calls.length, 0 );
} );

test( 'run: excludes PRs merged before the cutoff date', async () => {
	const github = buildGithub( {
		releases: [ makeRelease( 'v0.1.9', '2026-07-15T00:00:00Z' ) ],
		prs: [ makePR( 10, 'feature/old', '2026-07-01T00:00:00Z' ) ],
		commentsByPR: {
			10: [ propsComment( 'Props alice.' ) ],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), setFailed: mock.fn() };

	await run( { github, context, core, env: makeEnv() } );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 0 );
} );

test( 'run: excludes the release PR itself', async () => {
	const github = buildGithub( {
		prs: [ makePR( RELEASE_PR, 'feature/foo' ) ],
		commentsByPR: { [ RELEASE_PR ]: [ propsComment( 'Props alice.' ) ] },
	} );
	const core = { info: mock.fn(), setFailed: mock.fn() };

	await run( { github, context, core, env: makeEnv() } );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 0 );
} );

test( 'run: excludes release-please-- and docs/add- branches', async () => {
	const github = buildGithub( {
		prs: [
			makePR( 20, 'release-please--branches--main' ),
			makePR( 21, 'docs/add-alice-to-contributors' ),
		],
		commentsByPR: {
			20: [ propsComment( 'Props alice.' ) ],
			21: [ propsComment( 'Props bob.' ) ],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), setFailed: mock.fn() };

	await run( { github, context, core, env: makeEnv() } );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 0 );
} );

test( 'run: applies PROPS_SORT_LAST and deduplicates across PRs', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ), makePR( 11, 'feature/bar' ) ],
		commentsByPR: {
			10: [ propsComment( 'Props alice, maintainer.' ) ],
			11: [ propsComment( 'Props bob, alice.' ) ],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: () => {}, setFailed: mock.fn() };

	await run( {
		github,
		context,
		core,
		env: makeEnv( { PROPS_SORT_LAST: 'maintainer' } ),
	} );

	const body =
		github.rest.issues.createComment.mock.calls[ 0 ].arguments[ 0 ].body;
	assert.ok(
		body.includes(
			[
				coAuthor( 'alice' ),
				coAuthor( 'bob' ),
				coAuthor( 'maintainer' ),
			].join( '\n' )
		)
	);
} );

test( 'run: comments on the Presence API release PR, not another plugin release PR', async () => {
	const github = buildGithub( {
		openPRs: [
			{ number: 7, head: { ref: 'feature/unrelated' } },
			{
				number: 8,
				head: {
					ref: 'release-please--branches--main--components--presence-scenes',
				},
			},
			{
				number: RELEASE_PR,
				head: {
					ref: 'release-please--branches--main--components--presence-api',
				},
			},
		],
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [ propsComment( 'Props alice.' ) ],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: () => {}, setFailed: mock.fn() };

	await run( {
		github,
		context,
		core,
		env: makeEnv(),
	} );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 1 );
	assert.equal(
		github.rest.issues.createComment.mock.calls[ 0 ].arguments[ 0 ]
			.issue_number,
		RELEASE_PR
	);
} );

// ---------------------------------------------------------------------------
// run(): recovering contributors who linked after their pull request merged
// ---------------------------------------------------------------------------

test( 'run: credits a contributor who linked after their pull request merged', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [
				propsComment(
					propsBotBody( {
						linked: [ 'joefusco' ],
						unlinked: [ 'alice-gh' ],
					} )
				),
			],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), warning: mock.fn(), setFailed: mock.fn() };
	const fetchImpl = fakeLookup( { 'alice-gh': 'alice' } );

	await run( { github, context, core, env: makeEnv(), fetchImpl } );

	const body =
		github.rest.issues.createComment.mock.calls[ 0 ].arguments[ 0 ].body;
	assert.ok(
		body.includes(
			coAuthor( 'joefusco' ) + '\n' + coAuthor( 'alice', 'alice-gh' )
		)
	);
} );

test( 'run: credits a contributor whose pull request credited nobody at all', async () => {
	// Nobody on the pull request was linked at merge time, so props-bot wrote no Co-authored-by line.
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [
				propsComment( propsBotBody( { unlinked: [ 'alice-gh' ] } ) ),
			],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), warning: mock.fn(), setFailed: mock.fn() };
	const fetchImpl = fakeLookup( { 'alice-gh': 'alice' } );

	await run( { github, context, core, env: makeEnv(), fetchImpl } );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 1 );
	const body =
		github.rest.issues.createComment.mock.calls[ 0 ].arguments[ 0 ].body;
	assert.ok( body.includes( coAuthor( 'alice', 'alice-gh' ) ) );
} );

test( 'run: posts nothing when every contributor is still unlinked', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [
				propsComment( propsBotBody( { unlinked: [ 'alice-gh' ] } ) ),
			],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), warning: mock.fn(), setFailed: mock.fn() };

	await run( {
		github,
		context,
		core,
		env: makeEnv(),
		fetchImpl: fakeLookup(),
	} );

	assert.equal( github.rest.issues.createComment.mock.calls.length, 0 );
	assert.equal( github.rest.issues.updateComment.mock.calls.length, 0 );
} );

test( 'run: does not call WordPress.org when nobody is unlinked', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [ propsComment( propsBotBody( { linked: [ 'alice' ] } ) ) ],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), warning: mock.fn(), setFailed: mock.fn() };
	const fetchImpl = fakeLookup();

	await run( { github, context, core, env: makeEnv(), fetchImpl } );

	assert.equal( fetchImpl.mock.calls.length, 0 );
	assert.equal( github.rest.issues.createComment.mock.calls.length, 1 );
} );

test( 'run: still posts known props when the WordPress.org lookup fails', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: {
			10: [
				propsComment(
					propsBotBody( {
						linked: [ 'joefusco' ],
						unlinked: [ 'alice-gh' ],
					} )
				),
			],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), warning: mock.fn(), setFailed: mock.fn() };

	await run( {
		github,
		context,
		core,
		env: makeEnv(),
		fetchImpl: fakeLookup( {}, { ok: false, status: 503 } ),
	} );

	assert.equal( core.warning.mock.calls.length, 1 );
	assert.equal( core.setFailed.mock.calls.length, 0 );
	const body =
		github.rest.issues.createComment.mock.calls[ 0 ].arguments[ 0 ].body;
	assert.ok( body.includes( coAuthor( 'joefusco' ) ) );
} );

test( 'run: asks WordPress.org about each unlinked login only once', async () => {
	const github = buildGithub( {
		prs: [ makePR( 10, 'feature/foo' ), makePR( 11, 'feature/bar' ) ],
		commentsByPR: {
			10: [
				propsComment(
					propsBotBody( {
						linked: [ 'joefusco' ],
						unlinked: [ 'alice-gh' ],
					} )
				),
			],
			11: [
				propsComment(
					propsBotBody( {
						linked: [ 'joefusco' ],
						unlinked: [ 'alice-gh' ],
					} )
				),
			],
			[ RELEASE_PR ]: [],
		},
	} );
	const core = { info: mock.fn(), warning: mock.fn(), setFailed: mock.fn() };
	const fetchImpl = fakeLookup( { 'alice-gh': 'alice' } );

	await run( { github, context, core, env: makeEnv(), fetchImpl } );

	assert.equal( fetchImpl.mock.calls.length, 1 );
	const sent = JSON.parse( fetchImpl.mock.calls[ 0 ].arguments[ 1 ].body );
	assert.deepEqual( sent.github_user, [ 'alice-gh' ] );
} );

test( 'run: skips when no release PR is open', async () => {
	const github = buildGithub( {
		openPRs: [ { number: 7, head: { ref: 'feature/unrelated' } } ],
		prs: [ makePR( 10, 'feature/foo' ) ],
		commentsByPR: { 10: [ propsComment( 'Props alice.' ) ] },
	} );
	const core = { info: mock.fn(), setFailed: mock.fn() };

	await run( {
		github,
		context,
		core,
		env: makeEnv(),
	} );

	assert.equal( core.setFailed.mock.calls.length, 0 );
	assert.equal( github.rest.issues.createComment.mock.calls.length, 0 );
} );
