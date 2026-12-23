'use strict';

const { maintainersFrom, maintainersLast } = require( './aggregate-props.js' );

const LINK_LABEL = 'Needs WP.org Link';
const MERGE_HEADING = "If you're merging code through a pull request on GitHub";
// The action is not pinned, so its own marker finds the comment when the wording above changes and an address would otherwise go unredacted.
const BOT_MARKER = '<!-- props-bot -->';
const ACCOUNTS =
	/^(The following contributors have not linked their GitHub and WordPress\.org accounts: )(.+?)\.[ \t]*$/m;
const UNLINKED_LINE = /^Unlinked contributors: (.+?)\.\n\n/m;
const SECTION = /## Unlinked Accounts\n\n[\s\S]*?(?=If you're merging code)/;
// Matches any address except the public `@git.wordpress.org` ones props-bot builds Co-authored-by lines from.
const PRIVATE_EMAIL =
	/[A-Za-z0-9._%+-]+@(?!git\.wordpress\.org\b)[A-Za-z0-9-]+(?:\.[A-Za-z0-9-]+)+/g;

// props-bot names the coding agent `Copilot`, which is a 404 as a login and a Bot as `Copilot[bot]`.
async function isPerson( github, core, handle ) {
	for ( const username of [ handle, `${ handle }[bot]` ] ) {
		try {
			const { data } = await github.rest.users.getByUsername( {
				username,
			} );
			return data.type === 'User';
		} catch ( error ) {
			// Losing real props costs more than a stray name.
			if ( error.status !== 404 ) {
				core.warning(
					`Could not resolve @${ handle } (${ error.message }). Leaving it in place.`
				);
				return true;
			}
		}
	}
	return false;
}

async function realPeople( github, core, list ) {
	const people = [];
	for ( const name of list
		.split( ',' )
		.map( ( n ) => n.trim().replace( /^@/, '' ) )
		.filter( Boolean ) ) {
		if (
			! name.includes( '[bot]' ) &&
			! name.includes( '@' ) &&
			( await isPerson( github, core, name ) )
		) {
			people.push( name );
		}
	}
	return people;
}

function cleanBody( body, people, maintainers = [] ) {
	body = body.replace( /(?:^Co-authored-by: .+$\n?)+/m, ( block ) => {
		const lines = block.trimEnd().split( '\n' );
		return (
			maintainersLast( lines, maintainers ).join( '\n' ) +
			( block.endsWith( '\n' ) ? '\n' : '' )
		);
	} );
	if ( people.length === 0 ) {
		body = body.replace( SECTION, '' ).replace( UNLINKED_LINE, '' );
	} else {
		body = body
			.replace(
				ACCOUNTS,
				( _, lead ) => `${ lead }@${ people.join( ', @' ) }.`
			)
			.replace(
				UNLINKED_LINE,
				() => `Unlinked contributors: ${ people.join( ', ' ) }.\n\n`
			);
	}
	return body.replace( PRIVATE_EMAIL, '[redacted]' );
}

async function run( { github, context, core, env = process.env } ) {
	const { owner, repo } = context.repo;
	const issue_number = context.issue.number;

	const { data: comments } = await github.rest.issues.listComments( {
		owner,
		repo,
		issue_number,
		per_page: 100,
	} );
	const comment = comments.findLast(
		( c ) =>
			c.user.login === 'github-actions[bot]' &&
			( c.body.startsWith( BOT_MARKER ) ||
				c.body.includes( MERGE_HEADING ) )
	);
	if ( ! comment ) {
		return;
	}

	const listed = comment.body.match( UNLINKED_LINE )?.[ 1 ] ?? '';
	const people = await realPeople( github, core, listed );
	const body = cleanBody(
		comment.body,
		people,
		maintainersFrom( env.PROPS_SORT_LAST )
	);

	if ( body !== comment.body ) {
		await github.rest.issues.updateComment( {
			owner,
			repo,
			comment_id: comment.id,
			body,
		} );
	}

	const { data: labels } = await github.rest.issues.listLabelsOnIssue( {
		owner,
		repo,
		issue_number,
	} );
	const hasLabel = labels.some( ( l ) => l.name === LINK_LABEL );

	if ( people.length > 0 && ! hasLabel ) {
		await github.rest.issues.addLabels( {
			owner,
			repo,
			issue_number,
			labels: [ LINK_LABEL ],
		} );
	} else if ( people.length === 0 && hasLabel ) {
		await github.rest.issues.removeLabel( {
			owner,
			repo,
			issue_number,
			name: LINK_LABEL,
		} );
	}
}

module.exports = run;
module.exports.cleanBody = cleanBody;
