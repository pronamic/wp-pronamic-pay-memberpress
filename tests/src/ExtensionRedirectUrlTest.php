<?php
/**
 * Extension redirect URL test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress;

use MeprCtrlFactory;
use MeprOptions;
use MeprProduct;
use MeprRequestErrors;
use MeprSubscription;
use MeprTransaction;
use MeprUtils;
use PHPUnit\Framework\Attributes\DataProvider;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Extension redirect URL test
 *
 * The page a member returns to after a payment that is cancelled, expired
 * or failed.
 *
 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/113
 */
class ExtensionRedirectUrlTest extends TestCase {
	/**
	 * Account page ID of MemberPress before the test.
	 *
	 * @var mixed
	 */
	private $account_page_id;

	/**
	 * Account template setting of MemberPress before the test.
	 *
	 * @var mixed
	 */
	private $account_template;

	/**
	 * Set up, with a Pronamic payment method and an account page in
	 * MemberPress.
	 *
	 * The options are stored: MemberPress reads them again from the database
	 * when a membership is saved.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/helpers/MeprProactiveSupportHelper.php#L646-L654
	 */
	public function set_up() {
		parent::set_up();

		$mepr_options = MeprOptions::fetch();

		$this->account_page_id  = $mepr_options->account_page_id;
		$this->account_template = $mepr_options->design_enable_account_template;

		$mepr_options->integrations['pronamic-test'] = [
			'id'      => 'pronamic-test',
			'gateway' => 'MeprPronamicGateway',
		];

		$mepr_options->account_page_id = \wp_insert_post(
			[
				'post_type'   => 'page',
				'post_status' => 'publish',
				'post_title'  => 'Account',
			]
		);

		$mepr_options->store( false );

		$mepr_options->payment_methods( true, true );
	}

	/**
	 * Tear down.
	 */
	public function tear_down() {
		$mepr_options = MeprOptions::fetch();

		\wp_delete_post( (int) $mepr_options->account_page_id, true );

		$mepr_options->account_page_id                = $this->account_page_id;
		$mepr_options->design_enable_account_template = $this->account_template;

		unset( $mepr_options->integrations['pronamic-test'] );

		$mepr_options->store( false );

		$mepr_options->payment_methods( true, true );

		unset( $_GET['mepr_error_key'] );

		MeprRequestErrors::set( 'pronamic_pay_account_subscriptions', [] );

		\wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * Statuses of a payment that is not paid.
	 *
	 * @return array<string, array{string}>
	 */
	public static function not_paid_status_provider() {
		return [
			'cancelled' => [ PaymentStatus::CANCELLED ],
			'expired'   => [ PaymentStatus::EXPIRED ],
			'failure'   => [ PaymentStatus::FAILURE ],
		];
	}

	/**
	 * Create a stored membership.
	 *
	 * @return MeprProduct
	 */
	private function create_memberpress_product() {
		$product = new MeprProduct();

		$product->post_title  = 'Membership';
		$product->price       = 10.00;
		$product->period      = 1;
		$product->period_type = 'months';

		$product->store();

		return $product;
	}

	/**
	 * Create a stored MemberPress subscription.
	 *
	 * @param MeprProduct $product Membership.
	 * @param string      $status  MemberPress subscription status.
	 * @return MeprSubscription
	 */
	private function create_memberpress_subscription( MeprProduct $product, $status ) {
		$memberpress_subscription = new MeprSubscription();

		$memberpress_subscription->user_id    = 1;
		$memberpress_subscription->product_id = $product->ID;
		$memberpress_subscription->price      = 10.00;
		$memberpress_subscription->total      = 10.00;
		$memberpress_subscription->gateway    = 'pronamic-test';
		$memberpress_subscription->status     = $status;

		$memberpress_subscription->store();

		return $memberpress_subscription;
	}

	/**
	 * Create a stored MemberPress transaction.
	 *
	 * @param MeprProduct           $product                  Membership.
	 * @param string                $status                   MemberPress transaction status.
	 * @param MeprSubscription|null $memberpress_subscription MemberPress subscription.
	 * @return MeprTransaction
	 */
	private function create_memberpress_transaction( MeprProduct $product, $status, $memberpress_subscription = null ) {
		$memberpress_transaction = new MeprTransaction();

		$memberpress_transaction->user_id    = 1;
		$memberpress_transaction->product_id = $product->ID;
		$memberpress_transaction->gateway    = 'pronamic-test';
		$memberpress_transaction->status     = $status;
		$memberpress_transaction->expires_at = MeprUtils::ts_to_mysql_date( \time() + MeprUtils::days( 30 ) );

		if ( null !== $memberpress_subscription ) {
			$memberpress_transaction->subscription_id = $memberpress_subscription->id;
		}

		$memberpress_transaction->store();

		return $memberpress_transaction;
	}

	/**
	 * Get the URL a member returns to for a payment of a MemberPress
	 * transaction that gets a status, as Pronamic Pay does when the member
	 * returns from the payment provider.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Plugin.php#L341-L403
	 * @param MeprTransaction $memberpress_transaction MemberPress transaction.
	 * @param string          $status                  Payment status.
	 * @return string
	 */
	private function get_return_redirect_url( MeprTransaction $memberpress_transaction, $status ) {
		$payment = new Payment();

		$payment->source    = 'memberpress_transaction';
		$payment->source_id = $memberpress_transaction->id;

		$payment->set_status( PaymentStatus::OPEN );

		$payment->save();

		$payment->set_status( $status );

		$payment->save();

		return $payment->get_return_redirect_url();
	}

	/**
	 * Create a renewal of an active MemberPress subscription with a paid
	 * first period, and get the URL the member returns to.
	 *
	 * @param string $status             Payment status.
	 * @param string $transaction_status Status of the MemberPress transaction of the renewal.
	 * @return string
	 */
	private function get_renewal_return_redirect_url( $status, $transaction_status ) {
		$product = $this->create_memberpress_product();

		$memberpress_subscription = $this->create_memberpress_subscription( $product, MeprSubscription::$active_str );

		$this->create_memberpress_transaction( $product, MeprTransaction::$complete_str, $memberpress_subscription );

		$renewal = $this->create_memberpress_transaction( $product, $transaction_status, $memberpress_subscription );

		return $this->get_return_redirect_url( $renewal, $status );
	}

	/**
	 * Assert that a URL is the given URL with the key of a kept error.
	 *
	 * @param string $expected Expected URL, without the key.
	 * @param string $url      URL.
	 * @return void
	 */
	private function assert_url_with_error_key( $expected, $url ) {
		$this->assertSame( $expected, \remove_query_arg( 'mepr_error_key', $url ) );
		$this->assertMatchesRegularExpression( '/[?&]mepr_error_key=[0-9a-f-]{36}$/', $url );
	}

	/**
	 * Test that a one-time payment that is not paid returns the member to
	 * the membership page with the error, so the member can check out again.
	 *
	 * @param string $status Payment status.
	 */
	#[DataProvider( 'not_paid_status_provider' )]
	public function test_one_time_payment_not_paid( $status ) {
		$product = $this->create_memberpress_product();

		$memberpress_transaction = $this->create_memberpress_transaction( $product, MeprTransaction::$pending_str );

		$url = $this->get_return_redirect_url( $memberpress_transaction, $status );

		$this->assert_url_with_error_key( $product->url(), $url );
	}

	/**
	 * Test that the first payment of a subscription that is not paid
	 * returns the member to the membership page with the error, so the
	 * member can check out again.
	 *
	 * @param string $status Payment status.
	 */
	#[DataProvider( 'not_paid_status_provider' )]
	public function test_first_payment_of_subscription_not_paid( $status ) {
		$product = $this->create_memberpress_product();

		$memberpress_subscription = $this->create_memberpress_subscription( $product, MeprSubscription::$pending_str );

		$memberpress_transaction = $this->create_memberpress_transaction( $product, MeprTransaction::$pending_str, $memberpress_subscription );

		$url = $this->get_return_redirect_url( $memberpress_transaction, $status );

		$this->assert_url_with_error_key( $product->url(), $url );
	}

	/**
	 * Test that a renewal on the renewal page of Pronamic Pay that is not
	 * paid returns the member to the subscriptions of the account page with
	 * the error. The membership page is the signup form, a checkout there
	 * starts a new MemberPress subscription next to the existing one.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/113
	 * @param string $status Payment status.
	 */
	#[DataProvider( 'not_paid_status_provider' )]
	public function test_renewal_not_paid( $status ) {
		$url = $this->get_renewal_return_redirect_url( $status, MeprTransaction::$pending_str );

		$this->assert_url_with_error_key( MeprOptions::fetch()->account_page_url( 'action=subscriptions' ), $url );
	}

	/**
	 * Test that a renewal by direct debit, with the confirmed transaction
	 * that gives access while the direct debit is pending, has the same
	 * URL as a renewal on the renewal page. Pronamic Pay does not use the
	 * URL for a direct debit, it only redirects a member that returns from
	 * the payment provider.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Plugin.php#L374-L403
	 */
	public function test_direct_debit_renewal_failed() {
		$url = $this->get_renewal_return_redirect_url( PaymentStatus::FAILURE, MeprTransaction::$confirmed_str );

		$this->assert_url_with_error_key( MeprOptions::fetch()->account_page_url( 'action=subscriptions' ), $url );
	}

	/**
	 * Account templates of MemberPress.
	 *
	 * @return array<string, array{bool}>
	 */
	public static function account_template_provider() {
		return [
			'classic'     => [ false ],
			'ReadyLaunch' => [ true ],
		];
	}

	/**
	 * Test that the subscriptions of the account page show the error of a
	 * renewal that is not paid, once.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L646-L704
	 * @param bool $account_template Whether the ReadyLaunch account template is enabled.
	 */
	#[DataProvider( 'account_template_provider' )]
	public function test_account_subscriptions_show_error_of_renewal( $account_template ) {
		$mepr_options = MeprOptions::fetch();

		$mepr_options->design_enable_account_template = $account_template;

		$mepr_options->store( false );

		$url = $this->get_renewal_return_redirect_url( PaymentStatus::CANCELLED, MeprTransaction::$pending_str );

		\parse_str( (string) \wp_parse_url( $url, \PHP_URL_QUERY ), $query );

		$_GET['mepr_error_key'] = $query['mepr_error_key'];

		\wp_set_current_user( 1 );

		$account_controller = MeprCtrlFactory::fetch( 'account' );

		\ob_start();

		$account_controller->subscriptions();

		$output = (string) \ob_get_clean();

		$this->assertSame( 1, \substr_count( $output, 'Payment failed. Please try again.' ) );

		// The error is shown once, not again when the member reloads the page.
		MeprRequestErrors::set( 'pronamic_pay_account_subscriptions', [] );

		\ob_start();

		$account_controller->subscriptions();

		$output = (string) \ob_get_clean();

		$this->assertStringNotContainsString( 'Payment failed. Please try again.', $output );
	}
}
