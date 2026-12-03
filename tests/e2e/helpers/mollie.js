/**
 * Helpers for the end-to-end tests against the test mode of Mollie.
 *
 * A member checks out in the browser on the MemberPress registration page,
 * is redirected to Mollie and chooses the status of the test payment on the
 * test mode page of Mollie. Requires a Mollie test API key in
 * `MOLLIE_API_KEY`, the tests are skipped without it.
 */
const { test: base, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const { wp, wpJson } = require( './wp' );

const apiKey = process.env.MOLLIE_API_KEY ?? '';

/**
 * The test fixtures with a `memberPage`: a browser page without the login
 * of the admin, for the member. The `page` of the admin is used for the
 * screenshots of the admin screens.
 */
const test = base.extend( {
	memberPage: async ( { browser }, use, testInfo ) => {
		const context = await browser.newContext( {
			storageState: { cookies: [], origins: [] },
			viewport: { width: 1280, height: 900 },
			recordVideo: { dir: testInfo.outputPath( 'member-video' ) },
		} );

		const page = await context.newPage();

		await use( page );

		const video = page.video();

		await context.close();

		if ( video ) {
			await testInfo.attach( 'member video', {
				path: await video.path(),
				contentType: 'video/webm',
			} );
		}
	},
} );

/**
 * Skip the tests in a file without a Mollie test API key, and seed the
 * payment methods with that key before the tests.
 *
 * @return {void}
 */
function useMollie() {
	test.skip( ! apiKey.startsWith( 'test_' ), 'Set MOLLIE_API_KEY to a Mollie test API key.' );

	test.beforeAll( () => {
		wp( 'seed-mollie', `--api-key=${ apiKey }` );
	} );
}

/**
 * Screenshot of the member page, attached to the test.
 *
 * @param {import('@playwright/test').Page}     page     Page.
 * @param {import('@playwright/test').TestInfo} testInfo Test info.
 * @param {string}                              name     Name.
 * @return {Promise<void>}
 */
async function snap( page, testInfo, name ) {
	await testInfo.attach( name, {
		body: await page.screenshot( { fullPage: true } ),
		contentType: 'image/png',
	} );
}

/**
 * A unique email address for a member that signs up in the browser.
 *
 * @return {string} Email address.
 */
function newEmail() {
	return `e2e-mollie-${ Date.now() }-${ Math.floor( Math.random() * 1000 ) }@example.com`;
}

/**
 * Fill in the MemberPress registration form and sign up.
 *
 * The account fields are only filled in when the form shows them, a member
 * that is logged in only chooses the payment method.
 *
 * @param {import('@playwright/test').Page} page              Page.
 * @param {Object}                          options           Options.
 * @param {string}                          options.slug      Slug of the membership.
 * @param {string}                          options.gateway   ID of the MemberPress payment method.
 * @param {string}                          [options.email]   Email address of a new member.
 * @return {Promise<void>}
 */
async function signUp( page, { slug, gateway, email } ) {
	await page.goto( `/register/${ slug }/` );

	const form = page.locator( 'form.mepr-signup-form' );

	const fill = async ( name, value ) => {
		const field = form.locator( `[name="${ name }"]` );

		if ( ( await field.count() ) && ( await field.isVisible() ) ) {
			await field.fill( value );
		}
	};

	await fill( 'user_first_name', 'Mollie' );
	await fill( 'user_last_name', 'Test' );
	await fill( 'mepr-address-one', 'Burgemeester Wuiteweg 39b' );
	await fill( 'mepr-address-city', 'Drachten' );

	const country = form.locator( '[name="mepr-address-country"]' );

	if ( ( await country.count() ) && ( await country.isVisible() ) ) {
		await country.selectOption( 'NL' );
	}

	await fill( 'mepr-address-state', 'Friesland' );
	await fill( 'mepr-address-zip', '9203 KA' );

	if ( email ) {
		await fill( 'user_login', email.replace( /@.*/, '' ) );
		await fill( 'user_email', email );
		await fill( 'mepr_user_password', 'Password-e2e-1!' );
		await fill( 'mepr_user_password_confirm', 'Password-e2e-1!' );
	}

	// The radio button is hidden behind the payment method card.
	await form.locator( `label:has([name="mepr_payment_method"][value="${ gateway }"])` ).click();

	await expect( form.locator( `[name="mepr_payment_method"][value="${ gateway }"]` ) ).toBeChecked();

	await form.locator( '[type="submit"]' ).click();
}

/**
 * Wait until the browser leaves the site for Mollie.
 *
 * @param {import('@playwright/test').Page} page Page.
 * @return {Promise<void>}
 */
async function expectMollie( page ) {
	await page.waitForURL( /^https:\/\/www\.mollie\.com\/checkout\//, { timeout: 30000 } );
}

/**
 * Complete the checkout at Mollie with a test mode status, and wait for
 * the return to the site.
 *
 * Handles the pages of Mollie in the order they appear: the payment method
 * (generic gateway), the bank (iDEAL), the card form (credit card) and the
 * test mode page with the status of the payment.
 *
 * @param {import('@playwright/test').Page}     page     Page.
 * @param {import('@playwright/test').TestInfo} testInfo Test info.
 * @param {string}                              status   Status: paid, failed, canceled, expired or open.
 * @param {Object}                              [options]        Options.
 * @param {string}                              [options.method] Payment method on the method page: ideal or creditcard.
 * @return {Promise<void>}
 */
async function payAtMollie( page, testInfo, status, { method = 'ideal' } = {} ) {
	await expectMollie( page );

	for ( let step = 0; step < 6; step++ ) {
		await page.waitForLoadState( 'load' );

		const url = new URL( page.url() );

		if ( 'www.mollie.com' !== url.host ) {
			break;
		}

		await snap( page, testInfo, `mollie ${ url.pathname.split( '/' )[ 2 ] }` );

		const before = page.url();

		if ( url.pathname.startsWith( '/checkout/select-method/' ) ) {
			await page.getByRole( 'button', { name: 'creditcard' === method ? 'Card' : /iDEAL/ } ).click();
		} else if ( url.pathname.startsWith( '/checkout/select-issuer/' ) ) {
			await page.getByRole( 'button', { name: /^ING\b/ } ).click();
		} else if ( url.pathname.startsWith( '/checkout/credit-card/' ) ) {
			const card = page.frameLocator( 'iframe[title="Pay with card"]' );

			// Test card of Mollie.
			await card.locator( '#cardNumber' ).fill( '4543474002249996' );
			await card.locator( '#cardExpiryDate' ).fill( '12/30' );
			await card.locator( '#cardCvv' ).fill( '123' );
			await card.locator( '#cardHolder' ).fill( 'Mollie Test' );
			await card.getByRole( 'button', { name: 'Pay with card' } ).click();
		} else if ( url.pathname.startsWith( '/checkout/test-mode' ) ) {
			await page.locator( `input[name="final_state"][value="${ status }"]` ).check();
			await page.getByRole( 'button', { name: /Continue/ } ).click();
		} else {
			throw new Error( `Unknown Mollie page: ${ page.url() }` );
		}

		await page.waitForURL( ( next ) => next.href !== before, { timeout: 30000 } );
	}

	await page.waitForURL( /^http:\/\/localhost:8888\//, { timeout: 30000 } );

	await page.waitForLoadState( 'load' );

	await snap( page, testInfo, `return ${ status }` );
}

/**
 * Set the status of a payment that the member does not pay in the browser,
 * such as a direct debit, on the test mode page of Mollie, and update the
 * payment as the webhook does.
 *
 * @param {import('@playwright/test').Page}     page      Page.
 * @param {import('@playwright/test').TestInfo} testInfo  Test info.
 * @param {number}                              paymentId Pronamic payment ID.
 * @param {string}                              status    Status: paid or failed.
 * @return {Promise<Object>} Result of the `check` command.
 */
async function setMollieStatus( page, testInfo, paymentId, status ) {
	const before = wpJson( 'check', paymentId );

	// Mollie charges a credit card right away, the payment is final already.
	if ( before.mollie_payment_status === status ) {
		return before;
	}

	expect( before.mollie_change_state_url ).toBeTruthy();

	await page.goto( before.mollie_change_state_url );

	await snap( page, testInfo, `mollie test mode ${ status }` );

	await page.locator( `input[name="final_state"][value="${ status }"]` ).check();
	await page.getByRole( 'button', { name: /Continue/ } ).click();
	await page.waitForLoadState( 'load' );

	// Mollie needs a moment to process the new status.
	let result = before;

	for ( let attempt = 0; attempt < 10 && result.mollie_payment_status !== status; attempt++ ) {
		await page.waitForTimeout( 2000 );

		result = wpJson( 'check', paymentId );
	}

	expect( result.mollie_payment_status ).toBe( status );

	return result;
}

module.exports = {
	test,
	expect,
	useMollie,
	snap,
	newEmail,
	signUp,
	expectMollie,
	payAtMollie,
	setMollieStatus,
};
