<?php
/**
 * Gateway first payment test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways;

use MeprCheckoutCtrl;
use MeprCoupon;
use MeprGatewayException;
use MeprProduct;
use MeprTaxRate;
use MeprTransaction;
use MeprUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use Pronamic\WordPress\Pay\AbstractGatewayIntegration;
use Pronamic\WordPress\Pay\Core\Gateway as Core_Gateway;
use Pronamic\WordPress\Pay\Core\PaymentMethod;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Pronamic\WordPress\Pay\GatewayIntegrations;
use Pronamic\WordPress\Pay\Payments\Payment;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gateway first payment test
 */
class GatewayFirstPaymentTest extends TestCase {
	/**
	 * The gateway integrations of Pronamic Pay, restored after each test.
	 *
	 * @var GatewayIntegrations
	 */
	private $gateway_integrations;

	/**
	 * The ID of a Pronamic Pay gateway configuration that supports recurring
	 * payments with direct debit via iDEAL.
	 *
	 * @var int
	 */
	private $config_id;

	/**
	 * Set up a Pronamic Pay gateway that starts payments without a payment
	 * provider.
	 */
	protected function set_up() {
		parent::set_up();

		$plugin = \pronamic_pay_plugin();

		$this->gateway_integrations = $plugin->gateway_integrations;

		$plugin->gateway_integrations = new GatewayIntegrations(
			[
				new class( [ 'id' => 'test' ] ) extends AbstractGatewayIntegration {
					/**
					 * Get gateway.
					 *
					 * @param int $post_id Gateway configuration post ID.
					 * @return Core_Gateway
					 */
					public function get_gateway( $post_id ) {
						$gateway = new class() extends Core_Gateway {
							/**
							 * Construct gateway.
							 */
							public function __construct() {
								parent::__construct();

								$payment_method = new PaymentMethod( PaymentMethods::DIRECT_DEBIT_IDEAL );

								$payment_method->add_support( 'recurring' );

								$this->register_payment_method( $payment_method );
							}

							/**
							 * Redirect to the payment provider, which ends the
							 * request.
							 *
							 * @link https://github.com/pronamic/wp-pay-core/blob/v4.36.0/src/Core/Gateway.php#L274-L308
							 * @param Payment $payment Payment.
							 * @return void
							 * @throws \RuntimeException Throws an exception in place of the exit.
							 */
							public function redirect( Payment $payment ) {
								throw new \RuntimeException( 'Redirect.' );
							}
						};

						$gateway->add_support( 'recurring' );

						return $gateway;
					}
				},
			]
		);

		$this->config_id = \wp_insert_post(
			[
				'post_type'   => 'pronamic_gateway',
				'post_title'  => 'Test',
				'post_status' => 'publish',
			]
		);

		\update_post_meta( $this->config_id, '_pronamic_gateway_id', 'test' );

		/**
		 * Pronamic Pay makes the first gateway configuration the default
		 * configuration, a MemberPress gateway without a configuration
		 * would use it.
		 */
		\delete_option( 'pronamic_pay_config_id' );
	}

	/**
	 * Restore the gateway integrations and the tax settings of MemberPress.
	 *
	 * The tables of MemberPress are not reset between test runs.
	 */
	protected function tear_down() {
		\pronamic_pay_plugin()->gateway_integrations = $this->gateway_integrations;

		\wp_delete_post( $this->config_id, true );

		MeprTaxRate::destroy_all();

		\delete_option( 'mepr_calculate_taxes' );
		\delete_option( 'mepr_tax_calc_type' );
		\delete_option( 'mepr_tax_default_address' );
		\delete_option( 'mepr_biz_country' );

		parent::tear_down();
	}

	/**
	 * Let MemberPress calculate 21% tax, with the address of the merchant.
	 *
	 * @param string $tax_calc_type Prices are entered `inclusive` or `exclusive` of tax.
	 * @return void
	 */
	private function enable_taxes( $tax_calc_type ) {
		$tax_rate = new MeprTaxRate();

		$tax_rate->tax_country = 'NL';
		$tax_rate->tax_rate    = 21.00;
		$tax_rate->tax_desc    = 'VAT';

		$tax_rate->store();

		\update_option( 'mepr_calculate_taxes', true );
		\update_option( 'mepr_tax_calc_type', $tax_calc_type );
		\update_option( 'mepr_tax_default_address', 'merchant' );
		\update_option( 'mepr_biz_country', 'NL' );
	}

	/**
	 * Create a membership of 195.00, with an optional trial of 14 days.
	 *
	 * @param string     $period_type  Period type, `years` or `lifetime`.
	 * @param float|null $trial_amount Amount of the trial, 0.00 for a free trial, or `null` without a trial.
	 * @return MeprProduct
	 */
	private function create_product( $period_type, $trial_amount ) {
		$product = new MeprProduct();

		$product->post_title  = 'Membership';
		$product->price       = 195.00;
		$product->period      = 1;
		$product->period_type = $period_type;

		if ( null !== $trial_amount ) {
			$product->trial        = true;
			$product->trial_days   = 14;
			$product->trial_amount = $trial_amount;
		}

		$product->store();

		return $product;
	}

	/**
	 * Create a coupon for a membership: a discount of 39.00, or a trial of
	 * 0 days for 5.00.
	 *
	 * @param MeprProduct $product       Membership.
	 * @param string      $discount_mode Discount mode, `standard`, `first-payment` or `trial-override`.
	 * @return MeprCoupon
	 */
	private function create_coupon( MeprProduct $product, $discount_mode ) {
		$coupon = new MeprCoupon();

		$coupon->post_title     = 'COUPON' . $product->ID;
		$coupon->post_status    = 'publish';
		$coupon->valid_products = [ $product->ID ];
		$coupon->discount_mode  = $discount_mode;

		if ( 'first-payment' === $discount_mode ) {
			$coupon->first_payment_discount_type   = 'dollar';
			$coupon->first_payment_discount_amount = 39.00;
		} elseif ( 'trial-override' === $discount_mode ) {
			$coupon->trial_days   = 0;
			$coupon->trial_amount = 5.00;
		} else {
			$coupon->discount_type   = 'dollar';
			$coupon->discount_amount = 39.00;
		}

		$coupon->store();

		return $coupon;
	}

	/**
	 * Create the pending MemberPress transaction of a checkout.
	 *
	 * MemberPress prepares the transaction and the subscription when the
	 * signup form is submitted. The transaction of a subscription with a trial
	 * gets the figures of the first period.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L782-L833
	 * @param Gateway         $gateway MemberPress gateway.
	 * @param MeprProduct     $product Membership.
	 * @param MeprCoupon|bool $coupon  Coupon, or `false` without a coupon.
	 * @return MeprTransaction
	 */
	private function create_memberpress_transaction( Gateway $gateway, MeprProduct $product, $coupon = false ) {
		list( $transaction, $subscription ) = MeprCheckoutCtrl::prepare_transaction( $product, 0, 1, $gateway->id, $coupon );

		if ( null !== $subscription && $subscription->trial && $subscription->trial_days > 0 ) {
			$transaction->apply_amount_breakdown( $subscription->first_period_breakdown() );

			$transaction->store();
		}

		return $transaction;
	}

	/**
	 * Get the stored amount, tax amount, total and expiry of a MemberPress
	 * transaction.
	 *
	 * @param MeprTransaction $transaction MemberPress transaction.
	 * @return array<string, string>
	 */
	private function get_stored_transaction( MeprTransaction $transaction ) {
		$transaction = new MeprTransaction( $transaction->id );

		return [
			'amount'     => \number_format( (float) $transaction->amount, 2, '.', '' ),
			'tax_amount' => \number_format( (float) $transaction->tax_amount, 2, '.', '' ),
			'total'      => \number_format( (float) $transaction->total, 2, '.', '' ),
			'expires_at' => $transaction->expires_at,
		];
	}

	/**
	 * Get the expiry that MemberPress stores for a moment from now: the end
	 * of that day.
	 *
	 * @param string|null $expires Moment from now, such as `+14 days`, or `null` for a lifetime.
	 * @return string
	 */
	private function get_expires_at( $expires ) {
		if ( null === $expires ) {
			return MeprUtils::db_lifetime();
		}

		return \gmdate( 'Y-m-d 23:59:59', \strtotime( $expires ) );
	}

	/**
	 * Start the first payment of a checkout, up to the redirect to the
	 * payment provider.
	 *
	 * @param Gateway     $gateway       MemberPress gateway.
	 * @param string      $tax_calc_type Prices are entered `inclusive` or `exclusive` of tax.
	 * @param string      $period_type   Period type of the membership, `years` or `lifetime`.
	 * @param float|null  $trial_amount  Amount of the trial of the membership, or `null` without a trial.
	 * @param string|null $discount_mode Discount mode of the coupon, or `null` without a coupon.
	 * @return MeprTransaction
	 */
	private function start_first_payment( Gateway $gateway, $tax_calc_type, $period_type, $trial_amount, $discount_mode ) {
		$this->enable_taxes( $tax_calc_type );

		$product = $this->create_product( $period_type, $trial_amount );

		$coupon = ( null === $discount_mode ) ? false : $this->create_coupon( $product, $discount_mode );

		$gateway->load( [ 'config_id' => $this->config_id ] );

		$transaction = $this->create_memberpress_transaction( $gateway, $product, $coupon );

		$exception = null;

		try {
			$gateway->process_payment_form( $transaction );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Redirect.', $exception->getMessage() );
		}

		$this->assertInstanceOf( \RuntimeException::class, $exception );

		return $transaction;
	}

	/**
	 * Test that a MemberPress transaction has one Pronamic Pay payment, with
	 * the tax amount and the total of the transaction.
	 *
	 * @param MeprTransaction $transaction MemberPress transaction.
	 * @param string          $tax_amount  Expected tax amount.
	 * @param string          $total       Expected total.
	 * @return Payment
	 */
	private function assert_payment( MeprTransaction $transaction, $tax_amount, $total ) {
		$payments = \get_pronamic_payments_by_source( 'memberpress_transaction', $transaction->id );

		$this->assertCount( 1, $payments );

		$payment = \reset( $payments );

		$total_amount = $payment->get_total_amount();

		$this->assertSame(
			[
				'tax_amount' => $tax_amount,
				'total'      => $total,
			],
			[
				'tax_amount' => \number_format( (float) $total_amount->get_tax_value(), 2, '.', '' ),
				'total'      => \number_format( (float) $total_amount->get_value(), 2, '.', '' ),
			]
		);

		return $payment;
	}

	/**
	 * Test the first payment of a checkout: the amount, tax amount, total and
	 * expiry of the stored MemberPress transaction, and the Pronamic Pay
	 * payment and subscription that are built from it.
	 *
	 * The first payment of a subscription with a trial is the trial, also
	 * when a coupon gives a discount on the first payment: MemberPress turns
	 * that discount into a paid trial of one period. A trial of 0 days is not
	 * a trial for the checkout of MemberPress: the first payment is the first
	 * regular payment and the transaction expires at the end of the first
	 * regular period.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L1330-L1366
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L3846-L3852
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/13
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/17
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/100
	 * @param string            $tax_calc_type Prices are entered `inclusive` or `exclusive` of tax.
	 * @param string            $period_type   Period type of the membership, `years` or `lifetime`.
	 * @param float|null        $trial_amount  Amount of the trial of the membership, or `null` without a trial.
	 * @param string|null       $discount_mode Discount mode of the coupon, or `null` without a coupon.
	 * @param string            $amount        Expected amount.
	 * @param string            $tax_amount    Expected tax amount.
	 * @param string            $total         Expected total.
	 * @param string|null       $expires       Expected expiry from now, or `null` for a lifetime.
	 * @param array<int, mixed> $phases        Expected kind and amount of the Pronamic Pay subscription phases.
	 */
	#[DataProvider( 'provider_first_payment' )]
	public function test_first_payment( $tax_calc_type, $period_type, $trial_amount, $discount_mode, $amount, $tax_amount, $total, $expires, $phases ) {
		$gateway = new DirectDebitIDealGateway();

		$transaction = $this->start_first_payment( $gateway, $tax_calc_type, $period_type, $trial_amount, $discount_mode );

		$this->assertTrue( $gateway->can( 'subscription-trial-payment' ) );

		$this->assertSame(
			[
				'amount'     => $amount,
				'tax_amount' => $tax_amount,
				'total'      => $total,
				'expires_at' => $this->get_expires_at( $expires ),
			],
			$this->get_stored_transaction( $transaction )
		);

		$payment = $this->assert_payment( $transaction, $tax_amount, $total );

		/**
		 * The member has access until the MemberPress transaction expires,
		 * that is the day of the next Pronamic Pay payment.
		 */
		$subscriptions = $payment->get_subscriptions();

		$this->assertCount( ( [] === $phases ) ? 0 : 1, $subscriptions );

		foreach ( $subscriptions as $subscription ) {
			$this->assertSame(
				$phases,
				\array_map(
					fn( $phase ) => [ $phase->is_trial() ? 'trial' : 'regular', \number_format( $phase->get_amount()->get_value(), 2, '.', '' ) ],
					$subscription->get_phases()
				)
			);

			$this->assertSame(
				\substr( $this->get_expires_at( $expires ), 0, 10 ),
				$subscription->get_next_payment_date()->format( 'Y-m-d' )
			);
		}
	}

	/**
	 * Provider of first payments.
	 *
	 * @return array<string, array<int, mixed>>
	 */
	public static function provider_first_payment() {
		return [
			'paid trial, prices excluding tax'           => [ 'exclusive', 'years', 10.00, null, '10.00', '2.10', '12.10', '+14 days', [ [ 'trial', '12.10' ], [ 'regular', '235.95' ] ] ],
			'paid trial, prices including tax'           => [ 'inclusive', 'years', 10.00, null, '8.26', '1.74', '10.00', '+14 days', [ [ 'trial', '10.00' ], [ 'regular', '195.00' ] ] ],
			'free trial, prices including tax'           => [ 'inclusive', 'years', 0.00, null, '0.00', '0.00', '0.00', '+14 days', [ [ 'trial', '0.00' ], [ 'regular', '195.00' ] ] ],
			'first payment coupon, prices excluding tax' => [ 'exclusive', 'years', null, 'first-payment', '156.00', '32.76', '188.76', '+1 year', [ [ 'trial', '188.76' ], [ 'regular', '235.95' ] ] ],
			'first payment coupon, prices including tax' => [ 'inclusive', 'years', null, 'first-payment', '128.93', '27.07', '156.00', '+1 year', [ [ 'trial', '156.00' ], [ 'regular', '195.00' ] ] ],
			'trial of 0 days, prices including tax'      => [ 'inclusive', 'years', null, 'trial-override', '161.16', '33.84', '195.00', '+1 year', [ [ 'regular', '195.00' ] ] ],
			'no trial, prices excluding tax'             => [ 'exclusive', 'years', null, null, '195.00', '40.95', '235.95', '+1 year', [ [ 'regular', '235.95' ] ] ],
			'no trial, prices including tax'             => [ 'inclusive', 'years', null, null, '161.16', '33.84', '195.00', '+1 year', [ [ 'regular', '195.00' ] ] ],
			'no trial, coupon, prices including tax'     => [ 'inclusive', 'years', null, 'standard', '128.93', '27.07', '156.00', '+1 year', [ [ 'regular', '156.00' ] ] ],
			'one-time payment, prices including tax'     => [ 'inclusive', 'lifetime', null, null, '161.16', '33.84', '195.00', null, [] ],
		];
	}

	/**
	 * Test that the figures of a paid trial do not depend on the start of
	 * the payment.
	 *
	 * The gateway stores the transaction of a trial before it starts the
	 * payment. The figures have to be right at that moment, without the
	 * invoice of MemberPress being rendered for the payment: the transaction
	 * keeps them when the payment can not be started.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/100
	 */
	public function test_paid_trial_without_payment() {
		$this->enable_taxes( 'inclusive' );

		$product = $this->create_product( 'years', 10.00 );

		// The gateway configuration does not exist.
		$gateway = new DirectDebitIDealGateway();

		$gateway->load( [] );

		$transaction = $this->create_memberpress_transaction( $gateway, $product );

		$exception = null;

		try {
			$gateway->process_create_subscription( $transaction );
		} catch ( MeprGatewayException $exception ) {
			$this->assertSame( [], \get_pronamic_payments_by_source( 'memberpress_transaction', $transaction->id ) );
		}

		$this->assertInstanceOf( MeprGatewayException::class, $exception );

		$this->assertSame(
			[
				'amount'     => '8.26',
				'tax_amount' => '1.74',
				'total'      => '10.00',
				'expires_at' => $this->get_expires_at( '+14 days' ),
			],
			$this->get_stored_transaction( $transaction )
		);
	}
}
