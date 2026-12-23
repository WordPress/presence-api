'use strict';

const { test, mock } = require( 'node:test' );
const assert = require( 'node:assert/strict' );

const run = require( './clean-props-comment.js' );
const { cleanBody } = run;

const context = {
	repo: { owner: 'WordPress', repo: 'presence-api' },
	issue: { number: 10 },
};

// Reproduces what commentProps() in WordPress/props-bot-action posts for the default `git` format.
function propsBotBody( { coAuthors = [], unlinked = [] } = {} ) {
	let body =
		'<!-- props-bot -->\n' +
		'The following accounts have interacted with this PR and/or linked issues. I will continue to update these lists as activity occurs.\n\n';

	if ( unlinked.length > 0 ) {
		body +=
			'## Unlinked Accounts\n\n' +
			'The following contributors have not linked their GitHub and WordPress.org accounts: @' +
			unlinked.join( ', @' ) +
			'.\n\n' +
			'Contributors, please [read how to link your accounts](https://make.wordpress.org/core/2020/03/19/associating-github-accounts-with-wordpress-org-profiles/) to ensure your work is properly credited in WordPress releases.\n\n';
	}

	body +=
		"If you're merging code through a pull request on GitHub, copy and paste the following into the bottom of the merge commit message.\n\n" +
		'```\n';
	if ( unlinked.length > 0 ) {
		body += 'Unlinked contributors: ' + unlinked.join( ', ' ) + '.\n\n';
	}

	return (
		body +
		coAuthors.join( '\n' ) +
		'\n```\n\n' +
		"**To understand the WordPress project's expectations around crediting contributors, please [review the Contributor Attribution page in the Core Handbook](https://make.wordpress.org/core/handbook/best-practices/contributor-attribution-props/).**\n"
	);
}

const ALICE = 'Co-authored-by: alice-gh <alice@git.wordpress.org>';
const BOB = 'Co-authored-by: bob <bob@git.wordpress.org>';
const MAINTAINER = 'Co-authored-by: lead-gh <lead@git.wordpress.org>';

function buildGithub( { body, labels = [], users = {} } ) {
	return {
		rest: {
			users: {
				getByUsername: async ( { username } ) => {
					if ( ! users[ username ] ) {
						throw Object.assign( new Error( 'Not Found' ), {
							status: 404,
						} );
					}
					return { data: { type: users[ username ] } };
				},
			},
			issues: {
				listComments: async () => ( {
					data: [
						{ id: 7, user: { login: 'github-actions[bot]' }, body },
					],
				} ),
				updateComment: mock.fn( async () => {} ),
				listLabelsOnIssue: async () => ( {
					data: labels.map( ( name ) => ( { name } ) ),
				} ),
				addLabels: mock.fn( async () => {} ),
				removeLabel: mock.fn( async () => {} ),
			},
		},
	};
}

const core = { warning: () => {} };

test( 'cleanBody: keeps the git.wordpress.org address on every Co-authored-by line', () => {
	const body = propsBotBody( { coAuthors: [ ALICE, BOB ] } );
	assert.equal( cleanBody( body, [] ), body );
} );

test( 'cleanBody: redacts any other address, inside a Co-authored-by line or not', () => {
	const body = propsBotBody( {
		coAuthors: [ ALICE, 'Co-authored-by: Carol <carol@example.com>' ],
		unlinked: [ 'dave', 'erin@example.org' ],
	} );
	const cleaned = cleanBody( body, [ 'dave' ] );
	assert.ok( cleaned.includes( ALICE ) );
	assert.ok( cleaned.includes( 'Co-authored-by: Carol <[redacted]>' ) );
	assert.ok( ! cleaned.includes( 'example.com' ) );
	assert.ok( ! cleaned.includes( 'example.org' ) );
} );

test( 'cleanBody: drops the unlinked section and line when nobody real is left', () => {
	const cleaned = cleanBody(
		propsBotBody( { coAuthors: [ ALICE ], unlinked: [ 'Copilot' ] } ),
		[]
	);
	assert.ok( ! cleaned.includes( 'Unlinked' ) );
	assert.ok( ! cleaned.includes( 'Copilot' ) );
	assert.ok( cleaned.includes( '```\n' + ALICE + '\n```' ) );
} );

test( 'cleanBody: lists only the real people as unlinked', () => {
	const cleaned = cleanBody(
		propsBotBody( {
			coAuthors: [ ALICE ],
			unlinked: [ 'dave', 'Copilot' ],
		} ),
		[ 'dave' ]
	);
	assert.ok( cleaned.includes( 'WordPress.org accounts: @dave.\n' ) );
	assert.ok( cleaned.includes( 'Unlinked contributors: dave.\n\n' ) );
	assert.ok( ! cleaned.includes( 'Copilot' ) );
} );

test( 'cleanBody: moves the maintainers to the end of the Co-authored-by lines', () => {
	const cleaned = cleanBody(
		propsBotBody( { coAuthors: [ MAINTAINER, ALICE, BOB ] } ),
		[],
		[ 'lead' ]
	);
	assert.ok(
		cleaned.includes( [ ALICE, BOB, MAINTAINER ].join( '\n' ) + '\n```' )
	);
} );

test( 'run: rewrites the comment and adds the link label when a person is unlinked', async () => {
	const github = buildGithub( {
		body: propsBotBody( {
			coAuthors: [ ALICE ],
			unlinked: [ 'dave', 'Copilot', 'dependabot[bot]' ],
		} ),
		users: { dave: 'User', 'Copilot[bot]': 'Bot' },
	} );

	await run( { github, context, core, env: {} } );

	const { comment_id, body } =
		github.rest.issues.updateComment.mock.calls[ 0 ].arguments[ 0 ];
	assert.equal( comment_id, 7 );
	assert.ok( body.includes( 'Unlinked contributors: dave.' ) );
	assert.deepEqual(
		github.rest.issues.addLabels.mock.calls[ 0 ].arguments[ 0 ].labels,
		[ 'Needs WP.org Link' ]
	);
} );

test( 'run: removes the link label once only bots are unlinked', async () => {
	const github = buildGithub( {
		body: propsBotBody( { coAuthors: [ ALICE ], unlinked: [ 'Copilot' ] } ),
		labels: [ 'Needs WP.org Link' ],
		users: { 'Copilot[bot]': 'Bot' },
	} );

	await run( { github, context, core, env: {} } );

	assert.equal( github.rest.issues.removeLabel.mock.calls.length, 1 );
	assert.equal( github.rest.issues.addLabels.mock.calls.length, 0 );
} );

test( 'run: leaves a clean comment untouched', async () => {
	const github = buildGithub( {
		body: propsBotBody( { coAuthors: [ ALICE, BOB ] } ),
	} );

	await run( { github, context, core, env: { PROPS_SORT_LAST: 'lead' } } );

	assert.equal( github.rest.issues.updateComment.mock.calls.length, 0 );
	assert.equal( github.rest.issues.addLabels.mock.calls.length, 0 );
} );

test( 'run: redacts an address when the action rewords its comment', async () => {
	const github = buildGithub( {
		body: '<!-- props-bot -->\nPaste this into the merge commit:\n\nCo-authored-by: Carol <carol@example.com>\n',
	} );

	await run( { github, context, core, env: {} } );

	const { body } =
		github.rest.issues.updateComment.mock.calls[ 0 ].arguments[ 0 ];
	assert.ok( body.includes( 'Co-authored-by: Carol <[redacted]>' ) );
} );
