/**
 * Checkout at Mollie that is not paid: the member returns to the membership
 * page with the error and can check out again.
 */
const { getState, mailSubjects, documentStep, wpJson } = require( '../../helpers/wp' );
const { test, expect, useMollie, newEmail, signUp, expectMollie, payAtMollie } = require( '../../helpers/mollie' );

useMollie();

const failedMail = '** Your Transaction Failed';

for ( const status of [ 'failed', 'canceled', 'expired' ] ) {
	test.describe( `Checkout at Mollie that is ${ status }`, () => {
		test( 'returns to the membership page with an error and the member can pay again', async ( { page, memberPage }, testInfo ) => {
			const email = newEmail();

			await signUp( memberPage, { slug: 'plus-maand', gateway: 'e2e-live-dd-ideal', email } );

			await payAtMollie( memberPage, testInfo, status );

			await test.step( 'The member is back on the membership page with the error', async () => {
				await expect( memberPage ).toHaveURL( /\/register\/plus-maand\/.*mepr_error_key=/ );
				await expect( memberPage.locator( '.mepr_error, .mepr-form-has-errors, .cc-error' ).first() ).toBeVisible();
			} );

			const member = wpJson( 'member-by-email', email );

			let state = getState( member.user_id );

			await documentStep( page, testInfo, `1-${ status }`, state );

			// No paid membership, at most the free fallback membership of the group.
			expect( state.active_memberships ).not.toContain( 'Plus (maand)' );
			expect( state.memberpress_transactions[ 0 ].status ).toBe( 'failed' );

			// A failed transaction email only for a payment that failed, not for one the member stopped.
			expect( mailSubjects( state ).filter( ( subject ) => subject === failedMail ) ).toHaveLength( 'failed' === status ? 1 : 0 );

			await test.step( 'The member checks out again and pays', async () => {
				await signUp( memberPage, { slug: 'plus-maand', gateway: 'e2e-live-dd-ideal' } );

				await expectMollie( memberPage );

				await payAtMollie( memberPage, testInfo, 'paid' );

				await expect( memberPage ).toHaveURL( /\/thank-you\// );
			} );

			state = getState( member.user_id );

			await documentStep( page, testInfo, '2-paid', state );

			expect( state.active_memberships ).toContain( 'Plus (maand)' );
			expect( state.pronamic_subscriptions.filter( ( item ) => 'Active' === item.status ) ).toHaveLength( 1 );
		} );
	} );
}
