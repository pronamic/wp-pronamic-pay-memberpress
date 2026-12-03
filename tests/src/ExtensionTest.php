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

use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Extension test
 */
class ExtensionTest extends TestCase {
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
