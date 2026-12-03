<?php
/**
 * Test data.
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress\E2E
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\E2E;

use MeprGroup;
use MeprOptions;
use MeprProduct;
use MeprSubscription;
use MeprTransaction;
use MeprUser;
use MeprUtils;
use Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways\Gateway;
use Pronamic\WordPress\Pay\Extensions\MemberPress\Pronamic;
use Pronamic\WordPress\Pay\Plugin;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;

/**
 * Get the IDs of the seeded base data.
 *
 * @return array<string, mixed>
 */
function get_data() {
	$data = \get_option( 'pronamic_pay_memberpress_e2e', [] );

	return \is_array( $data ) ? $data : [];
}

/**
 * MemberPress payment methods to seed, by key.
 *
 * @return array<string, array{id: string, gateway: string, label: string}>
 */
function get_gateway_definitions() {
	return [
		'generic'  => [
			'id'      => 'e2e-generic',
			'gateway' => 'MeprPronamicGateway',
			'label'   => 'Pronamic (generic)',
		],
		'ideal'    => [
			'id'      => 'e2e-ideal',
			'gateway' => 'MeprIDealGateway',
			'label'   => 'iDEAL',
		],
		'dd-ideal' => [
			'id'      => 'e2e-dd-ideal',
			'gateway' => 'MeprDirectDebitIDealGateway',
			'label'   => 'Direct debit (mandate via iDEAL)',
		],
	];
}

/**
 * Memberships to seed, by key.
 *
 * @return array<string, array{title: string, price: float, period: int, period_type: string, group: string, order: int}>
 */
function get_product_definitions() {
	return [
		'ontdek'        => [
			'title'       => 'Ontdek',
			'price'       => 0.00,
			'period'      => 1,
			'period_type' => 'lifetime',
			'group'       => 'membership',
			'order'       => 0,
		],
		'plus-month'    => [
			'title'       => 'Plus (maand)',
			'price'       => 3.99,
			'period'      => 1,
			'period_type' => 'months',
			'group'       => 'membership',
			'order'       => 1,
		],
		'plus-year'     => [
			'title'       => 'Plus (jaar)',
			'price'       => 39.00,
			'period'      => 1,
			'period_type' => 'years',
			'group'       => 'membership',
			'order'       => 2,
		],
		'premium-month' => [
			'title'       => 'Premium (maand)',
			'price'       => 7.99,
			'period'      => 1,
			'period_type' => 'months',
			'group'       => 'membership',
			'order'       => 3,
		],
		'newsletter'    => [
			'title'       => 'Nieuwsbrief extra (maand)',
			'price'       => 1.99,
			'period'      => 1,
			'period_type' => 'months',
			'group'       => 'standalone',
			'order'       => 0,
		],
		'once'          => [
			'title'       => 'Cursus (eenmalig)',
			'price'       => 9.95,
			'period'      => 1,
			'period_type' => 'lifetime',
			'group'       => 'standalone',
			'order'       => 1,
		],
	];
}

/**
 * Seed the base data: gateway configuration, payment methods, memberships and groups.
 *
 * @param callable $log Logger, receives a message.
 * @return array<string, mixed>
 */
function seed_base( $log ) {
	$data = get_data();

	// Gateway configuration.
	if ( empty( $data['config_id'] ) || 'publish' !== \get_post_status( $data['config_id'] ) ) {
		$data['config_id'] = \wp_insert_post(
			[
				'post_type'   => 'pronamic_gateway',
				'post_status' => 'publish',
				'post_title'  => 'Mollie (E2E mock)',
				'meta_input'  => [
					'_pronamic_gateway_id'             => 'mollie',
					'_pronamic_gateway_mollie_api_key' => 'test_e2eMockKeyNotARealMollieKey00',
				],
			]
		);

		$log( \sprintf( 'Gateway configuration %d (Mollie (E2E mock)): added', $data['config_id'] ) );
	} else {
		$log( \sprintf( 'Gateway configuration %d (Mollie (E2E mock)): skipped, exists', $data['config_id'] ) );
	}

	// MemberPress payment methods.
	$options = MeprOptions::fetch();

	foreach ( get_gateway_definitions() as $key => $definition ) {
		$exists = isset( $options->integrations[ $definition['id'] ] );

		$options->integrations[ $definition['id'] ] = [
			'id'        => $definition['id'],
			'gateway'   => $definition['gateway'],
			'label'     => $definition['label'],
			'use_label' => true,
			'use_icon'  => true,
			'use_desc'  => true,
			'desc'      => '',
			'config_id' => (string) $data['config_id'],
			'saved'     => true,
		];

		$data['gateways'][ $key ] = $definition['id'];

		$log( \sprintf( 'Payment method %s (%s): %s', $definition['id'], $definition['label'], $exists ? 'updated' : 'added' ) );
	}

	// The pause and resume links on the account page.
	$options->allow_suspend_subs = true;

	$options->store( false );

	$options->payment_methods( true, true );

	$log( 'Option allow pausing subscriptions: on' );

	// Groups.
	$groups = [
		'membership' => 'Lidmaatschap',
		'standalone' => 'Los',
	];

	foreach ( $groups as $key => $title ) {
		if ( ! empty( $data['groups'][ $key ] ) && 'publish' === \get_post_status( $data['groups'][ $key ] ) ) {
			$log( \sprintf( 'Group %d (%s): skipped, exists', $data['groups'][ $key ], $title ) );

			continue;
		}

		$group = new MeprGroup();

		$group->post_title      = $title;
		$group->post_status     = 'publish';
		$group->is_upgrade_path = 'membership' === $key;

		$data['groups'][ $key ] = $group->store();

		$log( \sprintf( 'Group %d (%s): added', $data['groups'][ $key ], $title ) );
	}

	// Memberships.
	foreach ( get_product_definitions() as $key => $definition ) {
		if ( ! empty( $data['products'][ $key ] ) && 'publish' === \get_post_status( $data['products'][ $key ] ) ) {
			$log( \sprintf( 'Membership %d (%s): skipped, exists', $data['products'][ $key ], $definition['title'] ) );

			continue;
		}

		$product = new MeprProduct();

		$product->post_title  = $definition['title'];
		$product->post_status = 'publish';
		$product->price       = $definition['price'];
		$product->period      = $definition['period'];
		$product->period_type = $definition['period_type'];
		$product->group_id    = $data['groups'][ $definition['group'] ];
		$product->group_order = $definition['order'];

		$data['products'][ $key ] = $product->store();

		$log( \sprintf( 'Membership %d (%s): added', $data['products'][ $key ], $definition['title'] ) );
	}

	// Fallback membership of the group with the upgrade path.
	$group = new MeprGroup( $data['groups']['membership'] );

	$group->is_upgrade_path     = true;
	$group->fallback_membership = $data['products']['ontdek'];

	$group->store();

	$log( \sprintf( 'Group %d (Lidmaatschap): upgrade path on, fallback membership %d (Ontdek)', $group->ID, $data['products']['ontdek'] ) );

	\update_option( 'pronamic_pay_memberpress_e2e', $data, false );

	return $data;
}

/**
 * MemberPress payment methods with a real Mollie test API key, by key.
 *
 * @return array<string, array{id: string, gateway: string, label: string}>
 */
function get_live_gateway_definitions() {
	return [
		'live-generic'    => [
			'id'      => 'e2e-live-generic',
			'gateway' => 'MeprPronamicGateway',
			'label'   => 'Mollie test: Pronamic (generic)',
		],
		'live-ideal'      => [
			'id'      => 'e2e-live-ideal',
			'gateway' => 'MeprIDealGateway',
			'label'   => 'Mollie test: iDEAL',
		],
		'live-dd-ideal'   => [
			'id'      => 'e2e-live-dd-ideal',
			'gateway' => 'MeprDirectDebitIDealGateway',
			'label'   => 'Mollie test: Direct debit (mandate via iDEAL)',
		],
		'live-creditcard' => [
			'id'      => 'e2e-live-creditcard',
			'gateway' => 'MeprCreditCardGateway',
			'label'   => 'Mollie test: Credit card',
		],
	];
}

/**
 * Seed a gateway configuration with a real Mollie test API key and its payment methods.
 *
 * The payments of these payment methods go to the Mollie test mode, the
 * Mollie mock only answers the requests with the API key of the mock
 * configuration.
 *
 * @param string   $api_key Mollie test API key.
 * @param callable $log     Logger, receives a message.
 * @return array<string, mixed>
 */
function seed_mollie( $api_key, $log ) {
	$data = get_data();

	// Gateway configuration.
	$config_exists = ! empty( $data['live_config_id'] ) && 'publish' === \get_post_status( $data['live_config_id'] );

	if ( ! $config_exists ) {
		$data['live_config_id'] = \wp_insert_post(
			[
				'post_type'   => 'pronamic_gateway',
				'post_status' => 'publish',
				'post_title'  => 'Mollie (E2E test mode)',
				'meta_input'  => [
					'_pronamic_gateway_id' => 'mollie',
				],
			]
		);
	}

	\update_post_meta( $data['live_config_id'], '_pronamic_gateway_mollie_api_key', $api_key );

	$log( \sprintf( 'Gateway configuration %d (Mollie (E2E test mode)): %s, API key %s…', $data['live_config_id'], $config_exists ? 'updated' : 'added', \substr( $api_key, 0, 8 ) ) );

	// MemberPress payment methods.
	$options = MeprOptions::fetch();

	foreach ( get_live_gateway_definitions() as $key => $definition ) {
		$exists = isset( $options->integrations[ $definition['id'] ] );

		$options->integrations[ $definition['id'] ] = [
			'id'        => $definition['id'],
			'gateway'   => $definition['gateway'],
			'label'     => $definition['label'],
			'use_label' => true,
			'use_icon'  => true,
			'use_desc'  => true,
			'desc'      => '',
			'config_id' => (string) $data['live_config_id'],
			'saved'     => true,
		];

		$data['gateways'][ $key ] = $definition['id'];

		$log( \sprintf( 'Payment method %s (%s): %s', $definition['id'], $definition['label'], $exists ? 'updated' : 'added' ) );
	}

	$options->store( false );

	$options->payment_methods( true, true );

	\update_option( 'pronamic_pay_memberpress_e2e', $data, false );

	return $data;
}

/**
 * Create a fictitious member.
 *
 * @return int User ID.
 * @throws \Exception Throws exception if the user can not be created.
 */
function create_member() {
	$first_names = [ 'Anna', 'Bram', 'Carla', 'Daan', 'Els', 'Frank', 'Greet', 'Henk', 'Ineke', 'Jan', 'Karin', 'Lars', 'Marja', 'Niek', 'Olga', 'Piet', 'Ria', 'Sjoerd', 'Truus', 'Wim' ];
	$last_names  = [ 'de Vries', 'Jansen', 'Bakker', 'Visser', 'Smit', 'Meijer', 'de Boer', 'Mulder', 'Bos', 'Vos', 'Peters', 'Hendriks', 'Dekker', 'Brouwer', 'van Dijk' ];

	$number = (int) \get_option( 'pronamic_pay_memberpress_e2e_user_number', 0 ) + 1;

	\update_option( 'pronamic_pay_memberpress_e2e_user_number', $number, false );

	$first_name = $first_names[ $number % \count( $first_names ) ];
	$last_name  = $last_names[ ( $number * 7 ) % \count( $last_names ) ];

	$user_id = \wp_insert_user(
		[
			'user_login'   => 'e2e-lid-' . $number,
			'user_pass'    => 'password',
			'user_email'   => 'e2e-lid-' . $number . '@example.com',
			'first_name'   => $first_name,
			'last_name'    => $last_name,
			'display_name' => $first_name . ' ' . $last_name,
			'role'         => 'subscriber',
		]
	);

	if ( \is_wp_error( $user_id ) ) {
		throw new \Exception( \esc_html( $user_id->get_error_message() ) );
	}

	\update_user_meta( $user_id, '_pronamic_pay_memberpress_e2e', '1' );

	return $user_id;
}

/**
 * Get the Pronamic subscription of a MemberPress subscription.
 *
 * @param int $memberpress_subscription_id MemberPress subscription ID.
 * @return Subscription|null
 */
function get_pronamic_subscription( $memberpress_subscription_id ) {
	$subscriptions = \get_pronamic_subscriptions_by_source( 'memberpress_subscription', (string) $memberpress_subscription_id );

	$subscription = \reset( $subscriptions );

	return $subscription instanceof Subscription ? $subscription : null;
}

/**
 * Sign a user up for a recurring membership and complete the first payment.
 *
 * This follows what `Gateway::process_payment()` does at checkout, without
 * the redirect to the payment provider, and then marks the mock payment as
 * paid, which runs the normal status update of the integration.
 *
 * @param int                  $user_id     User ID.
 * @param string               $product_key Membership key, see `get_product_definitions()`.
 * @param string               $gateway_key Payment method key, see `get_gateway_definitions()`.
 * @param int                  $timestamp   Signup timestamp, in the past to get a subscription that is due.
 * @param array<string, mixed> $args        Arguments: `status`, the Mollie status of the first payment (default `paid`), and `limit_cycles`, the number of payments after which the subscription ends.
 * @return array<string, int|string|null>
 * @throws \Exception Throws exception if the base data is missing.
 */
function signup( $user_id, $product_key, $gateway_key, $timestamp, $args = [] ) {
	$data = get_data();

	if ( empty( $data['products'][ $product_key ] ) || empty( $data['gateways'][ $gateway_key ] ) ) {
		throw new \Exception( 'Unknown membership or payment method, run the seed command first.' );
	}

	$options = MeprOptions::fetch();

	$memberpress_gateway = $options->payment_method( $data['gateways'][ $gateway_key ] );

	if ( ! $memberpress_gateway instanceof Gateway ) {
		throw new \Exception( 'The payment method is not a Pronamic gateway.' );
	}

	$product = new MeprProduct( $data['products'][ $product_key ] );

	$created_at = MeprUtils::ts_to_mysql_date( $timestamp );

	// MemberPress subscription.
	$memberpress_subscription = new MeprSubscription();

	$memberpress_subscription->user_id     = $user_id;
	$memberpress_subscription->product_id  = $product->ID;
	$memberpress_subscription->gateway     = $memberpress_gateway->id;
	$memberpress_subscription->price       = $product->price;
	$memberpress_subscription->total       = $product->price;
	$memberpress_subscription->period      = $product->period;
	$memberpress_subscription->period_type = $product->period_type;
	$memberpress_subscription->status      = MeprSubscription::$pending_str;
	$memberpress_subscription->created_at  = $created_at;

	$limit_cycles = (int) ( $args['limit_cycles'] ?? 0 );

	if ( $limit_cycles > 0 ) {
		$memberpress_subscription->limit_cycles        = true;
		$memberpress_subscription->limit_cycles_num    = $limit_cycles;
		$memberpress_subscription->limit_cycles_action = 'expire';
	}

	$memberpress_subscription->store();

	// MemberPress transaction.
	$memberpress_transaction = new MeprTransaction();

	$memberpress_transaction->user_id         = $user_id;
	$memberpress_transaction->product_id      = $product->ID;
	$memberpress_transaction->subscription_id = $memberpress_subscription->id;
	$memberpress_transaction->gateway         = $memberpress_gateway->id;
	$memberpress_transaction->status          = MeprTransaction::$pending_str;
	$memberpress_transaction->created_at      = $created_at;
	$memberpress_transaction->expires_at      = MeprUtils::ts_to_mysql_date( $memberpress_subscription->get_expires_at( $timestamp ), 'Y-m-d 23:59:59' );

	$memberpress_transaction->set_gross( $product->price );

	$memberpress_transaction->store();

	// Pronamic payment, as in `Gateway::process_payment()`.
	$payment = Pronamic::get_payment( $memberpress_transaction );

	$payment->config_id = (int) $data['config_id'];

	$payment->set_payment_method( $memberpress_gateway->get_payment_method() );

	$payment = Plugin::start_payment( $payment );

	// The member pays at Mollie, or does not.
	set_mollie_payment_status( (string) $payment->get_transaction_id(), (string) ( $args['status'] ?? 'paid' ) );

	Plugin::update_payment( $payment, false );

	$pronamic_subscription = get_pronamic_subscription( $memberpress_subscription->id );

	return [
		'user_id'                     => $user_id,
		'memberpress_subscription_id' => (int) $memberpress_subscription->id,
		'memberpress_transaction_id'  => (int) $memberpress_transaction->id,
		'pronamic_payment_id'         => (int) $payment->get_id(),
		'pronamic_subscription_id'    => null === $pronamic_subscription ? null : (int) $pronamic_subscription->get_id(),
		'mollie_payment_id'           => $payment->get_transaction_id(),
		'pronamic_payment_status'     => $payment->get_status(),
		'redirect_url'                => $payment->get_return_redirect_url(),
	];
}

/**
 * Set the date on which the paid period of a signup ends and the next payment is due.
 *
 * A signup date plus one month is not always the intended due date: the
 * months differ in length and MemberPress and Pronamic Pay each calculate the
 * end of the period in their own way.
 *
 * @param int                $memberpress_subscription_id MemberPress subscription ID.
 * @param int                $memberpress_transaction_id  MemberPress transaction ID.
 * @param \DateTimeImmutable $due_date                    Due date.
 * @return void
 */
function set_due_date( $memberpress_subscription_id, $memberpress_transaction_id, $due_date ) {
	$memberpress_transaction = new MeprTransaction( $memberpress_transaction_id );

	$memberpress_transaction->expires_at = $due_date->format( 'Y-m-d 23:59:59' );

	$memberpress_transaction->store();

	$pronamic_subscription = get_pronamic_subscription( $memberpress_subscription_id );

	if ( null !== $pronamic_subscription ) {
		$pronamic_subscription->set_next_payment_date( $due_date );

		$pronamic_subscription->save();
	}
}

/**
 * Get the state of a member: everything the tests assert on.
 *
 * @param int $user_id User ID.
 * @return array<string, mixed>
 */
function get_state( $user_id ) {
	global $wpdb;

	$user = new MeprUser( $user_id );

	// Active memberships.
	$active = [];

	foreach ( $user->active_product_subscriptions( 'products', true ) as $product ) {
		$active[] = $product->post_title;
	}

	\sort( $active );

	// MemberPress subscriptions.
	$subscriptions = $wpdb->get_results(
		$wpdb->prepare(
			<<<SQL
			SELECT
				subscription.id,
				product.post_title AS membership,
				subscription.status,
				subscription.gateway,
				subscription.created_at
			FROM
				{$wpdb->prefix}mepr_subscriptions AS subscription
					LEFT JOIN
				$wpdb->posts AS product
						ON product.ID = subscription.product_id
			WHERE
				subscription.user_id = %d
			ORDER BY
				subscription.id
			SQL,
			$user_id
		),
		ARRAY_A
	);

	// MemberPress transactions.
	$transactions = $wpdb->get_results(
		$wpdb->prepare(
			<<<SQL
			SELECT
				transaction.id,
				transaction.subscription_id,
				product.post_title AS membership,
				transaction.status,
				transaction.txn_type,
				transaction.gateway,
				transaction.trans_num,
				transaction.total,
				transaction.created_at,
				transaction.expires_at
			FROM
				{$wpdb->prefix}mepr_transactions AS transaction
					LEFT JOIN
				$wpdb->posts AS product
						ON product.ID = transaction.product_id
			WHERE
				transaction.user_id = %d
			ORDER BY
				transaction.id
			SQL,
			$user_id
		),
		ARRAY_A
	);

	$subscription_ids = \array_map( intval( ... ), \wp_list_pluck( $subscriptions, 'id' ) );
	$transaction_ids  = \array_map( intval( ... ), \wp_list_pluck( $transactions, 'id' ) );

	// MemberPress events.
	$subscription_ids_sql = \implode( ',', [] === $subscription_ids ? [ 0 ] : $subscription_ids );
	$transaction_ids_sql  = \implode( ',', [] === $transaction_ids ? [ 0 ] : $transaction_ids );

	// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- The lists contain integers only.
	$events = $wpdb->get_results(
		$wpdb->prepare(
			<<<SQL
			SELECT
				id,
				event,
				evt_id_type,
				evt_id,
				created_at
			FROM
				{$wpdb->prefix}mepr_events
			WHERE
				( evt_id_type = 'users' AND evt_id = %d )
					OR
				( evt_id_type = 'subscriptions' AND evt_id IN ( $subscription_ids_sql ) )
					OR
				( evt_id_type = 'transactions' AND evt_id IN ( $transaction_ids_sql ) )
			ORDER BY
				id
			SQL,
			$user_id
		),
		ARRAY_A
	);
	// phpcs:enable

	// Pronamic subscriptions and payments.
	$pronamic_subscriptions = [];

	foreach ( $subscription_ids as $subscription_id ) {
		foreach ( \get_pronamic_subscriptions_by_source( 'memberpress_subscription', (string) $subscription_id ) as $subscription ) {
			$next_payment_date = $subscription->get_next_payment_date();

			$pronamic_subscriptions[] = [
				'id'                          => (int) $subscription->get_id(),
				'memberpress_subscription_id' => $subscription_id,
				'status'                      => $subscription->get_status(),
				'payment_method'              => $subscription->get_payment_method(),
				'next_payment_date'           => $next_payment_date?->format( 'Y-m-d' ),
				'mollie_mandate_id'           => $subscription->get_meta( 'mollie_mandate_id' ),
				'cancel_url'                  => $subscription->get_cancel_url(),
				'notes'                       => get_notes( (int) $subscription->get_id() ),
			];
		}
	}

	$pronamic_payments = [];

	foreach ( $transaction_ids as $transaction_id ) {
		foreach ( \get_pronamic_payments_by_source( 'memberpress_transaction', (string) $transaction_id ) as $payment ) {
			$pronamic_payments[] = [
				'id'                         => (int) $payment->get_id(),
				'memberpress_transaction_id' => $transaction_id,
				'status'                     => $payment->get_status(),
				'payment_method'             => $payment->get_payment_method(),
				'transaction_id'             => $payment->get_transaction_id(),
				'notes'                      => get_notes( (int) $payment->get_id() ),
			];
		}
	}

	// Emails.
	$user_email = (string) \get_userdata( $user_id )->user_email;

	$mails = \array_values(
		\array_filter(
			get_mails(),
			fn( $mail ) => \in_array( $user_email, $mail['to'], true )
		)
	);

	return [
		'user_id'                   => $user_id,
		'user_email'                => $user_email,
		'active_memberships'        => $active,
		'memberpress_subscriptions' => $subscriptions,
		'memberpress_transactions'  => $transactions,
		'memberpress_events'        => $events,
		'pronamic_subscriptions'    => $pronamic_subscriptions,
		'pronamic_payments'         => $pronamic_payments,
		'mails'                     => $mails,
		'mollie_unhandled_requests' => get_mollie_store()['unhandled'],
	];
}

/**
 * Get the notes of a payment or subscription.
 *
 * @param int $post_id Post ID.
 * @return array<int, string>
 */
function get_notes( $post_id ) {
	global $wpdb;

	$notes = $wpdb->get_col(
		$wpdb->prepare(
			<<<SQL
			SELECT
				comment_content
			FROM
				$wpdb->comments
			WHERE
				comment_post_ID = %d
			ORDER BY
				comment_ID
			SQL,
			$post_id
		)
	);

	return \array_map( wp_strip_all_tags( ... ), $notes );
}
