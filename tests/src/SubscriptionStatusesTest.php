<?php
/**
 * Subscription statuses test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress;

use MeprSubscription;
use PHPUnit\Framework\Attributes\DataProvider;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Subscription statuses test
 *
 * @version 2.0.1
 * @since   2.0.1
 */
class SubscriptionStatusesTest extends TestCase {
	/**
	 * Test transform.
	 *
	 * @param string $memberpress_status MemberPress status.
	 * @param string $expected           Expected WordPress Pay status.
	 */
	#[DataProvider( 'status_matrix_provider' )]
	public function test_transform( $memberpress_status, $expected ) {
		$status = SubscriptionStatuses::transform( $memberpress_status );

		$this->assertEquals( $expected, $status );
	}

	/**
	 * Status matrix provider.
	 *
	 * @return array
	 */
	public static function status_matrix_provider() {
		return [
			[ MeprSubscription::$pending_str, SubscriptionStatus::OPEN ],
			[ MeprSubscription::$active_str, SubscriptionStatus::ACTIVE ],
			[ MeprSubscription::$suspended_str, null ],
			[ MeprSubscription::$cancelled_str, SubscriptionStatus::CANCELLED ],
			[ 'not existing status', null ],
		];
	}
}
