<?php
/**
 * Gateway pause and resume ended subscription test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways;

use MeprCtrlFactory;
use MeprOptions;
use MeprProduct;
use MeprSubscription;
use Pronamic\WordPress\Pay\Subscriptions\Subscription;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;
use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * Gateway pause and resume ended subscription test
 *
 * The payments of a cancelled or completed Pronamic subscription have ended.
 * The member pauses and resumes the MemberPress subscription on the account
 * page of MemberPress, which shows the success message unless the gateway
 * throws an exception.
 *
 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/108
 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L713-L765
 */
class GatewayPauseResumeEndedSubscriptionTest extends TestCase {
	/**
	 * Class names of the MemberPress emails that were sent in a test.
	 *
	 * @var string[]
	 */
	private $emails = [];

	/**
	 * Set up, with a Pronamic payment method in MemberPress and the member
	 * logged in.
	 */
	protected function set_up() {
		parent::set_up();

		$mepr_options = MeprOptions::fetch();

		$mepr_options->integrations['pronamic-test'] = [
			'id'      => 'pronamic-test',
			'gateway' => 'MeprPronamicGateway',
		];

		$mepr_options->payment_methods( true, true );

		/**
		 * The payment method has no gateway configuration in the tests, with
		 * a configuration for recurring payments the gateway can pause and
		 * resume subscriptions.
		 */
		$mepr_options->payment_method( 'pronamic-test' )->capabilities = [ 'cancel-subscriptions', 'suspend-subscriptions', 'resume-subscriptions' ];

		\wp_set_current_user( 1 );

		\add_action( 'mepr_email_sent', [ $this, 'remember_email' ] );
	}

	/**
	 * Tear down.
	 */
	protected function tear_down() {
		\remove_action( 'mepr_email_sent', [ $this, 'remember_email' ] );

		\wp_set_current_user( 0 );

		unset( $_GET['sub'], $_REQUEST['_wpnonce'] );

		$mepr_options = MeprOptions::fetch();

		unset( $mepr_options->integrations['pronamic-test'] );

		$mepr_options->payment_methods( true, true );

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
	 * Create a stored MemberPress subscription of the member.
	 *
	 * @param string $status MemberPress subscription status.
	 * @return MeprSubscription
	 */
	private function create_memberpress_subscription( $status ) {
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
		$memberpress_subscription->status     = $status;

		$memberpress_subscription->store();

		return $memberpress_subscription;
	}

	/**
	 * Create a stored Pronamic subscription for a MemberPress subscription,
	 * with a next payment date in the past.
	 *
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @param string           $status                   Pronamic subscription status.
	 * @return Subscription
	 */
	private function create_pronamic_subscription( MeprSubscription $memberpress_subscription, $status ) {
		$pronamic_subscription = new Subscription();

		$pronamic_subscription->set_source( 'memberpress_subscription' );
		$pronamic_subscription->set_source_id( (string) $memberpress_subscription->id );
		$pronamic_subscription->set_status( $status );
		$pronamic_subscription->set_next_payment_date( new \DateTimeImmutable( '2026-01-01 00:00:00' ) );

		$pronamic_subscription->save();

		return $pronamic_subscription;
	}

	/**
	 * Cancel the Pronamic subscription while the MemberPress subscription
	 * keeps its status.
	 *
	 * A cancellation in Pronamic Pay cancels the MemberPress subscription.
	 * The subscriptions are out of step when the Pronamic subscription was
	 * cancelled before the extension did that, or when an administrator
	 * changes the status of the subscription in MemberPress after that.
	 *
	 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/91
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/views/admin/subscriptions/form.php#L114-L123
	 * @param Subscription     $pronamic_subscription    Pronamic subscription.
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @return void
	 */
	private function cancel_pronamic_subscription( Subscription $pronamic_subscription, MeprSubscription $memberpress_subscription ) {
		$status = $memberpress_subscription->status;

		$pronamic_subscription->set_status( SubscriptionStatus::CANCELLED );

		$pronamic_subscription->save();

		$memberpress_subscription = new MeprSubscription( $memberpress_subscription->id );

		$this->assertSame( MeprSubscription::$cancelled_str, $memberpress_subscription->status );

		$memberpress_subscription->status = $status;

		$memberpress_subscription->store();

		$this->emails = [];
	}

	/**
	 * Complete the Pronamic subscription, the MemberPress subscription keeps
	 * its status.
	 *
	 * Pronamic Pay completes an active subscription after its end date, an
	 * administrator can set the status of every subscription. MemberPress
	 * cancels the subscription itself when the payment of the last payment
	 * cycle is recorded, the subscriptions are out of step when the limit of
	 * payment cycles is reached without such a payment.
	 *
	 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Subscriptions/SubscriptionsCompletionController.php#L220-L245
	 * @see \Pronamic\WordPress\Pay\Extensions\MemberPress\Extension::subscription_status_update()
	 * @param Subscription     $pronamic_subscription    Pronamic subscription.
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @return void
	 */
	private function complete_pronamic_subscription( Subscription $pronamic_subscription, MeprSubscription $memberpress_subscription ) {
		$pronamic_subscription->set_status( SubscriptionStatus::COMPLETED );

		$pronamic_subscription->save();

		$this->assertSame( $memberpress_subscription->status, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( [], $this->emails );
	}

	/**
	 * Request an action for a subscription on the account page of
	 * MemberPress, as the member does with the "Pause" and "Resume" links.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L713-L765
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L827-L837
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/views/shared/errors.php
	 * @param string           $action                   Action, `suspend` or `resume`.
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @return string The errors and the message that the account page shows.
	 */
	private function request_account_action( $action, MeprSubscription $memberpress_subscription ) {
		$_GET['sub']          = (string) $memberpress_subscription->id;
		$_REQUEST['_wpnonce'] = \wp_create_nonce( 'mepr_' . $action . '_sub_' . $memberpress_subscription->id );

		\ob_start();

		try {
			MeprCtrlFactory::fetch( 'account' )->$action();
		} finally {
			$output = (string) \ob_get_clean();
		}

		\preg_match_all( '#<div class="mepr_(?:error|updated)"[^>]*>(.*?)</div>#s', $output, $matches );

		return \trim( (string) \preg_replace( '/\s+/', ' ', \wp_strip_all_tags( \implode( ' ', $matches[1] ) ) ) );
	}

	/**
	 * Assert that the subscription was not paused: the account page shows
	 * the error, the MemberPress subscription stays active, so the member
	 * can still cancel it, the Pronamic subscription is left alone and no
	 * email is sent.
	 *
	 * @param string           $notice                   Errors and message on the account page.
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @param Subscription     $pronamic_subscription    Pronamic subscription.
	 * @param string           $pronamic_status          Expected Pronamic subscription status.
	 * @return void
	 */
	private function assert_not_paused( $notice, MeprSubscription $memberpress_subscription, Subscription $pronamic_subscription, $pronamic_status ) {
		$this->assertSame( 'ERROR: Unable to pause subscription because the automatic payments have ended.', $notice );

		$this->assertSame( MeprSubscription::$active_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );

		$pronamic_subscription = \get_pronamic_subscription( (int) $pronamic_subscription->get_id() );

		$this->assertSame( $pronamic_status, $pronamic_subscription->get_status() );
		$this->assertSame( '2026-01-01', $pronamic_subscription->get_next_payment_date()?->format( 'Y-m-d' ) );

		$this->assertSame( [], $this->emails );
	}

	/**
	 * Assert that the subscription was not resumed: the account page shows
	 * the error, the MemberPress subscription stays paused, the Pronamic
	 * subscription is left alone and no email is sent.
	 *
	 * @param string           $notice                   Errors and message on the account page.
	 * @param MeprSubscription $memberpress_subscription MemberPress subscription.
	 * @param Subscription     $pronamic_subscription    Pronamic subscription.
	 * @param string           $pronamic_status          Expected Pronamic subscription status.
	 * @return void
	 */
	private function assert_not_resumed( $notice, MeprSubscription $memberpress_subscription, Subscription $pronamic_subscription, $pronamic_status ) {
		$this->assertSame( 'ERROR: Unable to resume subscription because the automatic payments have ended.', $notice );

		$this->assertSame( MeprSubscription::$suspended_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );

		$pronamic_subscription = \get_pronamic_subscription( (int) $pronamic_subscription->get_id() );

		$this->assertSame( $pronamic_status, $pronamic_subscription->get_status() );
		$this->assertSame( '2026-01-01', $pronamic_subscription->get_next_payment_date()?->format( 'Y-m-d' ) );

		$this->assertSame( [], $this->emails );
	}

	/**
	 * Test that pausing a subscription with a cancelled Pronamic
	 * subscription fails.
	 *
	 * MemberPress offers "Resume" for a paused subscription and "Cancel" for
	 * an active subscription only. A paused subscription whose payments can
	 * not start again would leave the member without a way out.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L692-L731
	 */
	public function test_suspend_subscription_with_cancelled_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ACTIVE );

		$this->cancel_pronamic_subscription( $pronamic_subscription, $memberpress_subscription );

		$notice = $this->request_account_action( 'suspend', $memberpress_subscription );

		$this->assert_not_paused( $notice, $memberpress_subscription, $pronamic_subscription, SubscriptionStatus::CANCELLED );
	}

	/**
	 * Test that pausing a subscription with a completed Pronamic
	 * subscription fails.
	 */
	public function test_suspend_subscription_with_completed_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ACTIVE );

		$this->complete_pronamic_subscription( $pronamic_subscription, $memberpress_subscription );

		$notice = $this->request_account_action( 'suspend', $memberpress_subscription );

		$this->assert_not_paused( $notice, $memberpress_subscription, $pronamic_subscription, SubscriptionStatus::COMPLETED );
	}

	/**
	 * Test that resuming a subscription with a cancelled Pronamic
	 * subscription fails, as no payment would follow.
	 */
	public function test_resume_subscription_with_cancelled_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$suspended_str );

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ON_HOLD );

		$this->cancel_pronamic_subscription( $pronamic_subscription, $memberpress_subscription );

		$notice = $this->request_account_action( 'resume', $memberpress_subscription );

		$this->assert_not_resumed( $notice, $memberpress_subscription, $pronamic_subscription, SubscriptionStatus::CANCELLED );
	}

	/**
	 * Test that resuming a subscription with a completed Pronamic
	 * subscription fails, as no payment would follow.
	 */
	public function test_resume_subscription_with_completed_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$suspended_str );

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ON_HOLD );

		$this->complete_pronamic_subscription( $pronamic_subscription, $memberpress_subscription );

		$notice = $this->request_account_action( 'resume', $memberpress_subscription );

		$this->assert_not_resumed( $notice, $memberpress_subscription, $pronamic_subscription, SubscriptionStatus::COMPLETED );
	}

	/**
	 * Test that the member can cancel the subscription that could not be
	 * paused: the cancellation is recorded in MemberPress, the Pronamic
	 * subscription stays cancelled.
	 */
	public function test_cancel_subscription_with_cancelled_pronamic_subscription() {
		$memberpress_subscription = $this->create_memberpress_subscription( MeprSubscription::$active_str );

		$pronamic_subscription = $this->create_pronamic_subscription( $memberpress_subscription, SubscriptionStatus::ACTIVE );

		$this->cancel_pronamic_subscription( $pronamic_subscription, $memberpress_subscription );

		$memberpress_subscription->payment_method()->process_cancel_subscription( $memberpress_subscription->id );

		$this->assertSame( MeprSubscription::$cancelled_str, ( new MeprSubscription( $memberpress_subscription->id ) )->status );
		$this->assertSame( SubscriptionStatus::CANCELLED, \get_pronamic_subscription( (int) $pronamic_subscription->get_id() )->get_status() );
	}
}
