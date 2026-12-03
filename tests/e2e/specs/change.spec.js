/**
 * Changes of membership: upgrade, downgrade and cancellation.
 *
 * These are the cases where cancelling the old subscription is intended,
 * see https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/42.
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	wpJson,
	addMember,
	getState,
	mailSubjects,
	documentStep,
} = require( '../helpers/wp' );

const stoppedMail = '** Your Automatic Payments Have Been Stopped';

for ( const gateway of [ 'generic', 'ideal' ] ) {
	test.describe( `Change of membership, payment method ${ gateway }`, () => {
		test( 'upgrade to the yearly membership cancels the monthly subscription', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			await documentStep( page, testInfo, '1-monthly', getState( member.user_id ) );

			const upgrade = wpJson( 'signup', member.user_id, 'plus-year', `--gateway=${ gateway }` );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '2-upgraded', state );

			expect( state.active_memberships ).toEqual( [ 'Plus (jaar)' ] );

			const status = ( id ) => state.memberpress_subscriptions.find( ( item ) => Number( item.id ) === id ).status;

			expect( status( member.memberpress_subscription_id ) ).toBe( 'cancelled' );
			expect( status( upgrade.memberpress_subscription_id ) ).toBe( 'active' );

			const pronamicStatus = ( id ) => state.pronamic_subscriptions.find( ( item ) => item.id === id ).status;

			expect( pronamicStatus( member.pronamic_subscription_id ) ).toBe( 'Cancelled' );
			expect( pronamicStatus( upgrade.pronamic_subscription_id ) ).toBe( 'Active' );
		} );

		test( 'upgrade emails the member once and not that automatic payments have stopped', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			await documentStep( page, testInfo, '1-monthly', getState( member.user_id ) );

			wpJson( 'signup', member.user_id, 'plus-year', `--gateway=${ gateway }` );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '2-upgraded', state );

			const subjects = mailSubjects( state );

			expect( subjects.filter( ( subject ) => subject === "** You've upgraded your subscription" ) ).toHaveLength( 1 );
			expect( subjects ).not.toContain( stoppedMail );
		} );

		test( 'downgrade to the free membership cancels the paid subscription', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			await documentStep( page, testInfo, '1-paid-membership', getState( member.user_id ) );

			wpJson( 'free', member.user_id );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '2-downgraded', state );

			expect( state.active_memberships ).toEqual( [ 'Ontdek' ] );
			expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'cancelled' );
			expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Cancelled' );
		} );

		test( 'cancellation by the member cancels both subscriptions and keeps access until the end of the period', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			await documentStep( page, testInfo, '1-paid-membership', getState( member.user_id ) );

			const result = wpJson( 'cancel', member.memberpress_subscription_id );

			expect( result.can_cancel ).toBe( true );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '2-cancelled', state );

			expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'cancelled' );
			expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Cancelled' );
			expect( state.active_memberships ).toEqual( [ 'Plus (maand)' ] );
			expect( mailSubjects( state ).filter( ( subject ) => subject === stoppedMail ) ).toHaveLength( 1 );
		} );

		test( 'cancellation on the cancel page of Pronamic Pay cancels both subscriptions and emails the member once', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const before = getState( member.user_id );

			await documentStep( page, testInfo, '1-paid-membership', before );

			await page.goto( before.pronamic_subscriptions[ 0 ].cancel_url );

			await page.getByRole( 'button', { name: 'Cancel subscription' } ).click();

			// Pronamic Pay redirects after the cancellation.
			await page.waitForURL( ( url ) => ! url.searchParams.has( 'subscription' ) );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '2-cancelled', state );

			expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'Cancelled' );
			expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'cancelled' );
			expect( state.active_memberships ).toEqual( [ 'Plus (maand)' ] );
			expect( mailSubjects( state ).filter( ( subject ) => subject === stoppedMail ) ).toHaveLength( 1 );
		} );

		test( 'cancellation on the cancel page of Pronamic Pay with the silent flag of MemberPress in the URL emails the member', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const before = getState( member.user_id );

			// The form of the cancel page posts to the URL of the page, with the flag.
			await page.goto( `${ before.pronamic_subscriptions[ 0 ].cancel_url }&silent=1` );

			await page.getByRole( 'button', { name: 'Cancel subscription' } ).click();

			// Pronamic Pay redirects after the cancellation.
			await page.waitForURL( ( url ) => ! url.searchParams.has( 'subscription' ) );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '1-cancelled', state );

			expect( state.memberpress_subscriptions[ 0 ].status ).toBe( 'cancelled' );
			expect( mailSubjects( state ).filter( ( subject ) => subject === stoppedMail ) ).toHaveLength( 1 );
		} );
	} );
}
