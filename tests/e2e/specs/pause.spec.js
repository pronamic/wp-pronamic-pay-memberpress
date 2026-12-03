/**
 * Pause and resume: a member pauses the subscription on the account page and
 * resumes it later, within or after the paid period.
 *
 * @see https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/11
 */
const { test, expect } = require( '@wordpress/e2e-test-utils-playwright' );
const {
	wp,
	wpJson,
	addMember,
	getState,
	mailSubjects,
	documentStep,
} = require( '../helpers/wp' );

const pausedMail = "** You've paused your subscription";
const resumedMail = '** Your subscription has resumed';

/**
 * Find the MemberPress and Pronamic subscription of a member in a state.
 *
 * @param {Object} state  State.
 * @param {Object} member IDs of the member.
 * @return {{memberpress: Object, pronamic: Object}} Subscriptions.
 */
function subscriptions( state, member ) {
	return {
		memberpress: state.memberpress_subscriptions.find(
			( item ) => Number( item.id ) === member.memberpress_subscription_id
		),
		pronamic: state.pronamic_subscriptions.find(
			( item ) => item.id === member.pronamic_subscription_id
		),
	};
}

/**
 * Today plus a number of days, as `Y-m-d`.
 *
 * @param {number} days Days.
 * @return {string} Date.
 */
function daysFromToday( days ) {
	return new Date( Date.now() + days * 86400000 )
		.toISOString()
		.slice( 0, 10 );
}

/**
 * Pause the subscription of a member.
 *
 * @param {import('@playwright/test').Page}     page     Page.
 * @param {import('@playwright/test').TestInfo} testInfo Test info.
 * @param {Object}                              member   IDs of the member.
 * @param {string}                              step     Step name.
 * @return {Promise<Object>} State after pausing.
 */
async function pause( page, testInfo, member, step ) {
	let state;

	await test.step( 'The member pauses the subscription', async () => {
		const result = wpJson( 'pause', member.memberpress_subscription_id );

		expect( result.can_pause ).toBe( true );
		expect( result.status ).toBe( 'suspended' );

		state = getState( member.user_id );

		expect( subscriptions( state, member ).pronamic.status ).toBe(
			'On Hold'
		);
		expect( mailSubjects( state ) ).toContain( pausedMail );

		await documentStep( page, testInfo, step, state );
	} );

	return state;
}

/**
 * Resume the subscription of a member.
 *
 * @param {import('@playwright/test').Page}     page     Page.
 * @param {import('@playwright/test').TestInfo} testInfo Test info.
 * @param {Object}                              member   IDs of the member.
 * @param {string}                              step     Step name.
 * @return {Promise<Object>} State after resuming.
 */
async function resume( page, testInfo, member, step ) {
	let state;

	await test.step( 'The member resumes the subscription', async () => {
		const result = wpJson( 'resume', member.memberpress_subscription_id );

		expect( result.can_resume ).toBe( true );
		expect( result.status ).toBe( 'active' );

		state = getState( member.user_id );

		expect( subscriptions( state, member ).pronamic.status ).toBe(
			'Active'
		);
		expect( mailSubjects( state ) ).toContain( resumedMail );

		await documentStep( page, testInfo, step, state );
	} );

	return state;
}

/*
 * The generic gateway, without a payment method, has no subscription
 * capabilities in MemberPress, so it does not offer a pause either.
 */
for ( const gateway of [ 'ideal' ] ) {
	test.describe( `Pause and resume, payment method ${ gateway }`, () => {
		test( 'resumed within the paid period, the next payment date stays', async ( {
			page,
		}, testInfo ) => {
			const member = addMember( { gateway } );

			await test.step( 'The renewal is paid, the next payment is due in a month', async () => {
				const renewal = wpJson(
					'renew',
					member.memberpress_subscription_id
				);

				expect(
					wpJson( 'pay', renewal.pronamic_payment_id )
						.pronamic_payment_status
				).toBe( 'Success' );
			} );

			const paid = getState( member.user_id );

			const nextPaymentDate = subscriptions( paid, member ).pronamic
				.next_payment_date;

			await pause( page, testInfo, member, '1-paused' );

			const after = await resume( page, testInfo, member, '2-resumed' );

			expect(
				subscriptions( after, member ).pronamic.next_payment_date
			).toBe( nextPaymentDate );

			// No payment for the period that is already paid.
			expect( after.pronamic_payments.length ).toBe(
				paid.pronamic_payments.length
			);

			expect( after.active_memberships ).toEqual( [ 'Plus (maand)' ] );
		} );

		test( 'resumed after the paid period, the next payment is due right away', async ( {
			page,
		}, testInfo ) => {
			const member = addMember( { gateway } );

			await pause( page, testInfo, member, '1-paused' );

			await test.step( '10 days pass, the paid period expires', async () => {
				wp( 'shift', member.user_id, '--days=10' );
				wp( 'expire-events' );

				expect( getState( member.user_id ).active_memberships ).toEqual(
					[]
				);
			} );

			const resumed = await resume( page, testInfo, member, '2-resumed' );

			expect(
				subscriptions( resumed, member ).pronamic.next_payment_date
			).toBe( daysFromToday( 0 ) );

			await test.step( 'Pronamic Pay starts the follow-up payment and the direct debit succeeds', async () => {
				const renewal = wpJson(
					'renew',
					member.memberpress_subscription_id
				);

				expect(
					wpJson( 'pay', renewal.pronamic_payment_id )
						.pronamic_payment_status
				).toBe( 'Success' );
			} );

			const after = getState( member.user_id );

			await documentStep( page, testInfo, '3-paid', after );

			expect( after.active_memberships ).toEqual( [ 'Plus (maand)' ] );
			expect( subscriptions( after, member ).memberpress.status ).toBe(
				'active'
			);
			expect( subscriptions( after, member ).pronamic.status ).toBe(
				'Active'
			);
		} );

		test( 'a pause does not end a subscription with limited payment cycles early', async ( {
			page,
		}, testInfo ) => {
			const member = addMember( { gateway, limitCycles: 3 } );

			await pause( page, testInfo, member, '1-paused' );

			await test.step( '40 days pass', async () => {
				wp( 'shift', member.user_id, '--days=40' );
				wp( 'expire-events' );
			} );

			await resume( page, testInfo, member, '2-resumed' );

			await test.step( 'The second payment cycle is paid', async () => {
				const renewal = wpJson(
					'renew',
					member.memberpress_subscription_id
				);

				expect(
					wpJson( 'pay', renewal.pronamic_payment_id )
						.pronamic_payment_status
				).toBe( 'Success' );
			} );

			const after = getState( member.user_id );

			await documentStep( page, testInfo, '3-paid', after );

			// One payment cycle is left, a month after the payment.
			expect( subscriptions( after, member ).memberpress.status ).toBe(
				'active'
			);
			expect( subscriptions( after, member ).pronamic.status ).toBe(
				'Active'
			);
			expect(
				subscriptions( after, member ).pronamic.next_payment_date >
					daysFromToday( 27 )
			).toBe( true );
		} );
	} );
}
