<?php
/**
 * Extension late status update test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress;

use MeprEvent;
use MeprOptions;
use MeprProduct;
use MeprSubscription;
use MeprTransaction;
use MeprUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use Pronamic\WordPress\Pay\AbstractGatewayIntegration;
use Pronamic\WordPress\Pay\Core\Gateway as PronamicGateway;
use Pronamic\WordPress\Pay\GatewayIntegrations;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Pronamic\WordPress\Pay\Refunds\Refund;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Extension late status update test
 *
 * A status update of a payment that comes in when the MemberPress
 * transaction is no longer pending, such as the status of another payment
 * of the same transaction.
 *
 * MemberPress processes the payment form of a transaction as long as the
 * transaction is pending, so a member who submits the form a second time,
 * before the first payment is paid, cancelled or expired, starts a second
 * payment for the same transaction.
 *
 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/121
 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L512-L521
 */
class ExtensionLateStatusUpdateTest extends TestCase {
	/**
	 * Gateway integrations of Pronamic Pay, restored after each test.
	 *
	 * @var GatewayIntegrations
	 */
	private $gateway_integrations;

	/**
	 * Class names of the MemberPress emails that were sent in a test.
	 *
	 * @var string[]
	 */
	private $emails = [];

	/**
	 * Set up, with a Pronamic payment method in MemberPress for a Pronamic
	 * Pay gateway that supports refunds.
	 */
	protected function set_up() {
		parent::set_up();

		$this->gateway_integrations = \pronamic_pay_plugin()->gateway_integrations;

		$gateway = new class() extends PronamicGateway {
			/**
			 * Construct gateway.
			 */
			public function __construct() {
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

		$this->emails = [];

		\add_action( 'mepr_email_sent', [ $this, 'remember_email' ] );
	}

	/**
	 * Tear down.
	 */
	protected function tear_down() {
		\remove_action( 'mepr_email_sent', [ $this, 'remember_email' ] );

		$mepr_options = MeprOptions::fetch();

		unset( $mepr_options->integrations['pronamic-test'] );

		$mepr_options->payment_methods( true, true );

		\pronamic_pay_plugin()->gateway_integrations = $this->gateway_integrations;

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
	 * Count the failed transaction emails that were sent in a test, to the
	 * member and to the administrator.
	 *
	 * @return int
	 */
	private function count_failed_transaction_emails() {
		return \count( \array_intersect( $this->emails, [ 'MeprUserFailedTxnEmail', 'MeprAdminFailedTxnEmail' ] ) );
	}

	/**
	 * Count the events of MemberPress for a failed transaction, MemberPress
	 * keeps one event of a kind for a transaction.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/data/events.php#L71-L73
	 * @param MeprTransaction $transaction MemberPress transaction.
	 * @return int
	 */
	private function count_failed_transaction_events( MeprTransaction $transaction ) {
		return (int) MeprEvent::get_count_by_event_and_evt_id_and_evt_id_type( 'transaction-failed', $transaction->id, MeprEvent::$transactions_str );
	}

	/**
	 * Payment statuses of a payment that is not paid.
	 *
	 * @return array<string, array{string}>
	 */
	public static function unpaid_payment_status_provider() {
		return [
			'failure'   => [ PaymentStatus::FAILURE ],
			'cancelled' => [ PaymentStatus::CANCELLED ],
			'expired'   => [ PaymentStatus::EXPIRED ],
		];
	}

	/**
	 * Test that a refunded transaction stays refunded, without the notices
	 * of a failed transaction, when another payment of the transaction, that
	 * was never paid, fails, is cancelled or expires.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/121
	 * @param string $status Payment status.
	 */
	#[DataProvider( 'unpaid_payment_status_provider' )]
	public function test_refunded_transaction_stays_refunded( $status ) {
		$transaction = $this->create_memberpress_transaction();

		$first_payment  = $this->submit_payment_form( $transaction );
		$second_payment = $this->submit_payment_form( $transaction );

		$this->assertNotSame( $first_payment->get_id(), $second_payment->get_id() );

		$this->update_payment_status( $first_payment, PaymentStatus::SUCCESS );

		// An administrator refunds the transaction in MemberPress.
		( new MeprTransaction( $transaction->id ) )->refund();

		$this->assertSame( MeprTransaction::$refunded_str, ( new MeprTransaction( $transaction->id ) )->status );

		$this->update_payment_status( $second_payment, $status );

		$this->assertSame( MeprTransaction::$refunded_str, ( new MeprTransaction( $transaction->id ) )->status );
		$this->assertSame( 0, $this->count_failed_transaction_emails() );
		$this->assertSame( 0, $this->count_failed_transaction_events( $transaction ) );
	}

	/**
	 * Test that a refunded transaction is complete again when another
	 * payment of the transaction is paid: the member paid a second time and
	 * gets access for it, as with the PayPal Standard gateway of MemberPress,
	 * that completes the transaction of a completed payment without a look
	 * at its status.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprPayPalStandardGateway.php#L545-L580
	 */
	public function test_refunded_transaction_completes_when_other_payment_is_paid() {
		$transaction = $this->create_memberpress_transaction();

		$first_payment  = $this->submit_payment_form( $transaction );
		$second_payment = $this->submit_payment_form( $transaction );

		$this->update_payment_status( $first_payment, PaymentStatus::SUCCESS );

		( new MeprTransaction( $transaction->id ) )->refund();

		$this->assertSame( MeprTransaction::$refunded_str, ( new MeprTransaction( $transaction->id ) )->status );

		$this->update_payment_status( $second_payment, PaymentStatus::SUCCESS );

		$this->assertSame( MeprTransaction::$complete_str, ( new MeprTransaction( $transaction->id ) )->status );
	}

	/**
	 * Test that a complete transaction stays complete, without the notices
	 * of a failed transaction, when another payment of the transaction
	 * fails, is cancelled or expires.
	 *
	 * @param string $status Payment status.
	 */
	#[DataProvider( 'unpaid_payment_status_provider' )]
	public function test_complete_transaction_stays_complete( $status ) {
		$transaction = $this->create_memberpress_transaction();

		$first_payment  = $this->submit_payment_form( $transaction );
		$second_payment = $this->submit_payment_form( $transaction );

		$this->update_payment_status( $first_payment, PaymentStatus::SUCCESS );
		$this->update_payment_status( $second_payment, $status );

		$this->assertSame( MeprTransaction::$complete_str, ( new MeprTransaction( $transaction->id ) )->status );
		$this->assertSame( 0, $this->count_failed_transaction_emails() );
		$this->assertSame( 0, $this->count_failed_transaction_events( $transaction ) );
	}

	/**
	 * Test that every failed payment of a transaction sends the notices of
	 * a failed transaction, also when the transaction already failed. The
	 * gateways of MemberPress send the notices for every failed charge as
	 * well, without a look at the status of the transaction.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L3310-L3318
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L3385
	 */
	public function test_failed_transaction_fails_again() {
		$transaction = $this->create_memberpress_transaction();

		$first_payment  = $this->submit_payment_form( $transaction );
		$second_payment = $this->submit_payment_form( $transaction );

		$this->update_payment_status( $first_payment, PaymentStatus::FAILURE );

		$this->assertSame( MeprTransaction::$failed_str, ( new MeprTransaction( $transaction->id ) )->status );
		$this->assertSame( 2, $this->count_failed_transaction_emails() );
		$this->assertSame( 1, $this->count_failed_transaction_events( $transaction ) );

		$this->update_payment_status( $second_payment, PaymentStatus::FAILURE );

		$this->assertSame( MeprTransaction::$failed_str, ( new MeprTransaction( $transaction->id ) )->status );
		$this->assertSame( 4, $this->count_failed_transaction_emails() );
		$this->assertSame( 1, $this->count_failed_transaction_events( $transaction ) );
	}

	/**
	 * Test that a failed transaction is complete, and gives the member
	 * access, when another payment of the transaction is paid after the
	 * first payment failed: the member paid.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprPayPalStandardGateway.php#L545-L580
	 */
	public function test_failed_transaction_completes_when_other_payment_is_paid() {
		$transaction = $this->create_memberpress_transaction();

		$first_payment  = $this->submit_payment_form( $transaction );
		$second_payment = $this->submit_payment_form( $transaction );

		$this->update_payment_status( $first_payment, PaymentStatus::FAILURE );

		$this->assertSame( MeprTransaction::$failed_str, ( new MeprTransaction( $transaction->id ) )->status );
		$this->assertFalse( ( new MeprTransaction( $transaction->id ) )->is_active() );

		$this->emails = [];

		$this->update_payment_status( $second_payment, PaymentStatus::SUCCESS );

		$this->assertSame( MeprTransaction::$complete_str, ( new MeprTransaction( $transaction->id ) )->status );
		$this->assertTrue( ( new MeprTransaction( $transaction->id ) )->is_active() );
		$this->assertContains( 'MeprUserReceiptEmail', $this->emails );
	}

	/**
	 * Test that the confirmed transaction of a renewal, that MemberPress
	 * gives access for while the direct debit is collected, fails with the
	 * notices of a failed transaction when the direct debit fails.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/25
	 */
	public function test_confirmed_renewal_transaction_fails() {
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

		// The paid transaction of the first period.
		$first_transaction = new MeprTransaction();

		$first_transaction->user_id         = 1;
		$first_transaction->product_id      = $product->ID;
		$first_transaction->subscription_id = $memberpress_subscription->id;
		$first_transaction->gateway         = 'pronamic-test';
		$first_transaction->status          = MeprTransaction::$complete_str;
		$first_transaction->expires_at      = MeprUtils::ts_to_mysql_date( \time() + MeprUtils::days( 1 ) );

		$first_transaction->store();

		// The direct debit of the renewal, the extension creates the confirmed transaction for it.
		$payment = new Payment();

		$payment->source    = 'memberpress_subscription';
		$payment->source_id = $memberpress_subscription->id;

		$payment->set_meta( 'mollie_sequence_type', 'recurring' );
		$payment->set_status( PaymentStatus::OPEN );

		$payment->save();

		$this->assertSame( 'memberpress_transaction', $payment->get_source() );

		$renewal_transaction = new MeprTransaction( $payment->get_source_id() );

		$this->assertSame( MeprTransaction::$confirmed_str, $renewal_transaction->status );
		$this->assertSame( MeprTransaction::$subscription_confirmation_str, $renewal_transaction->txn_type );

		$this->update_payment_status( $payment, PaymentStatus::FAILURE );

		$renewal_transaction = new MeprTransaction( $renewal_transaction->id );

		$this->assertSame( MeprTransaction::$failed_str, $renewal_transaction->status );
		$this->assertSame( MeprTransaction::$payment_str, $renewal_transaction->txn_type );
		$this->assertSame( 2, $this->count_failed_transaction_emails() );
		$this->assertSame( 1, $this->count_failed_transaction_events( $renewal_transaction ) );
	}
}
