/**
 * Renewals: the follow-up payment of a subscription, a SEPA Direct Debit that
 * stays pending for a few days before it succeeds or fails.
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	wp,
	wpJson,
	addMember,
	getState,
	mailSubjects,
	eventsSince,
	documentStep,
} = require( '../helpers/wp' );

const stoppedMail = '** Your Automatic Payments Have Been Stopped';

// Events that only belong to a signup or a change of membership.
const changeEvents = [
	'subscription-stopped',
	'subscription-upgraded',
	'subscription-downgraded',
	'subscription-changed',
	'subscription-upgraded-to-recurring',
	'subscription-upgraded-to-one-time',
	'subscription-downgraded-to-recurring',
	'subscription-downgraded-to-one-time',
];

/**
 * Start the renewal of a member and let the direct debit succeed.
 *
 * @param {import('@playwright/test').Page}     page     Page.
 * @param {import('@playwright/test').TestInfo} testInfo Test info.
 * @param {Object}                              member   IDs of the member.
 * @param {Object}                              options  Options.
 * @param {number}                              [options.days] Days the direct debit stays pending.
 * @return {Promise<{before: Object, after: Object}>} State before and after the payment.
 */
async function renew( page, testInfo, member, { days = 0 } = {} ) {
	let renewal;
	let before;
	let after;

	await test.step( 'Pronamic Pay starts the follow-up payment, the direct debit is pending', async () => {
		renewal = wpJson( 'renew', member.memberpress_subscription_id );

		expect( renewal.pronamic_payment_status ).toBe( 'Open' );
	} );

	if ( days > 0 ) {
		await test.step( `${ days } days pass, the paid period expires and MemberPress handles the expired transaction`, async () => {
			wp( 'shift', member.user_id, `--days=${ days }` );
			wp( 'expire-events' );
		} );
	}

	await test.step( 'The member still has access while the direct debit is pending', async () => {
		before = getState( member.user_id );

		expect( before.active_memberships ).toEqual( [ 'Plus (maand)' ] );

		await documentStep( page, testInfo, '1-pending', before );
	} );

	await test.step( 'The direct debit succeeds', async () => {
		const result = wpJson( 'pay', renewal.pronamic_payment_id );

		expect( result.pronamic_payment_status ).toBe( 'Success' );

		after = getState( member.user_id );

		await documentStep( page, testInfo, '2-paid', after );
	} );

	return { renewal, before, after };
}

/**
 * Expect a renewed, active membership without side effects of a signup.
 *
 * @param {Object} member  IDs of the member.
 * @param {Object} renewal IDs of the renewal.
 * @param {Object} before  State before the payment.
 * @param {Object} after   State after the payment.
 */
function expectRenewed( member, renewal, before, after ) {
	expect( after.active_memberships ).toEqual( [ 'Plus (maand)' ] );

	const subscription = after.memberpress_subscriptions.find(
		( item ) => Number( item.id ) === member.memberpress_subscription_id
	);

	expect( subscription.status ).toBe( 'active' );

	const pronamicSubscription = after.pronamic_subscriptions.find(
		( item ) => item.id === member.pronamic_subscription_id
	);

	expect( pronamicSubscription.status ).toBe( 'Active' );

	const transaction = after.memberpress_transactions.find(
		( item ) => Number( item.id ) === renewal.memberpress_transaction_id
	);

	expect( transaction.status ).toBe( 'complete' );

	// The end of the paid period, not a moment in the past.
	expect( transaction.expires_at ).toMatch( / 23:59:59$/ );
	expect( new Date( transaction.expires_at.replace( ' ', 'T' ) + 'Z' ).getTime() ).toBeGreaterThan( Date.now() );

	expect( eventsSince( after, before ).filter( ( event ) => changeEvents.includes( event ) ) ).toEqual( [] );

	expect( mailSubjects( after ).filter( ( subject ) => subject === stoppedMail ) ).toEqual(
		mailSubjects( before ).filter( ( subject ) => subject === stoppedMail )
	);
}

for ( const gateway of [ 'generic', 'ideal' ] ) {
	test.describe( `Renewal, payment method ${ gateway }`, () => {
		test( 'direct debit succeeds the same day', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const { renewal, before, after } = await renew( page, testInfo, member );

			expectRenewed( member, renewal, before, after );
		} );

		test( 'direct debit succeeds after 2 days, the previous period expired in between', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const { renewal, before, after } = await renew( page, testInfo, member, { days: 2 } );

			// No fallback while the confirmed transaction of the pending payment gives access.
			expect( before.memberpress_transactions.filter( ( item ) => 'fallback' === item.txn_type ) ).toEqual( [] );

			expectRenewed( member, renewal, before, after );
		} );

		test( 'direct debit succeeds while a fallback transaction exists', async ( { page }, testInfo ) => {
			const member = addMember( { gateway, extras: 'fallback' } );

			const { renewal, before, after } = await renew( page, testInfo, member );

			expectRenewed( member, renewal, before, after );
		} );

		test( 'direct debit succeeds for a member with an older subscription that was never cancelled', async ( { page }, testInfo ) => {
			const member = addMember( { gateway, extras: 'old-sub' } );

			const { before, after } = await renew( page, testInfo, member );

			expect( after.active_memberships ).toEqual( [ 'Plus (maand)' ] );

			const subscription = after.memberpress_subscriptions.find(
				( item ) => Number( item.id ) === member.memberpress_subscription_id
			);

			expect( subscription.status ).toBe( 'active' );

			// A renewal is not an upgrade or downgrade, it leaves the other subscription alone.
			const status = ( state ) =>
				state.memberpress_subscriptions.find(
					( item ) => Number( item.id ) === member.old_memberpress_subscription_id
				).status;

			expect( status( after ) ).toBe( status( before ) );
		} );

		test( 'a renewal does not email the member that automatic payments have stopped for an older subscription', async ( { page }, testInfo ) => {
			const member = addMember( { gateway, extras: 'old-sub' } );

			const { before, after } = await renew( page, testInfo, member );

			expect( mailSubjects( after ).filter( ( subject ) => subject === stoppedMail ) ).toEqual(
				mailSubjects( before ).filter( ( subject ) => subject === stoppedMail )
			);
		} );

		test( 'direct debit of an older subscription that was never cancelled succeeds, the current subscription stays', async ( { page }, testInfo ) => {
			const member = addMember( { gateway, extras: 'old-sub-due' } );

			// The older subscription could not be cancelled before version 4.11.1, so it is still collected.
			const renewal = wpJson( 'renew', member.old_memberpress_subscription_id );

			const before = getState( member.user_id );

			// The pending direct debit also gives access to the older membership.
			expect( before.active_memberships ).toContain( 'Plus (maand)' );

			await documentStep( page, testInfo, '1-pending', before );

			expect( wpJson( 'pay', renewal.pronamic_payment_id ).pronamic_payment_status ).toBe( 'Success' );

			const after = getState( member.user_id );

			await documentStep( page, testInfo, '2-paid', after );

			// A renewal is not an upgrade or downgrade, it leaves the current subscription alone.
			expect( after.active_memberships ).toContain( 'Plus (maand)' );

			const subscription = after.memberpress_subscriptions.find(
				( item ) => Number( item.id ) === member.memberpress_subscription_id
			);

			expect( subscription.status ).toBe( 'active' );

			const pronamicSubscription = after.pronamic_subscriptions.find(
				( item ) => item.id === member.pronamic_subscription_id
			);

			expect( pronamicSubscription.status ).toBe( 'Active' );

			const transaction = ( state ) =>
				state.memberpress_transactions.find(
					( item ) => Number( item.id ) === member.memberpress_transaction_id
				);

			expect( transaction( after ).expires_at ).toBe( transaction( before ).expires_at );

			expect( mailSubjects( after ).filter( ( subject ) => subject === stoppedMail ) ).toEqual(
				mailSubjects( before ).filter( ( subject ) => subject === stoppedMail )
			);
		} );

		test( 'direct debit fails, the member falls back to the free membership', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const renewal = wpJson( 'renew', member.memberpress_subscription_id );

			await documentStep( page, testInfo, '1-pending', getState( member.user_id ) );

			const result = wpJson( 'pay', renewal.pronamic_payment_id, '--status=failed' );

			expect( result.pronamic_payment_status ).toBe( 'Failure' );

			/*
			 * The failed payment expires the transactions of the subscription,
			 * MemberPress handles the expired transactions in its hourly job
			 * and gives the member the fallback membership of the group.
			 */
			wp( 'expire-events' );

			const state = getState( member.user_id );

			await documentStep( page, testInfo, '2-failed', state );

			expect( state.active_memberships ).toEqual( [ 'Ontdek' ] );
			expect( state.pronamic_subscriptions[ 0 ].status ).toBe( 'On Hold' );
			expect( mailSubjects( state ).filter( ( subject ) => '** Your Transaction Failed' === subject ) ).toHaveLength( 1 );
			expect( mailSubjects( state ) ).not.toContain( stoppedMail );
		} );

		test( 'direct debit fails after a later renewal is paid, the paid renewal does not expire', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const directDebit = wpJson( 'renew', member.memberpress_subscription_id );

			// While the direct debit is pending, the member pays a renewal on the renewal page.
			const renewal = wpJson( 'renew', member.memberpress_subscription_id, '--manual' );

			expect( wpJson( 'pay', renewal.pronamic_payment_id ).pronamic_payment_status ).toBe( 'Success' );

			const before = getState( member.user_id );

			await documentStep( page, testInfo, '1-paid', before );

			expect( wpJson( 'pay', directDebit.pronamic_payment_id, '--status=failed' ).pronamic_payment_status ).toBe( 'Failure' );

			wp( 'expire-events' );

			const after = getState( member.user_id );

			await documentStep( page, testInfo, '2-failed', after );

			const transaction = ( state ) =>
				state.memberpress_transactions.find(
					( item ) => Number( item.id ) === renewal.memberpress_transaction_id
				);

			expect( transaction( after ).status ).toBe( 'complete' );
			expect( transaction( after ).expires_at ).toBe( transaction( before ).expires_at );

			expect( after.active_memberships ).toEqual( [ 'Plus (maand)' ] );
		} );

		test( 'a renewal on the renewal page that is canceled at the bank keeps the paid period', async ( { page }, testInfo ) => {
			const member = addMember( { gateway } );

			const renewal = wpJson( 'renew', member.memberpress_subscription_id, '--manual' );

			const before = getState( member.user_id );

			await documentStep( page, testInfo, '1-open', before );

			const result = wpJson( 'pay', renewal.pronamic_payment_id, '--status=canceled' );

			expect( result.pronamic_payment_status ).toBe( 'Cancelled' );

			await test.step( 'The member returns to the subscriptions on the account page with the error', async () => {
				// Not to the membership page: that is the signup form, a checkout there starts a new subscription.
				expect( result.redirect_url ).not.toContain( '/register/' );
				expect( result.redirect_url ).toContain( '/account/?action=subscriptions' );
				expect( result.redirect_url ).toContain( 'mepr_error_key=' );

				// The error is kept for the URL for a minute, the browser of the administrator shows it as well.
				await page.goto( result.redirect_url );

				await expect( page.getByText( 'Payment failed. Please try again.' ) ).toBeVisible();
			} );

			wp( 'expire-events' );

			const after = getState( member.user_id );

			await documentStep( page, testInfo, '2-canceled', after );

			const transaction = ( state ) =>
				state.memberpress_transactions.find(
					( item ) => Number( item.id ) === member.memberpress_transaction_id
				);

			expect( transaction( after ).expires_at ).toBe( transaction( before ).expires_at );

			expect( after.active_memberships ).toEqual( [ 'Plus (maand)' ] );
		} );

		test( 'a renewal on the renewal page is not a signup and leaves an older subscription alone', async ( { page }, testInfo ) => {
			const member = addMember( { gateway, extras: 'old-sub' } );

			// The member pays on the renewal page, the payment is not a direct debit.
			const renewal = wpJson( 'renew', member.memberpress_subscription_id, '--manual' );

			const before = getState( member.user_id );

			await documentStep( page, testInfo, '1-open', before );

			expect( wpJson( 'pay', renewal.pronamic_payment_id ).pronamic_payment_status ).toBe( 'Success' );

			const after = getState( member.user_id );

			await documentStep( page, testInfo, '2-paid', after );

			expectRenewed( member, renewal, before, after );

			const status = ( state ) =>
				state.memberpress_subscriptions.find(
					( item ) => Number( item.id ) === member.old_memberpress_subscription_id
				).status;

			expect( status( after ) ).toBe( status( before ) );

			expect( mailSubjects( after ).length - mailSubjects( before ).length ).toBe( 1 );
			expect( mailSubjects( after ).at( -1 ) ).toBe( '** Payment Receipt' );
		} );

		test( 'the subscription ends without notices after the last payment cycle', async ( { page }, testInfo ) => {
			const member = addMember( { gateway, limitCycles: 2 } );

			const { before, after } = await renew( page, testInfo, member );

			const subscription = after.memberpress_subscriptions.find(
				( item ) => Number( item.id ) === member.memberpress_subscription_id
			);

			// MemberPress cancels the subscription once the limit of payment cycles is reached.
			expect( subscription.status ).toBe( 'cancelled' );

			// The member keeps access until the end of the last period.
			expect( after.active_memberships ).toEqual( [ 'Plus (maand)' ] );

			// The Pronamic subscription has no periods left, it completes by itself.
			const pronamicSubscription = after.pronamic_subscriptions.find(
				( item ) => item.id === member.pronamic_subscription_id
			);

			expect( pronamicSubscription.status ).toBe( 'Active' );

			// No next payment, the first period is not collected again.
			expect( pronamicSubscription.next_payment_date ).toBeNull();

			expect( mailSubjects( after ).filter( ( subject ) => subject === stoppedMail ) ).toEqual(
				mailSubjects( before ).filter( ( subject ) => subject === stoppedMail )
			);
		} );
	} );
}
