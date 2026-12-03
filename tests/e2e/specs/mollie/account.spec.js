/**
 * The subscription actions on the MemberPress account page, after a first
 * payment at Mollie: update the payment method, pause, resume, change plan
 * and cancel.
 */
const { wpJson, getState, mailSubjects, documentStep } = require( '../../helpers/wp' );
const { test, expect, useMollie, snap, newEmail, signUp, payAtMollie } = require( '../../helpers/mollie' );

useMollie();

/**
 * A new member that paid the first payment at Mollie, logged in on the member page.
 *
 * @param {import('@playwright/test').Page}     memberPage Page of the member.
 * @param {import('@playwright/test').TestInfo} testInfo   Test info.
 * @return {Promise<Object>} IDs and URLs of the member.
 */
async function paidMember( memberPage, testInfo ) {
	const email = newEmail();

	await signUp( memberPage, { slug: 'plus-maand', gateway: 'e2e-live-dd-ideal', email } );

	await payAtMollie( memberPage, testInfo, 'paid' );

	await expect( memberPage ).toHaveURL( /\/thank-you\// );

	return wpJson( 'member-by-email', email );
}

/**
 * Open the subscriptions on the account page.
 *
 * @param {import('@playwright/test').Page} memberPage Page of the member.
 * @return {Promise<void>}
 */
async function openSubscriptions( memberPage ) {
	await memberPage.goto( '/account/?action=subscriptions' );
}

/**
 * Click an action of a membership in the actions menu on the account page.
 *
 * @param {import('@playwright/test').Page} memberPage Page of the member.
 * @param {string}                          membership Membership title.
 * @param {string}                          name       Action: Update, Pause, Resume, Change Plan or Cancel.
 * @return {Promise<void>}
 */
async function action( memberPage, membership, name ) {
	await memberPage.getByRole( 'button', { name: `Actions for ${ membership }` } ).click();

	await memberPage.locator( 'a.mepr-account-row-action:visible', { hasText: name } ).click();
}

test.describe( 'Account page after a payment at Mollie', () => {
	test( 'update leads to the mandate page of Pronamic Pay', async ( { memberPage }, testInfo ) => {
		const member = await paidMember( memberPage, testInfo );

		await openSubscriptions( memberPage );

		await snap( memberPage, testInfo, 'account subscriptions' );

		await action( memberPage, 'Plus (maand)', 'Update' );

		await snap( memberPage, testInfo, 'account update' );

		await memberPage.getByRole( 'link', { name: 'payment method update' } ).click();

		await expect( memberPage.locator( 'h1' ) ).toContainText( 'Change subscription payment method' );

		await snap( memberPage, testInfo, 'mandate page' );
	} );

	test( 'pause and resume on the account page', async ( { page, memberPage }, testInfo ) => {
		const member = await paidMember( memberPage, testInfo );

		// MemberPress asks for confirmation.
		memberPage.on( 'dialog', ( dialog ) => dialog.accept() );

		await test.step( 'The member pauses the subscription', async () => {
			await openSubscriptions( memberPage );

			await action( memberPage, 'Plus (maand)', 'Pause' );

			await memberPage.waitForLoadState( 'load' );

			await snap( memberPage, testInfo, 'paused' );

			await expect( memberPage.locator( 'body' ) ).toContainText( 'Your subscription was successfully paused.' );
		} );

		await test.step( 'The same request again, as from a second browser tab, shows an error', async () => {
			await memberPage.reload();

			await snap( memberPage, testInfo, 'paused again' );

			await expect( memberPage.locator( 'body' ) ).toContainText( 'This subscription has already been paused.' );
		} );

		let state = getState( member.user_id );

		await documentStep( page, testInfo, '1-paused', state );

		expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'suspended' );
		expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'On Hold' );
		expect( mailSubjects( state ) ).toContain( "** You've paused your subscription" );

		await test.step( 'The member resumes the subscription', async () => {
			await openSubscriptions( memberPage );

			await action( memberPage, 'Plus (maand)', 'Resume' );

			await memberPage.getByRole( 'button', { name: 'Yes', exact: true } ).click();

			await memberPage.waitForLoadState( 'load' );

			await snap( memberPage, testInfo, 'resumed' );

			await expect( memberPage.locator( 'body' ) ).toContainText( 'You successfully resumed your subscription.' );
		} );

		await test.step( 'The same request again shows an error', async () => {
			await memberPage.reload();

			await snap( memberPage, testInfo, 'resumed again' );

			await expect( memberPage.locator( 'body' ) ).toContainText( 'This subscription has already been resumed.' );
		} );

		state = getState( member.user_id );

		await documentStep( page, testInfo, '2-resumed', state );

		expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'active' );
		expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Active' );
		expect( state.active_memberships ).toContain( 'Plus (maand)' );
		expect( mailSubjects( state ) ).toContain( '** Your subscription has resumed' );
	} );

	test( 'change plan to Premium with a payment at Mollie', async ( { page, memberPage }, testInfo ) => {
		const member = await paidMember( memberPage, testInfo );

		await test.step( 'The member changes the plan and pays at Mollie', async () => {
			await openSubscriptions( memberPage );

			await action( memberPage, 'Plus (maand)', 'Change Plan' );

			await snap( memberPage, testInfo, 'change plan popup' );

			const popup = memberPage.locator( `#mepr-upgrade-sub-${ member.memberpress_subscription_id }` );

			await popup.locator( 'select' ).selectOption( { label: /Premium/ } ).catch( async () => {
				const option = await popup.locator( 'option', { hasText: 'Premium' } ).getAttribute( 'value' );

				await popup.locator( 'select' ).selectOption( option );
			} );

			await popup.getByRole( 'button' ).filter( { hasText: /Select Plan|Change/i } ).first().click();

			await expect( memberPage ).toHaveURL( /\/register\/premium-maand\// );

			await signUp( memberPage, { slug: 'premium-maand', gateway: 'e2e-live-dd-ideal' } );

			await payAtMollie( memberPage, testInfo, 'paid' );

			await expect( memberPage ).toHaveURL( /\/thank-you\// );
		} );

		const state = getState( member.user_id );

		await documentStep( page, testInfo, '1-upgraded', state );

		expect( state.active_memberships ).toEqual( [ 'Premium (maand)' ] );

		const plus = state.memberpress_subscriptions.find( ( item ) => 'Plus (maand)' === item.membership );
		const premium = state.memberpress_subscriptions.find( ( item ) => 'Premium (maand)' === item.membership );

		expect( plus.status ).toBe( 'cancelled' );
		expect( premium.status ).toBe( 'active' );
		expect( state.pronamic_subscriptions.find( ( item ) => item.memberpress_subscription_id === Number( plus.id ) ).status ).toBe( 'Cancelled' );
		expect( state.pronamic_subscriptions.find( ( item ) => item.memberpress_subscription_id === Number( premium.id ) ).status ).toBe( 'Active' );
	} );

	test( 'cancel on the account page keeps the paid period', async ( { page, memberPage }, testInfo ) => {
		const member = await paidMember( memberPage, testInfo );

		await test.step( 'The member cancels the subscription', async () => {
			await openSubscriptions( memberPage );

			await action( memberPage, 'Plus (maand)', 'Cancel' );

			await snap( memberPage, testInfo, 'cancel popup' );

			await memberPage.locator( `#mepr-cancel-sub-${ member.memberpress_subscription_id }` ).getByRole( 'button', { name: /Yes/i } ).click();

			await memberPage.waitForLoadState( 'load' );

			await snap( memberPage, testInfo, 'cancelled' );

			await expect( memberPage.locator( 'body' ) ).toContainText( 'Your subscription was successfully cancelled.' );
		} );

		await test.step( 'The same request again shows an error', async () => {
			await memberPage.reload();

			await snap( memberPage, testInfo, 'cancelled again' );

			await expect( memberPage.locator( 'body' ) ).toContainText( 'This subscription has already been cancelled.' );
		} );

		const state = getState( member.user_id );

		await documentStep( page, testInfo, '1-cancelled', state );

		expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'cancelled' );
		expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Cancelled' );

		// The member keeps the membership until the end of the paid period.
		expect( state.active_memberships ).toContain( 'Plus (maand)' );
	} );
} );
