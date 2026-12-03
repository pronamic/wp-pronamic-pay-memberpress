/**
 * Refund in the MemberPress admin of a payment at Mollie.
 */
const { wpJson, getState, mailSubjects, documentStep } = require( '../../helpers/wp' );
const { test, expect, useMollie, snap, newEmail, signUp, payAtMollie } = require( '../../helpers/mollie' );

useMollie();

const refundedMail = '** Your Transaction Was Refunded';

for ( const gateway of [ 'e2e-live-dd-ideal', 'e2e-live-creditcard' ] ) {
	test.describe( `Refund at Mollie, payment method ${ gateway }`, () => {
		test( 'the refund button in the MemberPress admin refunds the payment at Mollie', async ( { page, memberPage }, testInfo ) => {
			const email = newEmail();

			await signUp( memberPage, { slug: 'plus-maand', gateway, email } );

			await payAtMollie( memberPage, testInfo, 'paid', { method: 'e2e-live-creditcard' === gateway ? 'creditcard' : 'ideal' } );

			const member = wpJson( 'member-by-email', email );

			await test.step( 'The admin refunds the transaction in MemberPress', async () => {
				await page.goto( `/wp-admin/admin.php?page=memberpress-trans&member=${ email.replace( /@.*/, '' ) }` );

				const row = page.locator( `#record_${ member.memberpress_transaction_id }` );

				await row.hover();

				await row.locator( 'a.mepr-refund-txn' ).click();

				// MemberPress asks for confirmation in a modal and removes the refund link after the refund.
				await page.getByRole( 'button', { name: 'Confirm', exact: true } ).click();

				await expect( row.locator( 'a.mepr-refund-txn' ) ).toHaveCount( 0, { timeout: 30000 } );

				await snap( page, testInfo, 'refunded in admin' );
			} );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '1-refunded', state );

			const transaction = state.memberpress_transactions.find( ( item ) => Number( item.id ) === member.memberpress_transaction_id );

			expect( transaction.status ).toBe( 'refunded' );
			expect( mailSubjects( state ).filter( ( subject ) => subject === refundedMail ) ).toHaveLength( 1 );

			// The refund is at Mollie, a pending refund already lowers the amount that can be refunded.
			const mollie = wpJson( 'check', state.pronamic_payments[ 0 ].id );

			expect( mollie.mollie_amount_remaining ).toBe( '0.00' );
		} );
	} );
}
