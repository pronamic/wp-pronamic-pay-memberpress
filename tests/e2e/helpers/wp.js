/**
 * Helpers for the end-to-end tests.
 *
 * The steps of a scenario run through the `wp pronamic-pay-memberpress-e2e`
 * commands of the helper plugin in `wp-env`, the browser is used to look at
 * the result in the WordPress admin.
 */
const fs = require( 'fs' );
const path = require( 'path' );
const { execFileSync } = require( 'child_process' );

const root = path.join( __dirname, '../../..' );

const screenshots = path.join( __dirname, '../artifacts/screenshots' );

/**
 * Run a command of the helper plugin.
 *
 * @param {...string} args Subcommand and arguments.
 * @return {string} Output.
 */
function wp( ...args ) {
	return execFileSync(
		'npx',
		[
			'wp-env',
			'run',
			'cli',
			'wp',
			'pronamic-pay-memberpress-e2e',
			...args.map( String ),
		],
		{ cwd: root, encoding: 'utf8', stdio: [ 'ignore', 'pipe', 'pipe' ] }
	);
}

/**
 * Run a command of the helper plugin that prints JSON.
 *
 * @param {...string} args Subcommand and arguments.
 * @return {Object} Decoded output.
 */
function wpJson( ...args ) {
	const output = wp( ...args );

	const start = output.indexOf( '{' );
	const end = output.lastIndexOf( '}' );

	if ( -1 === start || -1 === end ) {
		throw new Error( `No JSON in the output of ${ args[ 0 ] }: ${ output }` );
	}

	return JSON.parse( output.slice( start, end + 1 ) );
}

/**
 * Add a member with a monthly membership that is due for renewal.
 *
 * @param {Object} options           Options.
 * @param {string} [options.gateway] Payment method key: generic, ideal or dd-ideal.
 * @param {string} [options.product] Membership key.
 * @param {string} [options.extras]  Comma separated extras: old-sub, old-sub-due, fallback.
 * @param {number} [options.limitCycles]  Number of payments after which the subscription ends.
 * @param {string} [options.firstPayment] Mollie status of the first payment: paid, failed, expired or canceled.
 * @return {Object} IDs.
 */
function addMember( { gateway = 'generic', product = 'plus-month', extras = '', limitCycles = 0, firstPayment = 'paid' } = {} ) {
	const args = [ 'member', `--gateway=${ gateway }`, `--product=${ product }`, `--limit-cycles=${ limitCycles }`, `--first-payment=${ firstPayment }` ];

	if ( extras ) {
		args.push( `--with=${ extras }` );
	}

	return wpJson( ...args );
}

/**
 * State of a member.
 *
 * @param {number} userId User ID.
 * @return {Object} State.
 */
function getState( userId ) {
	return wpJson( 'state', userId );
}

/**
 * Subjects of the emails to a member.
 *
 * @param {Object} state State.
 * @return {string[]} Subjects.
 */
function mailSubjects( state ) {
	return state.mails.map( ( mail ) => mail.subject );
}

/**
 * Names of the MemberPress events of a member after an earlier state.
 *
 * @param {Object} state  State.
 * @param {Object} before Earlier state.
 * @return {string[]} Event names.
 */
function eventsSince( state, before ) {
	const lastId = Math.max(
		0,
		...before.memberpress_events.map( ( event ) => Number( event.id ) )
	);

	return state.memberpress_events
		.filter( ( event ) => Number( event.id ) > lastId )
		.map( ( event ) => event.event );
}

/**
 * Describe what changed for a member between two states.
 *
 * Changes that take a paid membership away are marked with `WARNING`, so the
 * timeline of a test shows at which step it goes wrong.
 *
 * @param {Object|null} before Earlier state, null for the first step.
 * @param {Object}      after  State.
 * @return {string[]} Lines.
 */
function describeChanges( before, after ) {
	const lines = [];

	const previous = before ?? {
		active_memberships: [],
		memberpress_subscriptions: [],
		memberpress_transactions: [],
		memberpress_events: [],
		pronamic_subscriptions: [],
		pronamic_payments: [],
		mails: [],
	};

	const find = ( list, id ) =>
		list.find( ( item ) => String( item.id ) === String( id ) );

	const now = Date.now();

	const expired = ( date ) =>
		'0000-00-00 00:00:00' !== date &&
		new Date( date.replace( ' ', 'T' ) + 'Z' ).getTime() < now;

	const active = after.active_memberships.join( ', ' ) || 'none';

	if ( active !== ( previous.active_memberships.join( ', ' ) || 'none' ) || ! before ) {
		lines.push( `Active memberships: ${ active }` );
	}

	for ( const item of after.memberpress_subscriptions ) {
		const old = find( previous.memberpress_subscriptions, item.id );
		const label = `MemberPress subscription ${ item.id } (${ item.membership }, ${ item.gateway })`;

		if ( ! old ) {
			lines.push( `${ label }: ${ item.status }` );
		} else if ( old.status !== item.status ) {
			lines.push(
				`${ 'cancelled' === item.status ? 'WARNING ' : '' }${ label }: ${ old.status } -> ${ item.status }`
			);
		}
	}

	for ( const item of after.memberpress_transactions ) {
		const old = find( previous.memberpress_transactions, item.id );
		const label = `MemberPress transaction ${ item.id } (${ item.membership }, ${ item.txn_type })`;

		if ( ! old ) {
			lines.push( `${ label }: ${ item.status }, expires ${ item.expires_at }` );

			continue;
		}

		if ( old.status !== item.status ) {
			lines.push( `${ label }: ${ old.status } -> ${ item.status }` );
		}

		if ( old.expires_at !== item.expires_at ) {
			lines.push(
				`${ expired( item.expires_at ) ? 'WARNING ' : '' }${ label }: expires ${ old.expires_at } -> ${ item.expires_at }`
			);
		}
	}

	for ( const item of after.pronamic_subscriptions ) {
		const old = find( previous.pronamic_subscriptions, item.id );
		const label = `Pronamic subscription ${ item.id }`;

		if ( ! old ) {
			lines.push( `${ label }: ${ item.status }, next payment ${ item.next_payment_date }` );
		} else if ( old.status !== item.status ) {
			lines.push(
				`${ 'Cancelled' === item.status ? 'WARNING ' : '' }${ label }: ${ old.status } -> ${ item.status }`
			);
		}

		for ( const note of item.notes.slice( old ? old.notes.length : item.notes.length ) ) {
			lines.push( `${ label } note: ${ note }` );
		}
	}

	for ( const item of after.pronamic_payments ) {
		const old = find( previous.pronamic_payments, item.id );
		const label = `Pronamic payment ${ item.id } (${ item.payment_method })`;

		if ( ! old ) {
			lines.push( `${ label }: ${ item.status }` );
		} else if ( old.status !== item.status ) {
			lines.push( `${ label }: ${ old.status } -> ${ item.status }` );
		}
	}

	if ( before ) {
		const events = eventsSince( after, before );

		if ( events.length > 0 ) {
			lines.push( `MemberPress events: ${ events.join( ', ' ) }` );
		}

		for ( const mail of after.mails.slice( before.mails.length ) ) {
			lines.push(
				`${ mail.subject.includes( 'Stopped' ) ? 'WARNING ' : '' }Email to the member: ${ mail.subject }`
			);
		}
	}

	if ( 0 === lines.length ) {
		lines.push( 'No changes.' );
	}

	return lines;
}

// Per test: the previous state and the timeline so far.
const timelines = new WeakMap();

/**
 * Screenshots of the admin screens that show a member, as documentation of a step.
 *
 * Also adds the changes since the previous step to `timeline.md`.
 *
 * @param {import('@playwright/test').Page}     page     Page.
 * @param {import('@playwright/test').TestInfo} testInfo Test info.
 * @param {string}                              step     Step name, for the file names.
 * @param {Object}                              state    State of the member.
 * @return {Promise<void>}
 */
async function documentStep( page, testInfo, step, state ) {
	const directory = path.join(
		screenshots,
		testInfo.titlePath
			.slice( 1 )
			.join( ' ' )
			.toLowerCase()
			.replace( /[^a-z0-9]+/g, '-' )
			.replace( /^-|-$/g, '' )
	);

	fs.mkdirSync( directory, { recursive: true } );

	const login = state.user_email.replace( /@.*/, '' );

	const screens = {
		'memberpress-subscriptions': `/wp-admin/admin.php?page=memberpress-subscriptions&member=${ login }`,
		'memberpress-transactions': `/wp-admin/admin.php?page=memberpress-trans&member=${ login }`,
	};

	for ( const subscription of state.pronamic_subscriptions ) {
		screens[ `pronamic-subscription-${ subscription.id }` ] =
			`/wp-admin/post.php?post=${ subscription.id }&action=edit`;
	}

	for ( const [ name, url ] of Object.entries( screens ) ) {
		await page.goto( url );

		// The plugin tour pointer covers the content.
		await page.addStyleTag( { content: '.wp-pointer { display: none !important; }' } );

		const file = path.join( directory, `${ step }-${ name }.png` );

		await page.screenshot( { path: file, fullPage: true } );

		await testInfo.attach( `${ step } ${ name }`, {
			path: file,
			contentType: 'image/png',
		} );
	}

	// Timeline: what changed in this step.
	const timeline = timelines.get( testInfo ) ?? { state: null, text: `# ${ testInfo.titlePath.slice( 1 ).join( ' › ' ) }\n` };

	const changes = describeChanges( timeline.state, state );

	timeline.text += `\n## ${ step }\n\n${ changes.map( ( line ) => `- ${ line }` ).join( '\n' ) }\n`;
	timeline.state = state;

	timelines.set( testInfo, timeline );

	fs.writeFileSync( path.join( directory, 'timeline.md' ), timeline.text );

	await testInfo.attach( `${ step } changes`, {
		body: changes.join( '\n' ),
		contentType: 'text/plain',
	} );

	await testInfo.attach( `${ step } state`, {
		body: JSON.stringify( state, null, 2 ),
		contentType: 'application/json',
	} );
}

module.exports = {
	wp,
	wpJson,
	addMember,
	getState,
	mailSubjects,
	eventsSince,
	documentStep,
};
