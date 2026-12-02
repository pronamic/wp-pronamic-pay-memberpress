/**
 * Payments: a refund in MemberPress.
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
