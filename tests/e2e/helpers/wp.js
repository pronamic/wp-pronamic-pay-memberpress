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
 * @param {string} [options.extras]  Comma separated extras: old-sub, fallback, linked-tag.
 * @return {Object} IDs.
 */
function addMember( { gateway = 'generic', product = 'plus-month', extras = '' } = {} ) {
	const args = [ 'member', `--gateway=${ gateway }`, `--product=${ product }` ];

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
 * Screenshots of the admin screens that show a member, as documentation of a step.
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
