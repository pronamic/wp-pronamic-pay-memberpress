/**
 * Payments: a first payment that is not completed and a refund in MemberPress.
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	wpJson,
	addMember,
	getState,
	mailSubjects,
	documentStep,
} = require( '../helpers/wp' );

const refundedMail = '** Your Transaction Was Refunded';

for ( const gateway of [ 'generic', 'ideal' ] ) {
	test.describe( `Payment, payment method ${ gateway }`, () => {
		for ( const status of [ 'canceled', 'expired' ] ) {
			test( `a first payment that is ${ status } returns to the membership page with an error`, async ( { page }, testInfo ) => {
				const member = addMember( { gateway, firstPayment: status } );

				const state = getState( member.user_id );

				await documentStep( page, testInfo, '1-not-paid', state );

				const transaction = state.memberpress_transactions.find(
					( item ) => Number( item.id ) === member.memberpress_transaction_id
				);

				expect( transaction.status ).toBe( 'failed' );

				// The membership page shows the error, so the member can check out again.
				expect( member.redirect_url ).toContain( '/register/plus-maand/' );
				expect( member.redirect_url ).toContain( 'mepr_error_key=' );
			} );
		}

		test( 'a refund in MemberPress refunds the transaction and emails the member once', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const before = getState( member.user_id );

			await documentStep( page, testInfo, '1-paid', before );

			const result = wpJson( 'refund', member.memberpress_transaction_id );

			expect( result.can_refund ).toBe( true );
			expect( result.status ).toBe( 'refunded' );
			expect( result.refunded_at ).not.toBe( '0000-00-00 00:00:00' );

			const after = getState( member.user_id );

			await documentStep( page, testInfo, '2-refunded', after );

			expect( mailSubjects( after ).filter( ( subject ) => subject === refundedMail ) ).toHaveLength( 1 );
		} );
	} );
}
