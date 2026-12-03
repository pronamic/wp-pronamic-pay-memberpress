/**
 * Checkout in the browser with a redirect to the test mode of Mollie.
 */
const { getState, mailSubjects, documentStep, wpJson } = require( '../../helpers/wp' );
const { test, expect, useMollie, newEmail, signUp, payAtMollie } = require( '../../helpers/mollie' );

useMollie();

const gateways = [
	{ key: 'live-generic', id: 'e2e-live-generic', method: 'ideal' },
	{ key: 'live-ideal', id: 'e2e-live-ideal', method: 'ideal' },
	{ key: 'live-dd-ideal', id: 'e2e-live-dd-ideal', method: 'ideal', mandate: true },
	{ key: 'live-creditcard', id: 'e2e-live-creditcard', method: 'creditcard', mandate: true },
];

for ( const gateway of gateways ) {
	test.describe( `Checkout at Mollie, payment method ${ gateway.key }`, () => {
		test( 'a new member pays a monthly membership at Mollie and gets the membership', async ( { page, memberPage }, testInfo ) => {
			const email = newEmail();

			await test.step( 'The visitor signs up and is redirected to Mollie', async () => {
				await signUp( memberPage, { slug: 'plus-maand', gateway: gateway.id, email } );
			} );

			await test.step( 'The visitor pays at Mollie and returns to the thank-you page', async () => {
				await payAtMollie( memberPage, testInfo, 'paid', { method: gateway.method } );

				await expect( memberPage ).toHaveURL( /\/thank-you\/.*subscr_id=/ );
				await expect( memberPage.locator( 'body' ) ).toContainText( 'Payment Successful' );
			} );

			const member = wpJson( 'member-by-email', email );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '1-paid', state );

			expect( state.active_memberships ).toEqual( [ 'Plus (maand)' ] );

			const transaction = state.memberpress_transactions.find( ( item ) => Number( item.id ) === member.memberpress_transaction_id );

			expect( transaction.status ).toBe( 'complete' );
			expect( transaction.gateway ).toBe( gateway.id );
			expect( transaction.trans_num ).toMatch( /^tr_/ );

			expect( state.memberpress_subscriptions ).toHaveLength( 1 );
			expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'active' );

			expect( state.pronamic_payments ).toHaveLength( 1 );
			expect( state.pronamic_payments[ 0 ].status ).toBe( 'Success' );
			expect( state.pronamic_payments[ 0 ].transaction_id ).not.toMatch( /^tr_e2e/ );

			expect( state.pronamic_subscriptions ).toHaveLength( 1 );
			expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Active' );

			if ( gateway.mandate ) {
				expect( state.pronamic_subscriptions[ 0 ].mollie_mandate_id ).toMatch( /^mdt_/ );
			}

			expect( mailSubjects( state ) ).not.toContain( '** Your Transaction Failed' );
		} );
	} );
}

test.describe( 'Checkout at Mollie, other cases', () => {
	test( 'a new member pays a one-time membership with iDEAL', async ( { page, memberPage }, testInfo ) => {
		const email = newEmail();

		await signUp( memberPage, { slug: 'cursus-eenmalig', gateway: 'e2e-live-ideal', email } );

		await payAtMollie( memberPage, testInfo, 'paid' );

		await expect( memberPage ).toHaveURL( /\/thank-you\// );

		const member = wpJson( 'member-by-email', email );

		const state = getState( member.user_id );

		await documentStep( page, testInfo, '1-paid', state );

		expect( state.active_memberships ).toEqual( [ 'Cursus (eenmalig)' ] );
		expect( state.memberpress_subscriptions ).toHaveLength( 0 );
		expect( state.pronamic_subscriptions ).toHaveLength( 0 );
		expect( state.pronamic_payments[ 0 ].status ).toBe( 'Success' );
	} );

	test( 'a logged-in member buys a second membership', async ( { page, memberPage }, testInfo ) => {
		const email = newEmail();

		await signUp( memberPage, { slug: 'plus-maand', gateway: 'e2e-live-dd-ideal', email } );

		await payAtMollie( memberPage, testInfo, 'paid' );

		// Signing up logs the member in, the form now only asks for the payment method.
		await signUp( memberPage, { slug: 'nieuwsbrief-extra-maand', gateway: 'e2e-live-dd-ideal' } );

		await payAtMollie( memberPage, testInfo, 'paid' );

		await expect( memberPage ).toHaveURL( /\/thank-you\// );

		const member = wpJson( 'member-by-email', email );

		const state = getState( member.user_id );

		await documentStep( page, testInfo, '1-paid', state );

		expect( state.active_memberships ).toEqual( [ 'Nieuwsbrief extra (maand)', 'Plus (maand)' ] );
		expect( state.pronamic_subscriptions.map( ( item ) => item.status ) ).toEqual( [ 'Active', 'Active' ] );
	} );
} );
