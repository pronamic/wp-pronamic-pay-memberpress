/**
 * Renewals at Mollie: a direct debit on the mandate of the first payment and
 * a payment by the member on the renewal page of Pronamic Pay.
 */
const { wp, wpJson, getState, mailSubjects, documentStep } = require( '../../helpers/wp' );
const { test, expect, useMollie, newEmail, signUp, payAtMollie, setMollieStatus } = require( '../../helpers/mollie' );

useMollie();

/**
 * A new member that paid the first payment at Mollie.
 *
 * @param {import('@playwright/test').Page}     memberPage Page of the member.
 * @param {import('@playwright/test').TestInfo} testInfo   Test info.
 * @param {string}                              gateway    ID of the MemberPress payment method.
 * @return {Promise<Object>} IDs and URLs of the member.
 */
async function paidMember( memberPage, testInfo, gateway ) {
	const email = newEmail();

	await test.step( 'A new member pays the first payment at Mollie', async () => {
		await signUp( memberPage, { slug: 'plus-maand', gateway, email } );

		await payAtMollie( memberPage, testInfo, 'paid' );

		await expect( memberPage ).toHaveURL( /\/thank-you\// );
	} );

	return wpJson( 'member-by-email', email );
}

/**
 * The renewal transaction of a member in a state.
 *
 * @param {Object} state         State.
 * @param {number} transactionId MemberPress transaction ID.
 * @return {Object} Transaction.
 */
function transaction( state, transactionId ) {
	return state.memberpress_transactions.find( ( item ) => Number( item.id ) === transactionId );
}

for ( const gateway of [ 'e2e-live-dd-ideal', 'e2e-live-creditcard' ] ) {
	test.describe( `Renewal at Mollie, payment method ${ gateway }`, () => {
		test( 'the recurring payment on the mandate is paid and extends the membership', async ( { page, memberPage }, testInfo ) => {
			const member = await paidMember( memberPage, testInfo, gateway );

			wp( 'due', member.memberpress_subscription_id );

			const renewal = wpJson( 'renew', member.memberpress_subscription_id );

			expect( renewal.mollie_payment_id ).toMatch( /^tr_/ );
			expect( renewal.mollie_payment_id ).not.toMatch( /^tr_e2e/ );

			let state = getState( member.user_id );

			await documentStep( page, testInfo, '1-started', state );

			// The membership stays active while the payment is pending.
			expect( state.active_memberships ).toContain( 'Plus (maand)' );

			await test.step( 'Mollie reports the recurring payment as paid', async () => {
				const result = await setMollieStatus( memberPage, testInfo, renewal.pronamic_payment_id, 'paid' );

				expect( result.pronamic_payment_status ).toBe( 'Success' );
			} );

			state = getState( member.user_id );

			await documentStep( page, testInfo, '2-paid', state );

			const renewed = transaction( state, renewal.memberpress_transaction_id );

			expect( renewed.status ).toBe( 'complete' );
			expect( renewed.expires_at > new Date( Date.now() + 25 * 86400000 ).toISOString().slice( 0, 10 ) ).toBe( true );
			expect( state.active_memberships ).toContain( 'Plus (maand)' );
			expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'active' );
			expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Active' );
		} );
	} );
}

test.describe( 'Renewal at Mollie that fails', () => {
	test( 'a failed direct debit fails the transaction and emails the member', async ( { page, memberPage }, testInfo ) => {
		const member = await paidMember( memberPage, testInfo, 'e2e-live-dd-ideal' );

		wp( 'due', member.memberpress_subscription_id );

		const renewal = wpJson( 'renew', member.memberpress_subscription_id );

		await test.step( 'Mollie reports the direct debit as failed', async () => {
			const result = await setMollieStatus( memberPage, testInfo, renewal.pronamic_payment_id, 'failed' );

			expect( result.pronamic_payment_status ).toBe( 'Failure' );
		} );

		const state = getState( member.user_id );

		await documentStep( page, testInfo, '1-failed', state );

		expect( transaction( state, renewal.memberpress_transaction_id ).status ).toBe( 'failed' );
		expect( mailSubjects( state ) ).toContain( '** Your Transaction Failed' );
	} );
} );

test.describe( 'Renewal on the renewal page of Pronamic Pay', () => {
	test( 'the member pays the renewal at Mollie and the membership is extended', async ( { page, memberPage }, testInfo ) => {
		const member = await paidMember( memberPage, testInfo, 'e2e-live-ideal' );

		wp( 'due', member.memberpress_subscription_id );

		const before = getState( member.user_id );

		await documentStep( page, testInfo, '1-due', before );

		await test.step( 'The member opens the renewal page and pays', async () => {
			await memberPage.goto( member.renewal_url );

			await expect( memberPage.locator( 'h1' ) ).toHaveText( 'Subscription Renewal' );

			await testInfo.attach( 'renewal page', { body: await memberPage.screenshot( { fullPage: true } ), contentType: 'image/png' } );

			await memberPage.locator( '#pronamic_ideal_form [type="submit"]' ).click();

			await payAtMollie( memberPage, testInfo, 'paid' );
		} );

		const state = getState( member.user_id );

		await documentStep( page, testInfo, '2-paid', state );

		const renewals = state.memberpress_transactions.filter( ( item ) => ! before.memberpress_transactions.some( ( old ) => old.id === item.id ) );

		expect( renewals ).toHaveLength( 1 );
		expect( renewals[ 0 ].status ).toBe( 'complete' );
		expect( renewals[ 0 ].expires_at > new Date( Date.now() + 25 * 86400000 ).toISOString().slice( 0, 10 ) ).toBe( true );
		expect( state.pronamic_payments.filter( ( item ) => 'Success' === item.status ) ).toHaveLength( 2 );
	} );
} );
