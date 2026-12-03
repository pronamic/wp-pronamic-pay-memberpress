<?php
/**
 * Extension renewal transaction test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress;

use MeprOptions;
use MeprProduct;
use MeprSubscription;
use MeprTransaction;
use MeprUtils;
use Pronamic\WordPress\Money\Money;
use Pronamic\WordPress\Pay\AbstractGatewayIntegration;
use Pronamic\WordPress\Pay\Core\Gateway as PronamicGateway;
use Pronamic\WordPress\Pay\Core\PaymentMethod;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Pronamic\WordPress\Pay\GatewayIntegrations;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Plugin;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionInterval;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionPeriod;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionPhase;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionsFollowUpPaymentsController;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Extension renewal transaction test
 *
 * The status of the MemberPress transaction of a renewal follows the
 * `mollie_sequence_type` meta of the payment. Pronamic Pay core sets that
 * meta, for every gateway, on a payment that it collects without the member.
 * The tests run with a gateway that is not the gateway of Mollie.
 *
 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/112
 */
class ExtensionRenewalTransactionTest extends TestCase {
	/**
	 * Gateway integrations of Pronamic Pay, restored after each test.
	 *
	 * @var GatewayIntegrations
	 */
	private $gateway_integrations;

	/**
	 * Payments that Pronamic Pay created in a test.
	 *
	 * @var Payment[]
	 */
	private $payments = [];

	/**
	 * Set up, with a Pronamic payment method in MemberPress.
	 */
	public function set_up() {
		parent::set_up();

		$this->gateway_integrations = \pronamic_pay_plugin()->gateway_integrations;

		$mepr_options = MeprOptions::fetch();

		$mepr_options->integrations['pronamic-test'] = [
			'id'      => 'pronamic-test',
			'gateway' => 'MeprPronamicGateway',
		];

		$mepr_options->payment_methods( true, true );

		$this->payments = [];

		\add_action( 'pronamic_pay_new_payment', [ $this, 'remember_payment' ] );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		\remove_action( 'pronamic_pay_new_payment', [ $this, 'remember_payment' ] );

		\pronamic_pay_plugin()->gateway_integrations = $this->gateway_integrations;

		$mepr_options = MeprOptions::fetch();

		unset( $mepr_options->integrations['pronamic-test'] );

		$mepr_options->payment_methods( true, true );

		parent::tear_down();
	}

	/**
	 * Remember a payment that Pronamic Pay created.
	 *
	 * @param Payment $payment Payment.
	 * @return void
	 */
	public function remember_payment( Payment $payment ) {
		$this->payments[] = $payment;
	}

	/**
	 * Create a Pronamic Pay gateway configuration of a gateway that is not
	 * the gateway of Mollie, with support for recurring payments.
	 *
	 * The gateway integration is replaced by one for the test, as the tests
	 * of the Pronamic Pay core library do. The gateway does nothing when a
	 * payment starts, so it sets no meta on the payment.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/tests/src/Subscriptions/SubscriptionsFollowUpPaymentsControllerTest.php#L22-L104
	 * @return int Gateway configuration post ID.
	 */
	private function create_gateway_configuration() {
		$integration = new class(
			[
				'id'       => 'test',
				'supports' => [ 'recurring' ],
			]
		) extends AbstractGatewayIntegration {
			/**
			 * Get gateway.
			 *
			 * @param int $post_id Post ID.
			 * @return PronamicGateway
			 */
			public function get_gateway( $post_id ) {
				return new class() extends PronamicGateway {
					/**
					 * Construct the gateway.
					 */
					public function __construct() {
						parent::__construct();

						$this->supports = [ 'recurring' ];

						$credit_card = new PaymentMethod( PaymentMethods::CREDIT_CARD );

						$credit_card->add_support( 'recurring' );

						$this->register_payment_method( $credit_card );
					}
				};
			}
		};

		\pronamic_pay_plugin()->gateway_integrations = new GatewayIntegrations( [ $integration ] );

		return \wp_insert_post(
			[
				'post_type'  => 'pronamic_gateway',
				'meta_input' => [
					'_pronamic_gateway_id' => 'test',
				],
			]
		);
	}

	/**
	 * Create a stored active MemberPress subscription with a paid period.
	 *
	 * @return MeprSubscription
	 */
	private function create_memberpress_subscription() {
		$product = new MeprProduct();

		$product->post_title  = 'Membership';
		$product->price       = 10.00;
		$product->period      = 1;
		$product->period_type = 'months';

		$product->store();

		$memberpress_subscription = new MeprSubscription();

		$memberpress_subscription->user_id    = 1;
		$memberpress_subscription->product_id = $product->ID;
		$memberpress_subscription->price      = 10.00;
		$memberpress_subscription->total      = 10.00;
		$memberpress_subscription->gateway    = 'pronamic-test';
		$memberpress_subscription->status     = MeprSubscription::$active_str;

		$memberpress_subscription->store();

		$memberpress_transaction = new MeprTransaction();

		$memberpress_transaction->user_id         = 1;
		$memberpress_transaction->product_id      = $product->ID;
		$memberpress_transaction->subscription_id = $memberpress_subscription->id;
		$memberpress_transaction->gateway         = 'pronamic-test';
		$memberpress_transaction->status          = MeprTransaction::$complete_str;
		$memberpress_transaction->expires_at      = MeprUtils::ts_to_mysql_date( \time() + MeprUtils::days( 30 ) );

		$memberpress_transaction->store();

		return $memberpress_subscription;
	}

	/**
	 * Create a stored active Pronamic subscription for a MemberPress
	 * subscription, with a payment that is due.
	 *
	 * The Pronamic subscription has a period of 2 weeks and the MemberPress
	 * subscription a period of a month, so a test can tell the end of the
	 * period of a payment from the expiry that MemberPress gives a
	 * transaction without one.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprTransaction.php#L316-L330
	 * @param MeprSubscription   $memberpress_subscription MemberPress subscription.
	 * @param \DateTimeImmutable $next_payment_date        Date of the payment that is due.
	 * @return Subscription
	 */
	private function create_pronamic_subscription( MeprSubscription $memberpress_subscription, \DateTimeImmutable $next_payment_date ) {
		$pronamic_subscription = new Subscription();

		$pronamic_subscription->set_source( 'memberpress_subscription' );
		$pronamic_subscription->set_source_id( (string) $memberpress_subscription->id );
		$pronamic_subscription->set_status( SubscriptionStatus::ACTIVE );
		$pronamic_subscription->set_config_id( $this->create_gateway_configuration() );
		$pronamic_subscription->set_payment_method( PaymentMethods::CREDIT_CARD );

		$pronamic_subscription->add_phase(
			new SubscriptionPhase(
				$pronamic_subscription,
				$next_payment_date,
				new SubscriptionInterval( 'P2W' ),
				new Money( 10, 'EUR' )
			)
		);

		$pronamic_subscription->set_next_payment_date( $next_payment_date );

		$pronamic_subscription->save();

		return $pronamic_subscription;
	}

	/**
	 * Get the MemberPress transaction that the extension created for the
	 * one payment that Pronamic Pay created in the test.
	 *
	 * @return MeprTransaction
	 */
	private function get_memberpress_transaction() {
		$this->assertCount( 1, $this->payments );

		$payment = $this->payments[0];

		$this->assertSame( 'memberpress_transaction', $payment->get_source() );

		return new MeprTransaction( $payment->get_source_id() );
	}

	/**
	 * Test that a follow-up payment, which Pronamic Pay collects without the
	 * member, gives a confirmed transaction for the period, so the member
	 * keeps access while the payment is in progress.
	 *
	 * Pronamic Pay core marks the payment, not the gateway: the gateway of
	 * the test sets no meta.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Subscriptions/SubscriptionsFollowUpPaymentsController.php#L314-L338
	 */
	public function test_follow_up_payment_gives_confirmed_transaction() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$next_payment_date = new \DateTimeImmutable( '-1 hour' );

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription, $next_payment_date );

		$controller = new SubscriptionsFollowUpPaymentsController();

		$controller->create_subscription_follow_up_payment( $pronamic_subscription );

		$memberpress_transaction = $this->get_memberpress_transaction();

		$this->assertSame( 'recurring', $this->payments[0]->get_meta( 'mollie_sequence_type' ) );

		$this->assertSame( MeprTransaction::$confirmed_str, $memberpress_transaction->status );
		$this->assertSame( MeprTransaction::$subscription_confirmation_str, $memberpress_transaction->txn_type );
		$this->assertSame( (int) $memberpress_subscription->id, (int) $memberpress_transaction->subscription_id );

		$this->assertSame(
			\gmdate( 'Y-m-d 23:59:59', $next_payment_date->add( new \DateInterval( 'P2W' ) )->getTimestamp() ),
			$memberpress_transaction->expires_at
		);
	}

	/**
	 * Test that a payment that the member starts on the renewal page of
	 * Pronamic Pay gives a pending transaction for the period, so the period
	 * gives no access until the member has paid.
	 *
	 * The payment is built as `SubscriptionsModule::handle_subscription_renew()`
	 * builds it, that method reads the request and ends with a redirect.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Subscriptions/SubscriptionsModule.php#L391-L432
	 */
	public function test_renewal_page_payment_gives_pending_transaction() {
		$memberpress_subscription = $this->create_memberpress_subscription();

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription, new \DateTimeImmutable( '-1 hour' ) );

		$current_phase = $pronamic_subscription->get_current_phase();

		$this->assertInstanceOf( SubscriptionPhase::class, $current_phase );

		$payment = $pronamic_subscription->new_payment();

		$payment->order_id = $pronamic_subscription->get_order_id();

		$payment->set_payment_method( null );

		$payment->set_lines( $pronamic_subscription->get_lines() );

		$renewal_period = new SubscriptionPeriod( $current_phase, new \DateTime( '2030-01-15 12:00:00' ), new \DateTime( '2030-01-29 12:00:00' ), $current_phase->get_amount() );

		$payment->set_total_amount( $renewal_period->get_amount() );

		$payment->add_period( $renewal_period );

		Plugin::start_payment( $payment );

		$memberpress_transaction = $this->get_memberpress_transaction();

		$this->assertNull( $this->payments[0]->get_meta( 'mollie_sequence_type' ) );

		$this->assertSame( MeprTransaction::$pending_str, $memberpress_transaction->status );
		$this->assertSame( MeprTransaction::$subscription_confirmation_str, $memberpress_transaction->txn_type );
		$this->assertSame( (int) $memberpress_subscription->id, (int) $memberpress_transaction->subscription_id );
		$this->assertSame( '2030-01-29 23:59:59', $memberpress_transaction->expires_at );
	}
}
