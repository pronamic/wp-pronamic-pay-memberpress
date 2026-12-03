<?php
/**
 * Extension test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress;

use MeprArtificialGateway;
use MeprGroup;
use MeprOptions;
use MeprProduct;
use MeprSubscription;
use MeprTransaction;
use MeprUtils;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Extension test
 */
class ExtensionTest extends TestCase {
	/**
	 * Class names of the MemberPress emails that were sent in a test.
	 *
	 * @var string[]
	 */
	private $emails = [];

	/**
	 * Set up, with a Pronamic payment method in MemberPress.
	 */
	public function set_up() {
		parent::set_up();

		$mepr_options = MeprOptions::fetch();

		$mepr_options->integrations['pronamic-test'] = [
			'id'      => 'pronamic-test',
			'gateway' => 'MeprPronamicGateway',
		];

		$mepr_options->payment_methods( true, true );

		$this->emails = [];

		\add_action( 'mepr_email_sent', [ $this, 'remember_email' ] );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		\remove_action( 'mepr_email_sent', [ $this, 'remember_email' ] );

		$mepr_options = MeprOptions::fetch();

		unset( $mepr_options->integrations['pronamic-test'], $mepr_options->integrations['offline-test'] );

		$mepr_options->payment_methods( true, true );

		// MemberPress leaves its flag behind after an upgrade or downgrade, a test sets a flag.
		unset( $_REQUEST['expire'], $_REQUEST['silent'] );

		parent::tear_down();
	}

	/**
	 * Remember a MemberPress email that was sent.
	 *
	 * @param object $email MemberPress email.
	 * @return void
	 */
	public function remember_email( $email ) {
		$this->emails[] = $email::class;
	}

	/**
	 * Create a stored membership.
	 *
	 * @param int $group_id MemberPress group ID.
	 * @return MeprProduct
	 */
	private function create_memberpress_product( $group_id = 0 ) {
		$product = new MeprProduct();

		$product->post_title  = 'Membership';
		$product->price       = 10.00;
		$product->period      = 1;
		$product->period_type = 'months';
		$product->group_id    = $group_id;

		$product->store();

		return $product;
	}

	/**
	 * Create a stored active MemberPress subscription with a paid period.
	 *
	 * @param string           $gateway MemberPress payment method ID.
	 * @param MeprProduct|null $product Membership.
	 * @return MeprSubscription
	 */
	private function create_memberpress_subscription( $gateway = 'pronamic-test', $product = null ) {
		$product ??= $this->create_memberpress_product();

		$memberpress_subscription = new MeprSubscription();

		$memberpress_subscription->user_id    = 1;
		$memberpress_subscription->product_id = $product->ID;
		$memberpress_subscription->price      = 10.00;
		$memberpress_subscription->total      = 10.00;
		$memberpress_subscription->gateway    = $gateway;
		$memberpress_subscription->status     = MeprSubscription::$active_str;

		$memberpress_subscription->store();

		$memberpress_transaction = new MeprTransaction();

		$memberpress_transaction->user_id         = 1;
		$memberpress_transaction->product_id      = $product->ID;
		$memberpress_transaction->subscription_id = $memberpress_subscription->id;
		$memberpress_transaction->gateway         = $gateway;
		$memberpress_transaction->status          = MeprTransaction::$complete_str;
		$memberpress_transaction->expires_at      = MeprUtils::ts_to_mysql_date( \time() + MeprUtils::days( 30 ) );

		$memberpress_transaction->store();

		return $memberpress_subscription;
	}

	/**
	 * Create a stored active Pronamic subscription for a MemberPress
	 * subscription.
	 *
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @return Subscription
	 */
	private function create_pronamic_subscription( MeprSubscription $memberpress_subscription ) {
		$pronamic_subscription = new Subscription();

		$pronamic_subscription->set_source( 'memberpress_subscription' );
		$pronamic_subscription->set_source_id( (string) $memberpress_subscription->id );
		$pronamic_subscription->set_status( SubscriptionStatus::ACTIVE );

		$pronamic_subscription->save();

		return $pronamic_subscription;
	}

	/**
	 * Test that a Pronamic subscription that is cancelled, as the cancel
	 * page of Pronamic Pay does, cancels the MemberPress subscription and
	 * sends the cancellation notices once.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Subscriptions/SubscriptionsModule.php#L308-L325
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/91
	 */
	public function test_pronamic_subscription_cancelled() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$pronamic_subscription->set_status( SubscriptionStatus::CANCELLED );

		$pronamic_subscription->save();

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( [ 'MeprUserCancelledSubEmail', 'MeprAdminCancelledSubEmail' ], $this->emails );
	}

	/**
	 * Test that a Pronamic subscription that is cancelled with the `silent`
	 * flag of MemberPress in the request, as a member can add to the URL of
	 * the cancel page of Pronamic Pay, sends the cancellation notices.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L789-L801
	 */
	public function test_pronamic_subscription_cancelled_with_silent_flag() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$_REQUEST['silent'] = '1';

		$pronamic_subscription->set_status( SubscriptionStatus::CANCELLED );

		$pronamic_subscription->save();

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( [ 'MeprUserCancelledSubEmail', 'MeprAdminCancelledSubEmail' ], $this->emails );
	}

	/**
	 * Test that a Pronamic subscription that is cancelled with the `expire`
	 * flag of MemberPress in the request, as a member can add to the URL of
	 * the cancel page of Pronamic Pay, is a plain cancellation: the action
	 * for the limit of payment cycles, here lifetime access, does not run.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L789-L801
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L1505-L1524
	 */
	public function test_pronamic_subscription_cancelled_with_expire_flag() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$memberpress_subscription->limit_cycles        = true;
		$memberpress_subscription->limit_cycles_num    = 1;
		$memberpress_subscription->limit_cycles_action = 'lifetime';

		$memberpress_subscription->store();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$_REQUEST['expire'] = '1';

		$pronamic_subscription->set_status( SubscriptionStatus::CANCELLED );

		$pronamic_subscription->save();

		$memberpress_subscription = new MeprSubscription( $memberpress_subscription->id );

		$this->assertSame( MeprSubscription::$cancelled_str, $memberpress_subscription->status );
		$this->assertNotSame( MeprUtils::db_lifetime(), $memberpress_subscription->latest_txn()->expires_at );
	}

	/**
	 * Test that a Pronamic subscription that is cancelled leaves a
	 * MemberPress subscription with a payment method of another gateway
	 * alone. The offline gateway of MemberPress does record cancellations,
	 * other than the built-in payment methods of MemberPress.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprArtificialGateway.php#L532-L562
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseStaticGateway.php#L268-L270
	 */
	public function test_pronamic_subscription_cancelled_other_gateway() {
		$mepr_options = MeprOptions::fetch();

		$mepr_options->integrations['offline-test'] = [
			'id'      => 'offline-test',
			'gateway' => 'MeprArtificialGateway',
		];

		$mepr_options->payment_methods( true, true );

		$memberpress_subscription = $this->create_memberpress_subscription( 'offline-test' );

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		// MemberPress sends receipt emails for the transaction of the offline gateway.
		$this->emails = [];

		$pronamic_subscription->set_status( SubscriptionStatus::CANCELLED );

		$pronamic_subscription->save();

		$this->assertInstanceOf( MeprArtificialGateway::class, $memberpress_subscription->payment_method() );
		$this->assertSame( MeprSubscription::$active_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( [], $this->emails );
	}

	/**
	 * Test that a Pronamic subscription that is completed does not cancel
	 * the MemberPress subscription.
	 */
	public function test_pronamic_subscription_completed() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$pronamic_subscription->set_status( SubscriptionStatus::COMPLETED );

		$pronamic_subscription->save();

		$this->assertSame( MeprSubscription::$active_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( [], $this->emails );
	}

	/**
	 * Test that the limit reached actions of MemberPress run once when the
	 * last payment cycle is paid: MemberPress cancels the subscription with
	 * the `expire` flag and runs the actions in the recording of that
	 * cancellation, the Pronamic subscription that completes after that
	 * does not run them again.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L1449-L1524
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Subscriptions/SubscriptionsCompletionController.php#L220-L226
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/92
	 */
	public function test_pronamic_subscription_completed_after_last_payment_cycle() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$memberpress_subscription->limit_cycles        = true;
		$memberpress_subscription->limit_cycles_num    = 2;
		$memberpress_subscription->limit_cycles_action = 'lifetime';

		$memberpress_subscription->store();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		// The payment of the last payment cycle.
		$memberpress_transaction = new MeprTransaction();

		$memberpress_transaction->user_id         = 1;
		$memberpress_transaction->product_id      = $memberpress_subscription->product_id;
		$memberpress_transaction->subscription_id = $memberpress_subscription->id;
		$memberpress_transaction->gateway         = 'pronamic-test';
		$memberpress_transaction->status          = MeprTransaction::$pending_str;
		$memberpress_transaction->expires_at      = MeprUtils::ts_to_mysql_date( \time() + MeprUtils::days( 60 ) );

		$memberpress_transaction->store();

		$payment = new Payment();

		$payment->source    = 'memberpress_transaction';
		$payment->source_id = $memberpress_transaction->id;

		$payment->set_status( PaymentStatus::OPEN );

		$payment->save();

		$count = \did_action( 'mepr_limit_payment_cycles_reached' );

		$payment->set_status( PaymentStatus::SUCCESS );

		$payment->save();

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( MeprUtils::db_lifetime(), ( new MeprTransaction( $memberpress_transaction->id ) )->expires_at );
		$this->assertSame( 1, \did_action( 'mepr_limit_payment_cycles_reached' ) - $count );

		// The Pronamic subscription has no periods left, it completes by itself.
		$pronamic_subscription = \get_pronamic_subscription( (int) $pronamic_subscription->get_id() );

		$this->assertSame( SubscriptionStatus::ACTIVE, $pronamic_subscription->get_status() );

		$pronamic_subscription->set_status( SubscriptionStatus::COMPLETED );

		$pronamic_subscription->save();

		$this->assertSame( 1, \did_action( 'mepr_limit_payment_cycles_reached' ) - $count );
	}

	/**
	 * Test that a Pronamic subscription that is completed runs the limit
	 * reached actions of MemberPress, here lifetime access, when MemberPress
	 * did not run them: the limit of payment cycles is reached without a
	 * payment that this extension handled, as with a transaction that an
	 * administrator completes in MemberPress.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprTransactionsCtrl.php#L268-L351
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L1505-L1524
	 */
	public function test_pronamic_subscription_completed_limit_reached_without_payment() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$memberpress_subscription->limit_cycles        = true;
		$memberpress_subscription->limit_cycles_num    = 1;
		$memberpress_subscription->limit_cycles_action = 'lifetime';

		$memberpress_subscription->store();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$count = \did_action( 'mepr_limit_payment_cycles_reached' );

		$pronamic_subscription->set_status( SubscriptionStatus::COMPLETED );

		$pronamic_subscription->save();

		$memberpress_subscription = new MeprSubscription( $memberpress_subscription->id );

		$this->assertSame( MeprSubscription::$active_str, $memberpress_subscription->status );
		$this->assertSame( MeprUtils::db_lifetime(), $memberpress_subscription->latest_txn()->expires_at );
		$this->assertSame( 1, \did_action( 'mepr_limit_payment_cycles_reached' ) - $count );
	}

	/**
	 * Test that a Pronamic subscription that is put on hold does not pause
	 * or cancel the MemberPress subscription. Pronamic Pay also puts a
	 * subscription on hold after a failed payment, the gateways of
	 * MemberPress do not pause a subscription then.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Subscriptions/SubscriptionsModule.php#L150-L169
	 */
	public function test_pronamic_subscription_on_hold() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$pronamic_subscription->set_status( SubscriptionStatus::ON_HOLD );

		$pronamic_subscription->save();

		$this->assertSame( MeprSubscription::$active_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( [], $this->emails );
	}

	/**
	 * Test that a cancellation on the account page of MemberPress cancels
	 * both subscriptions and sends the cancellation notices once.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L803-L809
	 */
	public function test_memberpress_subscription_cancelled() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$memberpress_subscription->payment_method()->process_cancel_subscription( $memberpress_subscription->id );

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( SubscriptionStatus::CANCELLED, $pronamic_subscription->get_status() );
		$this->assertSame( [ 'MeprUserCancelledSubEmail', 'MeprAdminCancelledSubEmail' ], $this->emails );
	}

	/**
	 * Test that a cancellation in MemberPress stops the payments, also when
	 * the cancellation can not be recorded in MemberPress, here by an
	 * exception in a hook of MemberPress.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L194-L218
	 */
	public function test_memberpress_subscription_cancelled_record_fails() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$fail = function () {
			throw new \Exception( 'Failed.' );
		};

		\add_action( 'mepr_subscription_transition_status', $fail );

		try {
			$memberpress_subscription->payment_method()->process_cancel_subscription( $memberpress_subscription->id );
		} catch ( \Exception $exception ) {
			$this->assertSame( 'Failed.', $exception->getMessage() );
		} finally {
			\remove_action( 'mepr_subscription_transition_status', $fail );
		}

		$this->assertSame( SubscriptionStatus::CANCELLED, \get_pronamic_subscription( (int) $pronamic_subscription->get_id() )->get_status() );
	}

	/**
	 * Test that MemberPress cancels the old subscription of an upgrade
	 * silently: both subscriptions are cancelled, without the cancellation
	 * notices.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L2103-L2143
	 */
	public function test_memberpress_subscription_cancelled_by_upgrade() {
		$group = new MeprGroup();

		$group->post_title      = 'Group';
		$group->is_upgrade_path = true;

		$group->store();

		$old_memberpress_subscription = $this->create_memberpress_subscription( 'pronamic-test', $this->create_memberpress_product( $group->ID ) );
		$new_memberpress_subscription = $this->create_memberpress_subscription( 'pronamic-test', $this->create_memberpress_product( $group->ID ) );

		$pronamic_subscription = $this->create_pronamic_subscription( $old_memberpress_subscription );

		/**
		 * The payment method has no gateway configuration in the tests, with
		 * a configuration the gateway can cancel subscriptions.
		 */
		$new_memberpress_subscription->payment_method()->capabilities = [ 'cancel-subscriptions' ];

		$new_memberpress_subscription->maybe_cancel_old_sub();

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $old_memberpress_subscription->id ) )->status );
		$this->assertSame( MeprSubscription::$active_str, ( new MeprSubscription( $new_memberpress_subscription->id ) )->status );
		$this->assertSame( SubscriptionStatus::CANCELLED, $pronamic_subscription->get_status() );
		$this->assertSame( [], $this->emails );

		/**
		 * The flag of MemberPress is left alone in a cancellation that
		 * starts in MemberPress.
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flag set by MemberPress in the same request.
		$this->assertArrayHasKey( 'silent', $_REQUEST );
	}

	/**
	 * Test that deleting a MemberPress subscription cancels the Pronamic
	 * subscription without the cancellation notices of MemberPress.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L262-L287
	 */
	public function test_memberpress_subscription_deleted() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription );

		$memberpress_subscription->destroy();

		$this->assertSame( SubscriptionStatus::CANCELLED, $pronamic_subscription->get_status() );
		$this->assertSame( [], $this->emails );
	}

	/**
	 * Test that deleting a MemberPress subscription leaves the subscription
	 * of another extension with the same source ID alone.
	 */
	public function test_subscription_pre_delete_other_source() {
		$memberpress_subscription = new Subscription();

		$memberpress_subscription->set_source( 'memberpress_subscription' );
		$memberpress_subscription->set_source_id( '123' );
		$memberpress_subscription->set_status( SubscriptionStatus::ACTIVE );

		$memberpress_subscription->save();

		// The subscription of the other extension is the newest.
		$other_subscription = new Subscription();

		$other_subscription->set_source( 'woocommerce' );
		$other_subscription->set_source_id( '123' );
		$other_subscription->set_status( SubscriptionStatus::ACTIVE );

		$other_subscription->save();

		$extension = new Extension();

		$extension->subscription_pre_delete( 123 );

		$other_subscription = \get_pronamic_subscription( (int) $other_subscription->get_id() );

		$memberpress_subscription = \get_pronamic_subscription( (int) $memberpress_subscription->get_id() );

		$this->assertSame( SubscriptionStatus::ACTIVE, $other_subscription->get_status() );
		$this->assertSame( SubscriptionStatus::CANCELLED, $memberpress_subscription->get_status() );
	}

	/**
	 * Test that deleting a MemberPress subscription that does not exist
	 * leaves the subscriptions alone.
	 *
	 * MemberPress passes ID `0` in that case.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L262-L287
	 */
	public function test_subscription_pre_delete_without_id() {
		$subscription = new Subscription();

		$subscription->set_source( 'memberpress_subscription' );
		$subscription->set_source_id( '456' );
		$subscription->set_status( SubscriptionStatus::ACTIVE );

		$subscription->save();

		$extension = new Extension();

		$extension->subscription_pre_delete( 0 );

		$subscription = \get_pronamic_subscription( (int) $subscription->get_id() );

		$this->assertSame( SubscriptionStatus::ACTIVE, $subscription->get_status() );
	}
}
