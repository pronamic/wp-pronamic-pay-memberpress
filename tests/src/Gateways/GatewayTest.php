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
use MeprTransaction;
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
}
