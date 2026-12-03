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
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gateway test
 */
class GatewayTest extends TestCase {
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
}
