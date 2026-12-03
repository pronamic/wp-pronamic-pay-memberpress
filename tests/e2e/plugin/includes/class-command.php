<?php
/**
 * WP-CLI command.
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress\E2E
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\E2E;

use DateTimeImmutable;
use DateTimeZone;
use MeprProduct;
use MeprSubscription;
use MeprTransaction;
use MeprTransactionsCtrl;
use Pronamic\WordPress\Pay\Extensions\MemberPress\Extension;
use Pronamic\WordPress\Pay\Plugin;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionsFollowUpPaymentsController;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use WP_CLI;

/**
 * Seed data and run the steps of the end-to-end scenarios.
 */
class Command {
	/**
	 * Stop if the integration under test is not the one from the repository.
	 *
	 * Pronamic Pay bundles a released copy of the integration, the tests are
	 * only meaningful if the working copy is loaded instead.
	 *
	 * @return void
	 */
	private function check_environment() {
		if ( ! \class_exists( Extension::class ) || ! \class_exists( 'MeprTransaction' ) ) {
			WP_CLI::error( 'Pronamic Pay, the Pronamic Pay MemberPress add-on and MemberPress must be active.' );
		}

		$file = (string) ( new \ReflectionClass( Extension::class ) )->getFileName();

		if ( ! \str_contains( $file, '/plugins/pronamic-pay-memberpress/' ) ) {
			WP_CLI::error( 'The MemberPress integration is loaded from ' . $file . ' instead of the working copy. Activate the "Pronamic Pay MemberPress Add-On" plugin and check that `JETPACK_AUTOLOAD_DEV` is true.' );
		}

		/*
		 * The development dependency `pronamic/memberpress` in `vendor` is
		 * part of the autoloader of the working copy and can win from the
		 * classes of the MemberPress plugin, both must be the same version.
		 */
		$file = (string) ( new \ReflectionClass( 'MeprTransaction' ) )->getFileName();

		$data = \get_file_data( \dirname( $file, 3 ) . '/memberpress.php', [ 'version' => 'Version' ] );

		if ( \MEPR_VERSION !== $data['version'] ) {
			WP_CLI::error( 'The MemberPress classes are loaded from ' . \dirname( $file, 3 ) . ' (version ' . $data['version'] . '), the active MemberPress plugin is version ' . \MEPR_VERSION . '. Run `composer update pronamic/memberpress` to get the same version in `vendor`.' );
		}
	}

	/**
	 * Seed the base data and a number of members.
	 *
	 * ## OPTIONS
	 *
	 * [--members=<number>]
	 * : Number of members to add for filled admin lists.
	 * ---
	 * default: 30
	 * ---
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function seed( $args, $assoc_args ) {
		$this->check_environment();

		WP_CLI::log( 'Seeding the base data…' );

		seed_base( WP_CLI::log( ... ) );

		$total = (int) ( $assoc_args['members'] ?? 30 );

		$already = \count(
			\get_users(
				[
					'meta_key' => '_pronamic_pay_memberpress_e2e_seed', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'fields'   => 'ID',
				]
			)
		);

		if ( $already >= $total ) {
			WP_CLI::success( \sprintf( 'Base data seeded, %d seeded members already exist.', $already ) );

			return;
		}

		WP_CLI::log( \sprintf( 'Adding %d members…', $total - $already ) );

		$products = [ 'plus-month', 'plus-month', 'plus-month', 'plus-year', 'premium-month', 'newsletter' ];
		$gateways = [ 'generic', 'ideal', 'dd-ideal' ];

		$added  = 0;
		$failed = 0;

		for ( $number = $already + 1; $number <= $total; $number++ ) {
			$product_key = $products[ $number % \count( $products ) ];
			$gateway_key = $gateways[ $number % \count( $gateways ) ];

			try {
				$user_id = create_member();

				\update_user_meta( $user_id, '_pronamic_pay_memberpress_e2e_seed', '1' );

				// Signed up between 3 and 27 days ago, so nothing is due.
				$ids = signup( $user_id, $product_key, $gateway_key, \time() - ( 3 + ( $number * 5 ) % 25 ) * \DAY_IN_SECONDS );

				WP_CLI::log( \sprintf( '[%d/%d] Member %d (%s): added, %s via %s, MemberPress subscription %d, Pronamic subscription %s', $number, $total, $user_id, \get_userdata( $user_id )->display_name, $product_key, $gateway_key, $ids['memberpress_subscription_id'], $ids['pronamic_subscription_id'] ?? 'none' ) );

				++$added;
			} catch ( \Throwable $error ) {
				WP_CLI::log( \sprintf( '[%d/%d] Member: failed, %s', $number, $total, $error->getMessage() ) );

				++$failed;
			}
		}

		WP_CLI::success( \sprintf( 'Base data seeded, %d members added, %d failed.', $added, $failed ) );
	}

	/**
	 * Seed a gateway configuration with a real Mollie test API key and its MemberPress payment methods.
	 *
	 * ## OPTIONS
	 *
	 * --api-key=<key>
	 * : Mollie test API key, starts with `test_`.
	 *
	 * @subcommand seed-mollie
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function seed_mollie( $args, $assoc_args ) {
		$this->check_environment();

		$api_key = (string) ( $assoc_args['api-key'] ?? '' );

		if ( ! \str_starts_with( $api_key, 'test_' ) ) {
			WP_CLI::error( 'A Mollie test API key that starts with `test_` is required, set `MOLLIE_API_KEY`.' );
		}

		if ( empty( get_data()['products'] ) ) {
			WP_CLI::error( 'Run `wp pronamic-pay-memberpress-e2e seed` first.' );
		}

		WP_CLI::log( 'Seeding the Mollie test mode payment methods…' );

		$data = seed_mollie( $api_key, WP_CLI::log( ... ) );

		WP_CLI::success( \sprintf( 'Gateway configuration %d and %d payment methods seeded.', $data['live_config_id'], \count( get_live_gateway_definitions() ) ) );
	}

	/**
	 * Find a member that signed up in the browser and mark it for `clean`.
	 *
	 * Prints the user ID and the IDs of the last MemberPress transaction and
	 * subscription as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <email>
	 * : Email address of the member.
	 *
	 * @subcommand member-by-email
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function member_by_email( $args ) {
		global $wpdb;

		$this->check_environment();

		$user = \get_user_by( 'email', $args[0] );

		if ( false === $user ) {
			WP_CLI::error( 'No user with email ' . $args[0] . '.' );
		}

		\update_user_meta( $user->ID, '_pronamic_pay_memberpress_e2e', '1' );

		$transaction_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT MAX( id ) FROM {$wpdb->prefix}mepr_transactions WHERE user_id = %d", $user->ID ) );

		$transaction = new MeprTransaction( $transaction_id );

		$subscription_id = (int) $transaction->subscription_id;

		$pronamic_subscription = $subscription_id > 0 ? get_pronamic_subscription( $subscription_id ) : null;

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'user_id'                     => $user->ID,
					'memberpress_transaction_id'  => $transaction_id,
					'memberpress_subscription_id' => $subscription_id,
					'pronamic_subscription_id'    => null === $pronamic_subscription ? null : (int) $pronamic_subscription->get_id(),
					'renewal_url'                 => $pronamic_subscription?->get_renewal_url(),
					'mandate_url'                 => $pronamic_subscription?->get_mandate_selection_url(),
				]
			)
		);
	}

	/**
	 * Make the next payment of a subscription due today, as if the paid period ends.
	 *
	 * ## OPTIONS
	 *
	 * <memberpress-subscription>
	 * : MemberPress subscription ID.
	 *
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function due( $args ) {
		$this->check_environment();

		$memberpress_subscription = new MeprSubscription( (int) $args[0] );

		$transaction = $memberpress_subscription->latest_txn();

		if ( ! $transaction instanceof MeprTransaction ) {
			WP_CLI::error( 'No transaction found for MemberPress subscription ' . $args[0] . '.' );
		}

		$due_date = new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );

		set_due_date( (int) $memberpress_subscription->id, (int) $transaction->id, $due_date );

		WP_CLI::success( \sprintf( 'MemberPress subscription %d is due on %s, transaction %d expires today.', $memberpress_subscription->id, $due_date->format( 'Y-m-d' ), $transaction->id ) );
	}

	/**
	 * Get the status of a payment from Mollie, as the Mollie webhook does.
	 *
	 * Mollie can not reach the webhook of a site on localhost.
	 *
	 * ## OPTIONS
	 *
	 * <pronamic-payment>
	 * : Pronamic payment ID.
	 *
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function check( $args ) {
		$this->check_environment();

		$payment = \get_pronamic_payment( (int) $args[0] );

		if ( null === $payment ) {
			WP_CLI::error( 'Payment ' . $args[0] . ' not found.' );
		}

		Plugin::update_payment( $payment, false );

		/**
		 * The test mode page of Mollie to change the status of a payment
		 * that the member does not pay in the browser, such as a direct
		 * debit.
		 *
		 * @link https://docs.mollie.com/reference/get-payment
		 */
		// phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.wp_remote_get_wp_remote_get -- A WP-CLI command of the test helper.
		$response = \wp_remote_get(
			'https://api.mollie.com/v2/payments/' . $payment->get_transaction_id(),
			[
				'headers' => [
					'Authorization' => 'Bearer ' . \get_post_meta( (int) $payment->get_config_id(), '_pronamic_gateway_mollie_api_key', true ),
				],
			]
		);

		$mollie_payment = \json_decode( \wp_remote_retrieve_body( $response ), true );

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'pronamic_payment_id'     => (int) $payment->get_id(),
					'pronamic_payment_status' => $payment->get_status(),
					'mollie_payment_id'       => $payment->get_transaction_id(),
					'mollie_payment_status'   => $mollie_payment['status'] ?? null,
					'mollie_amount_remaining' => $mollie_payment['amountRemaining']['value'] ?? null,
					'mollie_change_state_url' => $mollie_payment['_links']['changePaymentState']['href'] ?? null,
				]
			)
		);
	}

	/**
	 * Add a member with a recurring membership that is due for renewal.
	 *
	 * Prints the IDs as JSON.
	 *
	 * ## OPTIONS
	 *
	 * [--product=<product>]
	 * : Membership key.
	 * ---
	 * default: plus-month
	 * ---
	 *
	 * [--gateway=<gateway>]
	 * : Payment method key: generic, ideal or dd-ideal.
	 * ---
	 * default: generic
	 * ---
	 *
	 * [--days-overdue=<days>]
	 * : Number of days since the paid period ended.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--with=<extras>]
	 * : Comma separated extras: `old-sub` (an older subscription in the same group that was never cancelled), `old-sub-due` (the same, and the direct debit of that older subscription is due today) and `fallback` (an active fallback transaction).
	 *
	 * [--limit-cycles=<number>]
	 * : Number of payments after which the subscription ends, 0 for no limit.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--first-payment=<status>]
	 * : Mollie status of the first payment: paid, failed, expired or canceled.
	 * ---
	 * default: paid
	 * ---
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function member( $args, $assoc_args ) {
		$this->check_environment();

		$product_key  = $assoc_args['product'] ?? 'plus-month';
		$gateway_key  = $assoc_args['gateway'] ?? 'generic';
		$days_overdue = (int) ( $assoc_args['days-overdue'] ?? 0 );
		$extras       = \array_filter( \explode( ',', $assoc_args['with'] ?? '' ) );

		$with_old_subscription = [] !== \array_intersect( [ 'old-sub', 'old-sub-due' ], $extras );

		$user_id = create_member();

		$result = [];

		// An older subscription in the same group.
		if ( $with_old_subscription ) {
			// In days, the result of `-3 months` depends on the length of the months.
			$old = signup( $user_id, 'premium-month', $gateway_key, \strtotime( '-90 days' ) );

			$result['old_memberpress_subscription_id'] = $old['memberpress_subscription_id'];
			$result['old_pronamic_subscription_id']    = $old['pronamic_subscription_id'];
		}

		/*
		 * The paid period of one month ended `$days_overdue` days ago. The
		 * signup date is derived from that due date and not the other way
		 * around: `-1 month` overflows at the end of a month (on March 31 it
		 * is March 3), which would move the next payment out of the one day
		 * window in which Pronamic Pay creates follow-up payments.
		 */
		$due_date = new DateTimeImmutable( '-' . $days_overdue . ' days', new DateTimeZone( 'UTC' ) );

		$signup_date = $due_date->modify( 'first day of previous month' );
		$signup_date = $signup_date->setDate(
			(int) $signup_date->format( 'Y' ),
			(int) $signup_date->format( 'n' ),
			\min( (int) $due_date->format( 'j' ), (int) $signup_date->format( 't' ) )
		);

		$signup_args = [
			'limit_cycles' => (int) ( $assoc_args['limit-cycles'] ?? 0 ),
			'status'       => $assoc_args['first-payment'] ?? 'paid',
		];

		$result = \array_merge( $result, signup( $user_id, $product_key, $gateway_key, $signup_date->getTimestamp(), $signup_args ) );

		set_due_date( $result['memberpress_subscription_id'], $result['memberpress_transaction_id'], $due_date );

		if ( $with_old_subscription ) {
			/*
			 * Before version 4.11.1 the old subscription could not be
			 * cancelled on payment methods without recurring support, restore
			 * that state: an active subscription without active transactions.
			 */
			$old_subscription = new MeprSubscription( $result['old_memberpress_subscription_id'] );

			$old_subscription->status = MeprSubscription::$active_str;

			$old_subscription->store();

			$old_pronamic_subscription = get_pronamic_subscription( $result['old_memberpress_subscription_id'] );

			if ( null !== $old_pronamic_subscription ) {
				$old_pronamic_subscription->set_status( SubscriptionStatus::ACTIVE );

				// The subscription was never cancelled, so its direct debit still runs.
				if ( \in_array( 'old-sub-due', $extras, true ) ) {
					$old_pronamic_subscription->set_next_payment_date( new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) ) );
				}

				$old_pronamic_subscription->save();
			}
		}

		if ( \in_array( 'fallback', $extras, true ) ) {
			$transaction = new MeprTransaction( $result['memberpress_transaction_id'] );

			$result['fallback_memberpress_transaction_id'] = (int) $transaction->create_fallback_transaction();
		}

		WP_CLI::line( (string) \wp_json_encode( $result ) );
	}

	/**
	 * Sign an existing member up for another recurring membership and complete the first payment.
	 *
	 * Prints the IDs as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID.
	 *
	 * <product>
	 * : Membership key.
	 *
	 * [--gateway=<gateway>]
	 * : Payment method key: generic, ideal or dd-ideal.
	 * ---
	 * default: generic
	 * ---
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function signup( $args, $assoc_args ) {
		$this->check_environment();

		WP_CLI::line( (string) \wp_json_encode( signup( (int) $args[0], $args[1], $assoc_args['gateway'] ?? 'generic', \time() ) ) );
	}

	/**
	 * Give a member a free membership, the way MemberPress does at a free checkout.
	 *
	 * Prints the transaction ID as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID.
	 *
	 * [--product=<product>]
	 * : Membership key.
	 * ---
	 * default: ontdek
	 * ---
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function free( $args, $assoc_args ) {
		$this->check_environment();

		$data = get_data();

		$product = new MeprProduct( $data['products'][ $assoc_args['product'] ?? 'ontdek' ] );

		$transaction = new MeprTransaction();

		$transaction->user_id    = (int) $args[0];
		$transaction->product_id = $product->ID;

		$transaction->store();

		MeprTransaction::create_free_transaction( $transaction, false );

		WP_CLI::line( (string) \wp_json_encode( [ 'memberpress_transaction_id' => (int) $transaction->id ] ) );
	}

	/**
	 * Start the follow-up payment of a subscription, as the Pronamic Pay scheduler does.
	 *
	 * The mock direct debit stays pending. Prints the IDs as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <memberpress-subscription>
	 * : MemberPress subscription ID.
	 *
	 * [--manual]
	 * : Start the payment as the member does on the renewal page of Pronamic Pay, instead of the automatic direct debit. The payment stays open until the member pays.
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function renew( $args, $assoc_args = [] ) {
		$this->check_environment();

		$subscription = get_pronamic_subscription( (int) $args[0] );

		if ( null === $subscription ) {
			WP_CLI::error( 'No Pronamic subscription found for MemberPress subscription ' . $args[0] . '.' );
		}

		$before = \array_map(
			fn( $payment ) => $payment->get_id(),
			$subscription->get_payments()
		);

		if ( isset( $assoc_args['manual'] ) ) {
			/*
			 * The renewal page of Pronamic Pay starts a payment for the
			 * period without the `mollie_sequence_type` meta of a direct
			 * debit, and lets the member choose the payment method.
			 */
			$period = $subscription->get_next_period();

			if ( null === $period ) {
				WP_CLI::error( 'The subscription has no next period.' );
			}

			$payment = $period->new_payment();

			$payment->set_lines( $subscription->get_lines() );
			$payment->set_payment_method( null );

			Plugin::start_payment( $payment );
		} else {
			$controller = new SubscriptionsFollowUpPaymentsController();

			$controller->create_subscription_follow_up_payment( $subscription );
		}

		$subscription->save();

		$new = null;

		foreach ( \get_pronamic_subscription( (int) $subscription->get_id() )->get_payments() as $payment ) {
			if ( ! \in_array( $payment->get_id(), $before, true ) ) {
				$new = $payment;
			}
		}

		if ( null === $new ) {
			WP_CLI::error( 'No follow-up payment was created, the subscription does not meet the requirements (status ' . $subscription->get_status() . ', next payment date ' . ( $subscription->get_next_payment_date()?->format( 'Y-m-d' ) ?? 'none' ) . ').' );
		}

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'pronamic_payment_id'        => (int) $new->get_id(),
					'pronamic_payment_status'    => $new->get_status(),
					'mollie_payment_id'          => $new->get_transaction_id(),
					'memberpress_transaction_id' => (int) $new->get_source_id(),
				]
			)
		);
	}

	/**
	 * Set the status of a mock Mollie payment and update the payment, as the Mollie webhook does.
	 *
	 * Prints the status and the URL a member returns to from Mollie as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <pronamic-payment>
	 * : Pronamic payment ID.
	 *
	 * [--status=<status>]
	 * : Mollie status: paid, failed, expired, canceled, pending or open.
	 * ---
	 * default: paid
	 * ---
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function pay( $args, $assoc_args ) {
		$this->check_environment();

		$payment = \get_pronamic_payment( (int) $args[0] );

		if ( null === $payment ) {
			WP_CLI::error( 'Payment ' . $args[0] . ' not found.' );
		}

		$status = $assoc_args['status'] ?? 'paid';

		if ( ! set_mollie_payment_status( (string) $payment->get_transaction_id(), $status ) ) {
			WP_CLI::error( 'Mock Mollie payment ' . $payment->get_transaction_id() . ' not found.' );
		}

		Plugin::update_payment( $payment, false );

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'pronamic_payment_id'     => (int) $payment->get_id(),
					'pronamic_payment_status' => $payment->get_status(),
					'mollie_payment_status'   => $status,
					'redirect_url'            => $payment->get_return_redirect_url(),
				]
			)
		);
	}

	/**
	 * Let time pass for a member, by moving the MemberPress dates of the member back.
	 *
	 * Pronamic Pay only starts a follow-up payment within a day of the next
	 * payment date, so a direct debit that stays pending for a few days is
	 * simulated by starting the payment first and shifting the dates after.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID.
	 *
	 * [--days=<days>]
	 * : Number of days that pass.
	 * ---
	 * default: 2
	 * ---
	 *
	 * @param array<int, string>    $args       Arguments.
	 * @param array<string, string> $assoc_args Associative arguments.
	 * @return void
	 */
	public function shift( $args, $assoc_args ) {
		global $wpdb;

		$this->check_environment();

		$user_id = (int) $args[0];
		$days    = (int) ( $assoc_args['days'] ?? 2 );

		$transactions = $wpdb->query(
			$wpdb->prepare(
				<<<SQL
				UPDATE
					{$wpdb->prefix}mepr_transactions
				SET
					created_at = DATE_SUB( created_at, INTERVAL %d DAY ),
					expires_at = IF( expires_at = '0000-00-00 00:00:00', expires_at, DATE_SUB( expires_at, INTERVAL %d DAY ) )
				WHERE
					user_id = %d
				SQL,
				$days,
				$days,
				$user_id
			)
		);

		$subscriptions = $wpdb->query(
			$wpdb->prepare(
				<<<SQL
				UPDATE
					{$wpdb->prefix}mepr_subscriptions
				SET
					created_at = DATE_SUB( created_at, INTERVAL %d DAY )
				WHERE
					user_id = %d
				SQL,
				$days,
				$user_id
			)
		);

		WP_CLI::success( \sprintf( '%d days passed for member %d: %d transactions and %d subscriptions moved back.', $days, $user_id, $transactions, $subscriptions ) );
	}

	/**
	 * Run the MemberPress job that sends the events of expired transactions.
	 *
	 * MemberPress handles a transaction 12 hours after it expired, this is
	 * what creates the fallback transaction of a group.
	 *
	 * @subcommand expire-events
	 * @return void
	 */
	public function expire_events() {
		$this->check_environment();

		$expired = MeprTransaction::get_expired_txns();

		WP_CLI::log( \sprintf( 'Sending events for %d expired transactions…', \count( $expired ) ) );

		$number = 0;

		foreach ( $expired as $row ) {
			++$number;

			WP_CLI::log( \sprintf( '[%d/%d] Transaction %d (subscription status %s): expired event sent', $number, \count( $expired ), $row->id, $row->sub_status ) );
		}

		( new MeprTransactionsCtrl() )->send_expired_txn_events();

		WP_CLI::success( \sprintf( 'Events sent for %d expired transactions.', \count( $expired ) ) );
	}

	/**
	 * Cancel a MemberPress subscription, as the account page does.
	 *
	 * ## OPTIONS
	 *
	 * <memberpress-subscription>
	 * : MemberPress subscription ID.
	 *
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function cancel( $args ) {
		$this->check_environment();

		$subscription = new MeprSubscription( (int) $args[0] );

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'can_cancel' => $subscription->can( 'cancel-subscriptions' ),
					'result'     => $subscription->cancel(),
				]
			)
		);
	}

	/**
	 * Pause a MemberPress subscription, as the account page does.
	 *
	 * ## OPTIONS
	 *
	 * <memberpress-subscription>
	 * : MemberPress subscription ID.
	 *
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function pause( $args ) {
		$this->check_environment();

		$subscription = new MeprSubscription( (int) $args[0] );

		$can_pause = $subscription->can( 'suspend-subscriptions' );

		$subscription->suspend();

		$subscription = new MeprSubscription( (int) $args[0] );

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'can_pause' => $can_pause,
					'status'    => $subscription->status,
				]
			)
		);
	}

	/**
	 * Resume a paused MemberPress subscription, as the account page does.
	 *
	 * ## OPTIONS
	 *
	 * <memberpress-subscription>
	 * : MemberPress subscription ID.
	 *
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function resume( $args ) {
		$this->check_environment();

		$subscription = new MeprSubscription( (int) $args[0] );

		$can_resume = $subscription->can( 'resume-subscriptions' );

		$subscription->resume();

		$subscription = new MeprSubscription( (int) $args[0] );

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'can_resume' => $can_resume,
					'status'     => $subscription->status,
				]
			)
		);
	}

	/**
	 * Refund a MemberPress transaction, as the refund button in the MemberPress admin does.
	 *
	 * ## OPTIONS
	 *
	 * <memberpress-transaction>
	 * : MemberPress transaction ID.
	 *
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function refund( $args ) {
		$this->check_environment();

		$transaction = new MeprTransaction( (int) $args[0] );

		$can_refund = $transaction->can( 'process-refunds' );

		$transaction->refund();

		$transaction = new MeprTransaction( (int) $args[0] );

		WP_CLI::line(
			(string) \wp_json_encode(
				[
					'can_refund'  => $can_refund,
					'status'      => $transaction->status,
					'refunded_at' => $transaction->refunded_at,
				]
			)
		);
	}

	/**
	 * Print the state of a member as JSON.
	 *
	 * ## OPTIONS
	 *
	 * <user>
	 * : User ID.
	 *
	 * @param array<int, string> $args Arguments.
	 * @return void
	 */
	public function state( $args ) {
		$this->check_environment();

		WP_CLI::line( (string) \wp_json_encode( get_state( (int) $args[0] ), \JSON_PRETTY_PRINT ) );
	}

	/**
	 * Remove everything the seed and the scenarios created.
	 *
	 * @return void
	 */
	public function clean() {
		global $wpdb;

		$user_ids = \array_map(
			intval( ... ),
			\get_users(
				[
					'meta_key' => '_pronamic_pay_memberpress_e2e', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'fields'   => 'ID',
				]
			)
		);

		WP_CLI::log( \sprintf( 'Removing %d members…', \count( $user_ids ) ) );

		require_once \ABSPATH . 'wp-admin/includes/user.php';

		$number = 0;

		foreach ( $user_ids as $user_id ) {
			++$number;

			$subscription_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mepr_subscriptions WHERE user_id = %d", $user_id ) );
			$transaction_ids  = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$wpdb->prefix}mepr_transactions WHERE user_id = %d", $user_id ) );

			$posts = 0;

			foreach ( $subscription_ids as $subscription_id ) {
				foreach ( \get_pronamic_subscriptions_by_source( 'memberpress_subscription', (string) $subscription_id ) as $subscription ) {
					foreach ( $subscription->get_payments() as $payment ) {
						\wp_delete_post( (int) $payment->get_id(), true );

						++$posts;
					}

					\wp_delete_post( (int) $subscription->get_id(), true );

					++$posts;
				}
			}

			foreach ( $transaction_ids as $transaction_id ) {
				foreach ( \get_pronamic_payments_by_source( 'memberpress_transaction', (string) $transaction_id ) as $payment ) {
					\wp_delete_post( (int) $payment->get_id(), true );

					++$posts;
				}
			}

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mepr_events WHERE ( evt_id_type = 'users' AND evt_id = %d )", $user_id ) );

			foreach ( $subscription_ids as $subscription_id ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mepr_events WHERE evt_id_type = 'subscriptions' AND evt_id = %d", $subscription_id ) );
			}

			foreach ( $transaction_ids as $transaction_id ) {
				$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mepr_events WHERE evt_id_type = 'transactions' AND evt_id = %d", $transaction_id ) );
			}

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mepr_transactions WHERE user_id = %d", $user_id ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mepr_subscriptions WHERE user_id = %d", $user_id ) );
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->prefix}mepr_members WHERE user_id = %d", $user_id ) );

			$name = \get_userdata( $user_id )->display_name;

			\wp_delete_user( $user_id );

			WP_CLI::log( \sprintf( '[%d/%d] Member %d (%s): removed, with %d subscriptions, %d transactions and %d payment and subscription posts', $number, \count( $user_ids ), $user_id, $name, \count( $subscription_ids ), \count( $transaction_ids ), $posts ) );
		}

		// Base data.
		$data = get_data();

		foreach ( [ 'products', 'groups' ] as $type ) {
			foreach ( $data[ $type ] ?? [] as $key => $post_id ) {
				\wp_delete_post( (int) $post_id, true );

				WP_CLI::log( \sprintf( 'Post %d (%s %s): removed', $post_id, $type, $key ) );
			}
		}

		foreach ( [ 'config_id', 'live_config_id' ] as $key ) {
			if ( ! empty( $data[ $key ] ) ) {
				\wp_delete_post( (int) $data[ $key ], true );

				WP_CLI::log( \sprintf( 'Gateway configuration %d: removed', $data[ $key ] ) );
			}
		}

		if ( \class_exists( 'MeprOptions' ) ) {
			$options = \MeprOptions::fetch();

			foreach ( $data['gateways'] ?? [] as $gateway_id ) {
				unset( $options->integrations[ $gateway_id ] );

				WP_CLI::log( \sprintf( 'Payment method %s: removed', $gateway_id ) );
			}

			$options->store( false );
		}

		// Mock Mollie customers in the tables of the Mollie gateway.
		$customers = $wpdb->query(
			<<<SQL
			DELETE
				customer,
				customer_user
			FROM
				{$wpdb->prefix}pronamic_pay_mollie_customers AS customer
					LEFT JOIN
				{$wpdb->prefix}pronamic_pay_mollie_customer_users AS customer_user
						ON customer_user.customer_id = customer.id
			WHERE
				customer.mollie_id LIKE 'cst_e2e%'
			SQL
		);

		WP_CLI::log( \sprintf( 'Mock Mollie customers: %d rows removed', $customers ) );

		\delete_option( 'pronamic_pay_memberpress_e2e' );
		\delete_option( 'pronamic_pay_memberpress_e2e_mollie' );
		\delete_option( 'pronamic_pay_memberpress_e2e_mails' );
		\delete_option( 'pronamic_pay_memberpress_e2e_user_number' );

		WP_CLI::success( \sprintf( '%d members and the base data removed.', \count( $user_ids ) ) );
	}
}
