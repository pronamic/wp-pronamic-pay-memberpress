<?php
/**
 * Pronamic test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress;

use MeprProduct;
use MeprSubscription;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Pronamic test
 */
class PronamicTest extends TestCase {
	/**
	 * Test that the interval of the subscription phases follows the period
	 * of the MemberPress subscription, not the period of the membership.
	 *
	 * The period of a membership can be changed after members subscribed.
	 */
	public function test_update_subscription_phases_interval() {
		$product_id = \wp_insert_post(
			[
				'post_type'   => 'memberpressproduct',
				'post_title'  => 'Membership',
				'post_status' => 'publish',
			]
		);

		// The membership was changed from monthly to yearly.
		\update_post_meta( $product_id, MeprProduct::$period_str, 1 );
		\update_post_meta( $product_id, MeprProduct::$period_type_str, 'years' );

		// The member subscribed to the monthly membership.
		$memberpress_subscription = new MeprSubscription();

		$memberpress_subscription->product_id  = $product_id;
		$memberpress_subscription->period      = 1;
		$memberpress_subscription->period_type = 'months';
		$memberpress_subscription->total       = 10.00;
		$memberpress_subscription->created_at  = '2026-01-15 12:00:00';

		$subscription = new Subscription();

		Pronamic::update_subscription_phases( $subscription, $memberpress_subscription );

		$phases = $subscription->get_phases();

		$this->assertCount( 1, $phases );
		$this->assertSame( 'P1M', (string) $phases[0]->get_interval() );
	}
}
