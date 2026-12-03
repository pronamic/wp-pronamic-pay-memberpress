<?php
/**
 * Gateway recurring support test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways;

use MeprHooks;
use MeprOptions;
use MeprProduct;
use MeprSubscription;
use MeprTransaction;
use Pronamic\WordPress\Pay\AbstractGatewayIntegration;
use Pronamic\WordPress\Pay\Core\Gateway as PronamicGateway;
use Pronamic\WordPress\Pay\Core\PaymentMethod;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Pronamic\WordPress\Pay\GatewayIntegrations;
use Pronamic\WordPress\Pay\Payments\Payment;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gateway recurring support test
 *
 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/93
 */
class GatewayRecurringSupportTest extends TestCase {
	/**
	 * Gateway integrations of Pronamic Pay, restored after each test.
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

		$mepr_options = MeprOptions::fetch();

		unset(
			$mepr_options->integrations['pronamic-test'],
			$mepr_options->integrations['credit-card-test'],
			$mepr_options->integrations['bank-transfer-test'],
			$mepr_options->integrations['offline-test']
		);

		$mepr_options->payment_methods( true, true );

		parent::tear_down();
	}

	/**
	 * Create a Pronamic Pay gateway configuration.
	 *
	 * The gateway has a payment method with support for recurring payments
	 * (credit card) and one without (bank transfer), as the gateway of Mollie
	 * has. Starting a payment throws an exception, so a test can tell that
	 * the payment was started.
	 *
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

					/**
					 * Start payment.
					 *
					 * @param Payment $payment Payment.
					 * @return void
					 * @throws \Exception Throws an exception to tell that the payment was started.
					 */
					public function start( Payment $payment ) {
						throw new \Exception( 'The payment was started.' );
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
	 * Add the MemberPress payment methods: the generic gateway, a gateway
	 * with support for recurring payments (credit card), a gateway without
	 * (bank transfer) and the offline gateway of MemberPress.
	 *
	 * @param int $config_id Gateway configuration post ID.
	 * @return void
	 */
	private function add_memberpress_payment_methods( $config_id ) {
		$mepr_options = MeprOptions::fetch();

		$gateways = [
			'pronamic-test'      => 'MeprPronamicGateway',
			'credit-card-test'   => 'MeprCreditCardGateway',
			'bank-transfer-test' => 'MeprBankTransferGateway',
			'offline-test'       => 'MeprArtificialGateway',
		];

		foreach ( $gateways as $id => $gateway ) {
			$mepr_options->integrations[ $id ] = [
				'id'        => $id,
				'gateway'   => $gateway,
				'config_id' => $config_id,
			];
		}

		$mepr_options->payment_methods( true, true );
	}

	/**
	 * Create a stored membership.
	 *
	 * @param string $period_type Period type, `lifetime` for a one-time payment.
	 * @return MeprProduct
	 */
	private function create_memberpress_product( $period_type ) {
		$product = new MeprProduct();

		$product->post_title  = 'Membership';
		$product->price       = 10.00;
		$product->period      = 1;
		$product->period_type = $period_type;

		$product->store();

		return $product;
	}

	/**
	 * Create a stored MemberPress transaction, with a MemberPress
	 * subscription for a recurring membership.
	 *
	 * @param string $period_type Period type, `lifetime` for a one-time payment.
	 * @return MeprTransaction
	 */
	private function create_memberpress_transaction( $period_type ) {
		$product = $this->create_memberpress_product( $period_type );

		$transaction = new MeprTransaction();

		$transaction->user_id    = 1;
		$transaction->product_id = $product->ID;
		$transaction->amount     = 10.00;
		$transaction->total      = 10.00;

		if ( ! $product->is_one_time_payment() ) {
			$memberpress_subscription = new MeprSubscription();

			$memberpress_subscription->user_id     = 1;
			$memberpress_subscription->product_id  = $product->ID;
			$memberpress_subscription->price       = 10.00;
			$memberpress_subscription->total       = 10.00;
			$memberpress_subscription->period      = 1;
			$memberpress_subscription->period_type = $period_type;

			$memberpress_subscription->store();

			$transaction->subscription_id = $memberpress_subscription->id;
		}

		$transaction->store();

		return $transaction;
	}

	/**
	 * Get the payment methods that MemberPress offers for a membership, as
	 * the registration form does.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L549-L554
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/helpers/MeprOptionsHelper.php#L440-L444
	 * @param MeprProduct|null $product Membership.
	 * @return string[] MemberPress payment method IDs.
	 */
	private function get_offered_payment_methods( $product ) {
		return MeprHooks::apply_filters(
			'mepr_options_helper_payment_methods',
			[ 'pronamic-test', 'credit-card-test', 'bank-transfer-test', 'offline-test' ],
			'mepr_payment_method',
			$product
		);
	}

	/**
	 * Test that a payment method without support for recurring payments is
	 * not offered for a recurring membership.
	 *
	 * MemberPress does not check the `create-subscriptions` capability when
	 * it lists the payment methods of a membership.
	 */
	public function test_payment_methods_of_recurring_membership() {
		$this->add_memberpress_payment_methods( $this->create_gateway_configuration( [ 'recurring' ] ) );

		$this->assertSame(
			[ 'pronamic-test', 'credit-card-test', 'offline-test' ],
			$this->get_offered_payment_methods( $this->create_memberpress_product( 'months' ) )
		);
	}

	/**
	 * Test that the generic gateway is not offered for a recurring membership
	 * either when the Pronamic Pay gateway does not support recurring
	 * payments.
	 */
	public function test_payment_methods_of_recurring_membership_without_recurring_support() {
		$this->add_memberpress_payment_methods( $this->create_gateway_configuration( [] ) );

		$this->assertSame(
			[ 'credit-card-test', 'offline-test' ],
			$this->get_offered_payment_methods( $this->create_memberpress_product( 'months' ) )
		);
	}

	/**
	 * Test that a payment method without support for recurring payments is
	 * offered for a one-time membership.
	 */
	public function test_payment_methods_of_one_time_membership() {
		$this->add_memberpress_payment_methods( $this->create_gateway_configuration( [ 'recurring' ] ) );

		$this->assertSame(
			[ 'pronamic-test', 'credit-card-test', 'bank-transfer-test', 'offline-test' ],
			$this->get_offered_payment_methods( $this->create_memberpress_product( 'lifetime' ) )
		);
	}

	/**
	 * Test that the payment methods are left alone without a membership, the
	 * membership is optional for the payment methods dropdown of MemberPress.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/helpers/MeprOptionsHelper.php#L440-L444
	 */
	public function test_payment_methods_without_membership() {
		$this->add_memberpress_payment_methods( $this->create_gateway_configuration( [ 'recurring' ] ) );

		$this->assertSame(
			[ 'pronamic-test', 'credit-card-test', 'bank-transfer-test', 'offline-test' ],
			$this->get_offered_payment_methods( null )
		);
	}

	/**
	 * Test that a payment for a recurring membership fails for a payment
	 * method without support for recurring payments, also when the Pronamic
	 * Pay gateway supports recurring payments for other payment methods.
	 *
	 * MemberPress accepts every active payment method of the membership when
	 * the registration form is posted, so a request can name a payment
	 * method that the form does not offer.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprUser.php#L1387-L1404
	 */
	public function test_process_payment_recurring_without_payment_method_support() {
		$gateway = new BankTransferGateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [ 'recurring' ] ) ] );

		$this->expectExceptionMessage( 'This gateway only supports one time payments.' );

		$gateway->process_payment( $this->create_memberpress_transaction( 'months' ) );
	}

	/**
	 * Test that a payment for a recurring membership fails for the generic
	 * gateway when the Pronamic Pay gateway does not support recurring
	 * payments.
	 */
	public function test_process_payment_recurring_without_gateway_support() {
		$gateway = new Gateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [] ) ] );

		$this->expectExceptionMessage( 'This gateway only supports one time payments.' );

		$gateway->process_payment( $this->create_memberpress_transaction( 'months' ) );
	}

	/**
	 * Test that a payment for a recurring membership is started for a
	 * payment method with support for recurring payments.
	 */
	public function test_process_payment_recurring_with_payment_method_support() {
		$gateway = new CreditCardGateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [ 'recurring' ] ) ] );

		$this->expectExceptionMessage( 'The payment was started.' );

		$gateway->process_payment( $this->create_memberpress_transaction( 'months' ) );
	}

	/**
	 * Test that a payment for a one-time membership is started for a payment
	 * method without support for recurring payments.
	 */
	public function test_process_payment_one_time_without_payment_method_support() {
		$gateway = new BankTransferGateway();

		$gateway->load( [ 'config_id' => $this->create_gateway_configuration( [ 'recurring' ] ) ] );

		$this->expectExceptionMessage( 'The payment was started.' );

		$gateway->process_payment( $this->create_memberpress_transaction( 'lifetime' ) );
	}
}
