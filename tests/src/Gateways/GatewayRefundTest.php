<?php
/**
 * Gateway refund test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways;

use MeprGatewayException;
use MeprOptions;
use MeprProduct;
use MeprTransaction;
use Pronamic\WordPress\Money\Money;
use Pronamic\WordPress\Pay\AbstractGatewayIntegration;
use Pronamic\WordPress\Pay\Core\Gateway as PronamicGateway;
use Pronamic\WordPress\Pay\GatewayIntegrations;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Pronamic\WordPress\Pay\Refunds\Refund;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gateway refund test
 *
 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/114
 */
class GatewayRefundTest extends TestCase {
	/**
	 * Gateway integrations of Pronamic Pay, restored after each test.
	 *
	 * @var GatewayIntegrations
	 */
	private $gateway_integrations;

	/**
	 * Refunds that were created at the payment provider in a test.
	 *
	 * @var \ArrayObject
	 */
	private $refunds;

	/**
	 * Set up, with a Pronamic payment method in MemberPress for a Pronamic
	 * Pay gateway that supports refunds and remembers the refunds it gets.
	 */
	protected function set_up() {
		parent::set_up();

		$this->gateway_integrations = \pronamic_pay_plugin()->gateway_integrations;

		$this->refunds = new \ArrayObject();

		$gateway = new class( $this->refunds ) extends PronamicGateway {
			/**
			 * Construct gateway.
			 *
			 * @param \ArrayObject $refunds Refunds.
			 */
			public function __construct( private \ArrayObject $refunds ) {
				parent::__construct();

				$this->supports = [ 'refunds' ];
			}

			/**
			 * Create refund.
			 *
			 * @param Refund $refund Refund.
			 * @return void
			 */
			public function create_refund( Refund $refund ) {
				$this->refunds->append( $refund );
			}
		};

		$integration = new class( $gateway ) extends AbstractGatewayIntegration {
			/**
			 * Construct gateway integration.
			 *
			 * @param PronamicGateway $gateway Gateway.
			 */
			public function __construct( private PronamicGateway $gateway ) {
				parent::__construct( [ 'id' => 'memberpress-test' ] );
			}

			/**
			 * Get gateway.
			 *
			 * @param int $post_id Post ID.
			 * @return PronamicGateway
			 */
			public function get_gateway( $post_id ) {
				return $this->gateway;
			}
		};

		\pronamic_pay_plugin()->gateway_integrations = new GatewayIntegrations( [ $integration ] );

		$config_id = \wp_insert_post(
			[
				'post_type'  => 'pronamic_gateway',
				'meta_input' => [
					'_pronamic_gateway_id' => 'memberpress-test',
				],
			]
		);

		$mepr_options = MeprOptions::fetch();

		$mepr_options->integrations['pronamic-test'] = [
			'id'        => 'pronamic-test',
			'gateway'   => 'MeprPronamicGateway',
			'config_id' => $config_id,
		];

		$mepr_options->payment_methods( true, true );
	}

	/**
	 * Tear down.
	 */
	protected function tear_down() {
		$mepr_options = MeprOptions::fetch();

		unset( $mepr_options->integrations['pronamic-test'] );

		$mepr_options->payment_methods( true, true );

		\pronamic_pay_plugin()->gateway_integrations = $this->gateway_integrations;

		parent::tear_down();
	}

	/**
	 * Create a stored pending MemberPress transaction for a one-time payment
	 * of 10.00, as the signup form of MemberPress does.
	 *
	 * @return MeprTransaction
	 */
	private function create_memberpress_transaction() {
		$product = new MeprProduct();

		$product->post_title  = 'Membership';
		$product->price       = 10.00;
		$product->period_type = 'lifetime';

		$product->store();

		$transaction = new MeprTransaction();

		$transaction->user_id    = 1;
		$transaction->product_id = $product->ID;
		$transaction->amount     = 10.00;
		$transaction->total      = 10.00;
		$transaction->gateway    = 'pronamic-test';
		$transaction->status     = MeprTransaction::$pending_str;

		$transaction->store();

		return $transaction;
	}

	/**
	 * Submit the payment form of MemberPress for a transaction, as the
	 * checkout of MemberPress does, and get the Pronamic payment it starts.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L1093-L1122
	 * @param MeprTransaction $transaction MemberPress transaction.
	 * @return Payment
	 */
	private function submit_payment_form( MeprTransaction $transaction ) {
		$transaction = new MeprTransaction( $transaction->id );

		$transaction->payment_method()->process_payment_form( $transaction );

		// The newest payment is the first payment.
		$payments = \get_pronamic_payments_by_source( 'memberpress_transaction', $transaction->id );

		return \reset( $payments );
	}

	/**
	 * Update the status of a Pronamic payment, as the payment provider
	 * reports it.
	 *
	 * @param Payment $payment Payment.
	 * @param string  $status  Payment status.
	 * @return void
	 */
	private function update_payment_status( Payment $payment, $status ) {
		$payment->set_status( $status );

		$payment->save();
	}

	/**
	 * Refund a transaction, as the "Refund" action in the MemberPress admin
	 * does.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprTransactionsCtrl.php#L737-L744
	 * @param MeprTransaction $transaction MemberPress transaction.
	 * @return void
	 */
	private function refund_transaction( MeprTransaction $transaction ) {
		$transaction = new MeprTransaction( $transaction->id );

		$this->assertTrue( $transaction->can( 'process-refunds' ) );

		$transaction->refund();
	}

	/**
	 * Test that the refund goes to the paid payment of a transaction with
	 * several payments.
	 *
	 * MemberPress processes the payment form of a transaction as long as the
	 * transaction is pending, so a member who submits the form a second time,
	 * before the first payment is paid, cancelled or expired, starts a second
	 * payment for the same transaction. The member can pay either of the two,
	 * such as the first one in another browser tab or by bank transfer.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L512-L521
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L3412-L3418
	 */
	public function test_refund_goes_to_paid_payment() {
		$transaction = $this->create_memberpress_transaction();

		$first_payment  = $this->submit_payment_form( $transaction );
		$second_payment = $this->submit_payment_form( $transaction );

		$this->assertNotSame( $first_payment->get_id(), $second_payment->get_id() );
		$this->assertCount( 2, \get_pronamic_payments_by_source( 'memberpress_transaction', $transaction->id ) );

		$this->update_payment_status( $first_payment, PaymentStatus::SUCCESS );
		$this->update_payment_status( $second_payment, PaymentStatus::EXPIRED );

		$this->assertSame( MeprTransaction::$complete_str, ( new MeprTransaction( $transaction->id ) )->status );

		$this->refund_transaction( $transaction );

		$this->assertCount( 1, $this->refunds );
		$this->assertSame( $first_payment->get_id(), $this->refunds[0]->get_payment()->get_id() );
		$this->assertSame( MeprTransaction::$refunded_str, ( new MeprTransaction( $transaction->id ) )->status );
	}

	/**
	 * Test that a refund fails without a request to the payment provider if
	 * the transaction has no paid payment, such as a transaction that an
	 * administrator completed in MemberPress after a cancelled payment.
	 */
	public function test_refund_without_paid_payment() {
		$transaction = $this->create_memberpress_transaction();

		$this->update_payment_status( $this->submit_payment_form( $transaction ), PaymentStatus::CANCELLED );

		$transaction = new MeprTransaction( $transaction->id );

		$transaction->status = MeprTransaction::$complete_str;

		$transaction->store();

		try {
			$this->refund_transaction( $transaction );

			$this->fail( 'A refund of a transaction without a paid payment did not fail.' );
		} catch ( MeprGatewayException $exception ) {
			$this->assertSame( 'Unable to process refund because payment does not exist.', $exception->getMessage() );
		}

		$this->assertCount( 0, $this->refunds );
		$this->assertSame( MeprTransaction::$complete_str, ( new MeprTransaction( $transaction->id ) )->status );
	}

	/**
	 * Test that the refund of a payment that is partly refunded is the amount
	 * that is still refundable.
	 *
	 * A partial refund at the payment provider marks the MemberPress
	 * transaction as refunded, and MemberPress only offers a refund for a
	 * complete transaction. A second refund is therefore only possible after
	 * an administrator set the status of the transaction back to complete.
	 * The Stripe gateway of MemberPress requests the refund without an amount
	 * and leaves the amount to Stripe.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprTransaction.php#L1881-L1886
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprTransactionsCtrl.php#L588-L589
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L3412-L3418
	 */
	public function test_refund_of_partly_refunded_payment() {
		$transaction = $this->create_memberpress_transaction();

		$payment = $this->submit_payment_form( $transaction );

		$this->update_payment_status( $payment, PaymentStatus::SUCCESS );

		// The payment provider reports a partial refund.
		$payment->set_refunded_amount( new Money( 4, $payment->get_total_amount()->get_currency() ) );

		$payment->save();

		$transaction = new MeprTransaction( $transaction->id );

		$this->assertSame( MeprTransaction::$refunded_str, $transaction->status );
		$this->assertFalse( $transaction->can( 'process-refunds' ) );

		// An administrator sets the status of the transaction back to complete.
		$transaction->status = MeprTransaction::$complete_str;

		$transaction->store();

		$this->refund_transaction( $transaction );

		$this->assertCount( 1, $this->refunds );
		$this->assertEquals( 6.00, $this->refunds[0]->get_amount()->get_value() );
		$this->assertEquals( 10.00, $payment->get_refunded_amount()->get_value() );
		$this->assertSame( MeprTransaction::$refunded_str, ( new MeprTransaction( $transaction->id ) )->status );
	}

	/**
	 * Test that the refund of a paid payment that is not refunded yet is the
	 * total amount of the payment.
	 */
	public function test_refund_of_paid_payment() {
		$transaction = $this->create_memberpress_transaction();

		$payment = $this->submit_payment_form( $transaction );

		$this->update_payment_status( $payment, PaymentStatus::SUCCESS );

		$this->refund_transaction( $transaction );

		$this->assertCount( 1, $this->refunds );
		$this->assertSame( $payment->get_id(), $this->refunds[0]->get_payment()->get_id() );
		$this->assertEquals( 10.00, $this->refunds[0]->get_amount()->get_value() );
		$this->assertSame( MeprTransaction::$refunded_str, ( new MeprTransaction( $transaction->id ) )->status );
	}
}
