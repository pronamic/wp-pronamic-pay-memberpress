/**
 * Change of the payment method on the mandate page of Pronamic Pay, with a
 * verification payment at Mollie.
 *
 * @see https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/19
 * @see https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/84
 */
const { wpJson, getState, documentStep } = require( '../../helpers/wp' );
const { test, expect, useMollie, newEmail, signUp, payAtMollie } = require( '../../helpers/mollie' );

useMollie();

/*
 * `to`: the MemberPress payment methods with the payment method of the new
 * mandate. The mock payment methods of the seed have the same payment
 * methods, the integration picks the first one.
 */
const changes = [
	{ from: 'e2e-live-dd-ideal', to: [ 'e2e-live-creditcard' ], paymentMethod: 'credit_card', method: 'creditcard' },
	{ from: 'e2e-live-creditcard', to: [ 'e2e-live-dd-ideal', 'e2e-dd-ideal' ], paymentMethod: 'direct_debit_ideal', method: 'ideal' },
];

for ( const change of changes ) {
	test.describe( `Mandate page, from ${ change.from } to ${ change.paymentMethod }`, () => {
		test( 'the member pays a verification payment at Mollie and the subscription uses the new payment method', async ( { page, memberPage }, testInfo ) => {
			const email = newEmail();

			await signUp( memberPage, { slug: 'plus-maand', gateway: change.from, email } );

			await payAtMollie( memberPage, testInfo, 'paid', { method: 'e2e-live-creditcard' === change.from ? 'creditcard' : 'ideal' } );

			const member = wpJson( 'member-by-email', email );

			const before = getState( member.user_id );

			await documentStep( page, testInfo, '1-paid', before );

			await test.step( 'The member chooses a new payment method on the mandate page and pays at Mollie', async () => {
				await memberPage.goto( member.mandate_url );

				const select = memberPage.locator( 'select[name="pronamic_pay_subscription_payment_method"]' );

				const options = await select.locator( 'option' ).evaluateAll( ( elements ) => elements.map( ( element ) => element.value ) );

				await testInfo.attach( 'mandate page payment methods', { body: options.join( '\n' ), contentType: 'text/plain' } );
				await testInfo.attach( 'mandate page', { body: await memberPage.screenshot( { fullPage: true } ), contentType: 'image/png' } );

				expect( options ).toContain( change.paymentMethod );

				await select.selectOption( change.paymentMethod );

				await memberPage.locator( 'form:has(select[name="pronamic_pay_subscription_payment_method"]) [type="submit"]' ).click();

				await payAtMollie( memberPage, testInfo, 'paid', { method: change.method } );
			} );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '2-changed', state );

			expect( change.to ).toContain( state.memberpress_subscriptions[ 0 ].gateway );
			expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'active' );
			expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Active' );
			expect( state.pronamic_subscriptions[ 0 ].mollie_mandate_id ).toMatch( /^mdt_/ );
			expect( state.pronamic_subscriptions[ 0 ].mollie_mandate_id ).not.toBe( before.pronamic_subscriptions[ 0 ].mollie_mandate_id );
			expect( state.active_memberships ).toContain( 'Plus (maand)' );
		} );
	} );
}
