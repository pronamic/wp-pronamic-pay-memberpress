<?php
/**
 * Deprecated gateways test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways;

use MeprGatewayFactory;
use MeprOptionsHelper;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Deprecated gateways test
 *
 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/115
 */
class DeprecatedGatewaysTest extends TestCase {
	/**
	 * Test that the gateways of the payment methods that payment providers no
	 * longer offer are marked as deprecated in the list of gateways.
	 *
	 * A site owner chooses a gateway from this list when adding a payment
	 * method in the MemberPress settings, MemberPress shows the name of each
	 * gateway in it.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprGatewayFactory.php#L46-L72
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/helpers/MeprOptionsHelper.php#L162-L216
	 */
	public function test_deprecated_gateways_are_marked_in_the_list_of_gateways() {
		$gateways = MeprGatewayFactory::all();

		$this->assertSame(
			'Pronamic - ' . PaymentMethods::get_name( PaymentMethods::BITCOIN ) . ' (deprecated)',
			$gateways['MeprBitcoinGateway']
		);

		$this->assertSame(
			'Pronamic - ' . PaymentMethods::get_name( PaymentMethods::DIRECT_DEBIT_SOFORT ) . ' (deprecated)',
			$gateways['MeprDirectDebitSofortGateway']
		);

		$this->assertSame(
			'Pronamic - ' . PaymentMethods::get_name( PaymentMethods::GIROPAY ) . ' (deprecated)',
			$gateways['MeprGiropayGateway']
		);

		$this->assertSame(
			'Pronamic - ' . PaymentMethods::get_name( PaymentMethods::SOFORT ) . ' (deprecated)',
			$gateways['MeprSofortGateway']
		);
	}

	/**
	 * Test that the other gateways are not marked as deprecated.
	 */
	public function test_other_gateways_are_not_marked() {
		$gateways = MeprGatewayFactory::all();

		unset(
			$gateways['MeprBitcoinGateway'],
			$gateways['MeprDirectDebitSofortGateway'],
			$gateways['MeprGiropayGateway'],
			$gateways['MeprSofortGateway']
		);

		foreach ( $gateways as $class_alias => $name ) {
			$this->assertStringNotContainsString( 'deprecated', $name, $class_alias );
		}

		$this->assertSame( 'Pronamic', $gateways['MeprPronamicGateway'] );

		$this->assertSame(
			'Pronamic - ' . PaymentMethods::get_name( PaymentMethods::IDEAL ),
			$gateways['MeprIDealGateway']
		);
	}

	/**
	 * Test that the label of a deprecated gateway is unchanged.
	 *
	 * Members see the label of a payment method at checkout and on the account
	 * page, the site owner enters it in the MemberPress settings. It does not
	 * follow the name of the gateway.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/helpers/MeprOptionsHelper.php#L393-L404
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/views/account/payments.php#L44
	 */
	public function test_label_of_deprecated_gateway_is_unchanged() {
		$class_aliases = [
			'MeprBitcoinGateway',
			'MeprDirectDebitSofortGateway',
			'MeprGiropayGateway',
			'MeprSofortGateway',
		];

		foreach ( $class_aliases as $class_alias ) {
			$gateway = MeprGatewayFactory::fetch( $class_alias );

			$this->assertSame( '', $gateway->label, $class_alias );

			$gateway = MeprGatewayFactory::fetch(
				$class_alias,
				[
					'id'    => 'pronamic-deprecated',
					'label' => 'Label of the site owner',
				]
			);

			$this->assertSame( 'Label of the site owner', $gateway->label, $class_alias );

			$this->assertStringContainsString(
				'<span class="mepr-payment-method-label-text">Label of the site owner</span>',
				MeprOptionsHelper::payment_methods_radios( [ $gateway ] ),
				$class_alias
			);
		}
	}
}
