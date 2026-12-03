<?php
/**
 * Gateway test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways;

use MeprGatewayException;
use MeprProduct;
use MeprSubscription;
use MeprTransaction;
use Pronamic\WordPress\Pay\AbstractGatewayIntegration;
use Pronamic\WordPress\Pay\Core\Gateway as PronamicGateway;
use Pronamic\WordPress\Pay\Core\PaymentMethod;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Pronamic\WordPress\Pay\GatewayIntegrations;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gateway test
 */
class GatewayTest extends TestCase {
	/**
	 * Gateway integrations of Pronamic Pay before the test.
	 *
	 * @var GatewayIntegrations
	 */
	private $gateway_integrations;

	/**
	 * Set up.
	 */
	protected function set_up() {
		parent::set_up();

		$this->gateway_integrations = \pronamic_pay_plugin()->gateway_integrations;
	}

	/**
	 * Tear down.
	 */
	protected function tear_down() {
		\pronamic_pay_plugin()->gateway_integrations = $this->gateway_integrations;

		parent::tear_down();
	}

	/**
	 * Create a Pronamic Pay gateway configuration.
	 *
	 * The gateway integration is replaced by one for the test, as the tests
	 * of the Pronamic Pay core library do. Its gateway has a payment method
	 * with support for recurring payments (credit card) and one without
	 * (bank transfer), as the gateway of Mollie has.
	 *
	 * The configuration is not published, as Pronamic Pay makes the first
	 * published configuration the default configuration, also for the tests
	 * that follow.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/tests/src/Subscriptions/SubscriptionsFollowUpPaymentsControllerTest.php#L22-L104
	 * @param string[] $supports Features that the gateway supports.
	 * @return int Gateway configuration post ID.
	 */
	private function create_gateway_configuration( array $supports ) {
		$integration = new class(
			[
				'id'       => 'test',
				'supports' => $supports,
			]
		) extends AbstractGatewayIntegration {
			/**
			 * Get gateway.
			 *
			 * @param int $post_id Post ID.
			 * @return PronamicGateway
			 */
			public function get_gateway( $post_id ) {
				return new class( $this->supports ) extends PronamicGateway {
					/**
					 * Construct the gateway.
					 *
					 * @param string[] $supports Features that the gateway supports.
					 */
					public function __construct( array $supports ) {
						parent::__construct();

						$this->supports = $supports;

						$credit_card = new PaymentMethod( PaymentMethods::CREDIT_CARD );

						$credit_card->add_support( 'recurring' );

						$this->register_payment_method( $credit_card );

						$this->register_payment_method( new PaymentMethod( PaymentMethods::BANK_TRANSFER ) );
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
	 * Test that the generic gateway, without a payment method, has the
	 * subscription capabilities when the Pronamic Pay gateway supports
	 * recurring payments.
	 *
	 * MemberPress only offers "Pause" and "Resume" for a gateway with the
	 * `suspend-subscriptions` capability, and it starts a separate payment for
	 * a paid trial for a gateway without the `subscription-trial-payment`
	 * capability.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/94
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L692-L697
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L555-L565
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L2473-L2502
	 */
	public function test_capabilities_generic_gateway_with_recurring_support() {
		$gateway = new Gateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [ 'recurring' ] ) ] );

		$this->assertTrue( $gateway->can( 'process-payments' ) );
		$this->assertTrue( $gateway->can( 'cancel-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'create-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'update-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'suspend-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'resume-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'subscription-trial-payment' ) );
	}

	/**
	 * Test that the generic gateway does not have the subscription
	 * capabilities when the Pronamic Pay gateway does not support recurring
	 * payments.
	 */
	public function test_capabilities_generic_gateway_without_recurring_support() {
		$gateway = new Gateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [] ) ] );

		$this->assertTrue( $gateway->can( 'process-payments' ) );
		$this->assertTrue( $gateway->can( 'cancel-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'create-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'update-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'suspend-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'resume-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'subscription-trial-payment' ) );
	}

	/**
	 * Test that a gateway with a payment method has the subscription
	 * capabilities when the payment method supports recurring payments.
	 */
	public function test_capabilities_payment_method_with_recurring_support() {
		$gateway = new CreditCardGateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [ 'recurring' ] ) ] );

		$this->assertTrue( $gateway->can( 'create-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'update-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'suspend-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'resume-subscriptions' ) );
		$this->assertTrue( $gateway->can( 'subscription-trial-payment' ) );
	}

	/**
	 * Test that a gateway with a payment method without support for recurring
	 * payments does not have the subscription capabilities, also when the
	 * Pronamic Pay gateway supports recurring payments for other payment
	 * methods.
	 */
	public function test_capabilities_payment_method_without_recurring_support() {
		$gateway = new BankTransferGateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [ 'recurring' ] ) ] );

		$this->assertTrue( $gateway->can( 'process-payments' ) );
		$this->assertTrue( $gateway->can( 'cancel-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'create-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'update-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'suspend-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'resume-subscriptions' ) );
		$this->assertFalse( $gateway->can( 'subscription-trial-payment' ) );
	}

	/**
	 * Test that a payment without a gateway configuration fails.
	 *
	 * MemberPress redirects to the thank-you page if processing the payment
	 * form does not throw an exception.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L1113-L1138
	 */
	public function test_process_payment_without_gateway_configuration() {
		$gateway = new Gateway();

		$gateway->load( [] );

		$this->expectException( MeprGatewayException::class );

		$gateway->process_payment( new MeprTransaction() );
	}

	/**
	 * Test that pausing, resuming and cancelling a MemberPress subscription
	 * leaves the subscription of another extension with the same source ID
	 * alone.
	 */
	public function test_suspend_resume_cancel_subscription_other_source() {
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
		$memberpress_subscription->status     = MeprSubscription::$active_str;

		$memberpress_subscription->store();

		$pronamic_subscription = new Subscription();

		$pronamic_subscription->set_source( 'memberpress_subscription' );
		$pronamic_subscription->set_source_id( (string) $memberpress_subscription->id );
		$pronamic_subscription->set_status( SubscriptionStatus::ACTIVE );

		$pronamic_subscription->save();

		// The subscription of the other extension is the newest.
		$other_subscription = new Subscription();

		$other_subscription->set_source( 'woocommerce' );
		$other_subscription->set_source_id( (string) $memberpress_subscription->id );
		$other_subscription->set_status( SubscriptionStatus::ACTIVE );

		$other_subscription->save();

		$pronamic_subscription_id = (int) $pronamic_subscription->get_id();
		$other_subscription_id    = (int) $other_subscription->get_id();

		$gateway = new Gateway();

		$gateway->load( [] );

		$gateway->process_suspend_subscription( $memberpress_subscription->id );

		$this->assertSame( SubscriptionStatus::ON_HOLD, \get_pronamic_subscription( $pronamic_subscription_id )->get_status() );
		$this->assertSame( SubscriptionStatus::ACTIVE, \get_pronamic_subscription( $other_subscription_id )->get_status() );

		$gateway->process_resume_subscription( $memberpress_subscription->id );

		$this->assertSame( SubscriptionStatus::ACTIVE, \get_pronamic_subscription( $pronamic_subscription_id )->get_status() );
		$this->assertSame( SubscriptionStatus::ACTIVE, \get_pronamic_subscription( $other_subscription_id )->get_status() );

		$gateway->process_cancel_subscription( $memberpress_subscription->id );

		$this->assertSame( SubscriptionStatus::CANCELLED, \get_pronamic_subscription( $pronamic_subscription_id )->get_status() );
		$this->assertSame( SubscriptionStatus::ACTIVE, \get_pronamic_subscription( $other_subscription_id )->get_status() );
	}

	/**
	 * Create a stored MemberPress subscription.
	 *
	 * @param string $status MemberPress subscription status.
	 * @return MeprSubscription
	 */
	private function create_memberpress_subscription( $status ) {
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
		$memberpress_subscription->status     = $status;

		$memberpress_subscription->store();

		return $memberpress_subscription;
	}

	/**
	 * Create a stored Pronamic subscription for a MemberPress subscription.
	 *
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @param string           $status                   Pronamic subscription status.
	 * @return int Pronamic subscription ID.
	 */
	private function create_pronamic_subscription( MeprSubscription $memberpress_subscription, $status ) {
		$pronamic_subscription = new Subscription();

		$pronamic_subscription->set_source( 'memberpress_subscription' );
		$pronamic_subscription->set_source_id( (string) $memberpress_subscription->id );
		$pronamic_subscription->set_status( $status );

		$pronamic_subscription->save();

		return (int) $pronamic_subscription->get_id();
	}

	/**
	 * Test that pausing a subscription that is already paused fails.
	 *
	 * MemberPress shows the success message if the gateway does not throw an
	 * exception.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L724-L730
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4189-L4191
	 */
	public function test_suspend_subscription_already_suspended() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$suspended_str );

		$this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ON_HOLD );

		$gateway = new Gateway();

		$gateway->load( [] );

		$this->expectException( MeprGatewayException::class );

		$gateway->process_suspend_subscription( $memberpress_subscription->id );
	}

	/**
	 * Test that resuming a subscription that is already active fails.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L754-L760
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4291-L4293
	 */
	public function test_resume_subscription_already_active() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ACTIVE );

		$gateway = new Gateway();

		$gateway->load( [] );

		$this->expectException( MeprGatewayException::class );

		$gateway->process_resume_subscription( $memberpress_subscription->id );
	}

	/**
	 * Test that cancelling a subscription that is already cancelled fails.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L803-L809
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4609-L4611
	 */
	public function test_cancel_subscription_already_cancelled() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$cancelled_str );

		$this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::CANCELLED );

		$gateway = new Gateway();

		$gateway->load( [] );

		$this->expectException( MeprGatewayException::class );

		$gateway->process_cancel_subscription( $memberpress_subscription->id );
	}

	/**
	 * Test that a paused subscription can be cancelled, other than with the
	 * Stripe gateway of MemberPress.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4609-L4611
	 */
	public function test_cancel_subscription_suspended() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$suspended_str );

		$pronamic_subscription_id = $this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ON_HOLD );

		$gateway = new Gateway();

		$gateway->load( [] );

		$gateway->process_cancel_subscription( $memberpress_subscription->id );

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( SubscriptionStatus::CANCELLED, \get_pronamic_subscription( $pronamic_subscription_id )->get_status() );
	}

	/**
	 * Test that pausing a subscription without a Pronamic subscription fails
	 * and leaves the MemberPress subscription active.
	 */
	public function test_suspend_subscription_without_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$gateway = new Gateway();

		$gateway->load( [] );

		try {
			$gateway->process_suspend_subscription( $memberpress_subscription->id );

			$this->fail( 'Pausing a subscription without a Pronamic subscription did not fail.' );
		} catch ( MeprGatewayException ) {
			$this->assertSame( MeprSubscription::$active_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		}
	}

	/**
	 * Test that resuming a subscription without a Pronamic subscription fails
	 * and leaves the MemberPress subscription paused, as no payment would
	 * follow.
	 */
	public function test_resume_subscription_without_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$suspended_str );

		$gateway = new Gateway();

		$gateway->load( [] );

		try {
			$gateway->process_resume_subscription( $memberpress_subscription->id );

			$this->fail( 'Resuming a subscription without a Pronamic subscription did not fail.' );
		} catch ( MeprGatewayException ) {
			$this->assertSame( MeprSubscription::$suspended_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		}
	}

	/**
	 * Test that cancelling a subscription without a Pronamic subscription
	 * cancels the MemberPress subscription.
	 */
	public function test_cancel_subscription_without_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$gateway = new Gateway();

		$gateway->load( [] );

		$gateway->process_cancel_subscription( $memberpress_subscription->id );

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
	}

	/**
	 * Get the actions that MemberPress prints for a subscription on the
	 * account page.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/views/account/subscriptions.php#L183-L187
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/views/readylaunch/account/subscriptions.php#L84-L88
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @return string
	 */
	private function get_subscription_row_actions( MeprSubscription $memberpress_subscription ) {
		$gateway = new Gateway();

		$gateway->load( [] );

		\ob_start();

		$gateway->print_user_account_subscription_row_actions( $memberpress_subscription );

		return (string) \ob_get_clean();
	}

	/**
	 * Test that the "Update" link is shown for a subscription with a Pronamic
	 * subscription.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L643-L645
	 */
	public function test_update_link_with_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ACTIVE );

		$actions = $this->get_subscription_row_actions( $memberpress_subscription );

		$this->assertStringContainsString( 'mepr-account-update', $actions );
	}

	/**
	 * Test that the "Update" link is hidden for a subscription without a
	 * Pronamic subscription, the update page has nothing to offer then.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L602-L612
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L643-L645
	 */
	public function test_update_link_without_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$actions = $this->get_subscription_row_actions( $memberpress_subscription );

		$this->assertStringNotContainsString( 'mepr-account-update', $actions );
	}

	/**
	 * Test that the "Update" link is hidden for a subscription that only
	 * shares its ID with the subscription of another extension.
	 */
	public function test_update_link_other_source() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$other_subscription = new Subscription();

		$other_subscription->set_source( 'woocommerce' );
		$other_subscription->set_source_id( (string) $memberpress_subscription->id );
		$other_subscription->set_status( SubscriptionStatus::ACTIVE );

		$other_subscription->save();

		$actions = $this->get_subscription_row_actions( $memberpress_subscription );

		$this->assertStringNotContainsString( 'mepr-account-update', $actions );
	}

	/**
	 * Test that the "Update" link is hidden for a subscription without an ID,
	 * the Pronamic subscription of another MemberPress subscription is not
	 * its subscription.
	 */
	public function test_update_link_without_subscription_id() {
		$this->create_pronamic_subscription( $this->create_memberpress_subscription( MeprSubscription::$active_str ), SubscriptionStatus::ACTIVE );

		$memberpress_subscription = new MeprSubscription();

		$memberpress_subscription->status = MeprSubscription::$active_str;

		$actions = $this->get_subscription_row_actions( $memberpress_subscription );

		$this->assertStringNotContainsString( 'mepr-account-update', $actions );
	}
}
