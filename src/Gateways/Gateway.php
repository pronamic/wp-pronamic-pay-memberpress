<?php
/**
 * Gateway
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\Gateways;

use MeprBaseRealGateway;
use MeprGatewayException;
use MeprOptions;
use MeprSubscription;
use MeprTransaction;
use MeprTransactionsHelper;
use MeprUser;
use MeprUtils;
use MeprView;
use Pronamic\WordPress\Money\TaxedMoney;
use Pronamic\WordPress\Number\Number;
use Pronamic\WordPress\Pay\Core\PaymentMethods;
use Pronamic\WordPress\Pay\Extensions\MemberPress\MemberPress;
use Pronamic\WordPress\Pay\Extensions\MemberPress\Pronamic;
use Pronamic\WordPress\Pay\Payments\Payment;
use Pronamic\WordPress\Pay\Payments\PaymentStatus;
use Pronamic\WordPress\Pay\Plugin;
use Pronamic\WordPress\Pay\Refunds\Refund;
use Pronamic\WordPress\Pay\Subscriptions\SubscriptionStatus;

/**
 * WordPress pay MemberPress gateway
 *
 * @since 1.0.0
 */
class Gateway extends MeprBaseRealGateway {
	/**
	 * Payment method.
	 *
	 * @var string|null
	 */
	protected $payment_method;

	/**
	 * Class alias.
	 *
	 * @var string
	 */
	protected $class_alias;

	/**
	 * Key.
	 *
	 * The key property is not defined in the MemberPress library,
	 * but it is a MemberPress property.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L12
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/helpers/MeprOptionsHelper.php#L192
	 * @var string
	 */
	public $key;

	/**
	 * Constructs and initialize gateway.
	 *
	 * @param string      $class_alias    Class alias.
	 * @param string|null $payment_method Payment method.
	 */
	public function __construct( $class_alias = 'MeprPronamicGateway', $payment_method = null ) {
		$this->class_alias = $class_alias;

		$this->payment_method = $payment_method;

		// Set the name of this gateway.
		// @link https://gitlab.com/pronamic/memberpress/blob/1.2.4/app/lib/MeprBaseGateway.php#L12-13.
		$this->name = __( 'Pronamic', 'pronamic-pay-memberpress' );

		if ( ! empty( $this->payment_method ) ) {
			$this->name = sprintf(
				/* translators: %s: payment method name */
				__( 'Pronamic - %s', 'pronamic-pay-memberpress' ),
				PaymentMethods::get_name( $this->payment_method )
			);
		}

		/**
		 * Payment providers no longer offer these payment methods: Mollie
		 * removed Bitcoin in 2019, Giropay was shut down in 2024 and Klarna
		 * discontinued SOFORT as a payment method of its own, Mollie stopped
		 * it on 30 September 2024. A direct debit mandate via SOFORT needs a
		 * first payment with SOFORT.
		 *
		 * The gateways stay for existing installations, as MemberPress stores
		 * the class name of the gateway in its settings. The name tells a site
		 * owner who adds a payment method not to choose them, as MemberPress
		 * does in the list of gateways with "PayPal Standard (Legacy)".
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprGatewayFactory.php#L62-L63
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/helpers/MeprOptionsHelper.php#L205-L207
		 */
		$deprecated_payment_methods = [
			PaymentMethods::BITCOIN,
			PaymentMethods::DIRECT_DEBIT_SOFORT,
			PaymentMethods::GIROPAY,
			PaymentMethods::SOFORT,
		];

		if ( \in_array( $this->payment_method, $deprecated_payment_methods, true ) ) {
			$this->name = sprintf(
				/* translators: %s: gateway name, for example "Pronamic - Giropay" */
				__( '%s (deprecated)', 'pronamic-pay-memberpress' ),
				$this->name
			);
		}

		// Set the default settings.
		// @link https://gitlab.com/pronamic/memberpress/blob/1.2.4/app/lib/MeprBaseGateway.php#L72-73.
		$this->set_defaults();

		// Set the capabilities of this gateway.
		// @link https://gitlab.com/pronamic/memberpress/blob/1.2.4/app/lib/MeprBaseGateway.php#L36-37.
		$this->set_capabilities();

		// Setup the notification actions for this gateway.
		$this->notifiers = [];

		// Support single-page checkout.
		$this->has_spc_form = true;

		// Key.
		$key = 'pronamic_pay';

		if ( null !== $this->payment_method ) {
			$key = sprintf( 'pronamic_pay_%s', $this->payment_method );
		}

		$this->key = $key;
	}

	/**
	 * Load the specified settings.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L73-L74
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprGatewayFactory.php#L18
	 * @param mixed $settings MemberPress gateway settings array.
	 * @return void
	 */
	public function load( $settings ) {
		$this->settings = (object) $settings;

		$this->set_defaults();

		$this->set_capabilities();
	}

	/**
	 * Set capabilities.
	 *
	 * @return void
	 */
	public function set_capabilities() {
		$this->capabilities = [];

		$config_id = $this->get_config_id();

		$gateway = Plugin::get_gateway( (int) $config_id );

		if ( null === $gateway ) {
			return;
		}

		$capabilities = [
			'process-payments',
			'cancel-subscriptions',
		];

		/**
		 * The generic gateway has no payment method, the member chooses one
		 * at the payment provider. It follows the Pronamic Pay gateway. The
		 * check for a recurring product in `process_payment()` and the
		 * payment methods filter of the extension read the
		 * `create-subscriptions` capability that is set here.
		 *
		 * MemberPress only offers "Pause" and "Resume" for a gateway with the
		 * `suspend-subscriptions` capability, and it starts a separate payment
		 * for a paid trial for a gateway without the
		 * `subscription-trial-payment` capability.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L692-L697
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L555-L565
		 */
		$supports_recurring = $gateway->supports( 'recurring' );

		if ( null !== $this->payment_method ) {
			$payment_method = $gateway->get_payment_method( $this->payment_method );

			$supports_recurring = null !== $payment_method && $payment_method->supports( 'recurring' );
		}

		if ( $supports_recurring ) {
			$capabilities = \array_merge(
				$capabilities,
				[
					'create-subscriptions',
					'update-subscriptions',
					'suspend-subscriptions',
					'resume-subscriptions',
					'subscription-trial-payment',
				]
			);
		}

		if ( $gateway->supports( 'refunds' ) ) {
			$capabilities[] = 'process-refunds';
		}

		$this->capabilities = $capabilities;
	}

	/**
	 * Get icon function (this is not a MemberPress function).
	 *
	 * @since 1.0.2
	 * @return string|null
	 */
	protected function get_icon() {
		return PaymentMethods::get_icon_url( $this->payment_method );
	}

	/**
	 * Set the default settings.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L151-L156
	 * @return void
	 */
	protected function set_defaults() {
		if ( ! isset( $this->settings ) ) {
			$this->settings = (object) [];
		}

		$this->settings = (object) array_merge(
			[
				'gateway'        => $this->class_alias,
				'id'             => $this->generate_id(),
				'label'          => '',
				'use_label'      => true,
				'icon'           => $this->get_icon(),
				'use_icon'       => true,
				'desc'           => '',
				'use_desc'       => true,
				'config_id'      => '',
				'debug'          => false,
				'minimum_amount' => '',
			],
			(array) $this->settings
		);

		$this->id        = $this->settings->id;
		$this->label     = $this->settings->label;
		$this->use_label = $this->settings->use_label;
		$this->icon      = $this->settings->icon;
		$this->use_icon  = $this->settings->use_icon;
		$this->desc      = $this->settings->desc;
		$this->use_desc  = $this->settings->use_desc;
	}

	/**
	 * Process payment.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L278-L286
	 * @param MeprTransaction $transaction MemberPress transaction object.
	 * @return void
	 * @throws \Exception Throws exception if gateway only supports one time payments.
	 * @throws MeprGatewayException Throws MemberPress gateway exception when the gateway configuration does not exist or the gateway ends with a PHP error.
	 */
	public function process_payment( $transaction ) {
		// Gateway.
		$config_id = $this->get_config_id();

		$gateway = Plugin::get_gateway( (int) $config_id );

		/**
		 * MemberPress redirects to the thank-you page if processing the
		 * payment form does not throw an exception.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L1113-L1138
		 */
		if ( null === $gateway ) {
			throw new MeprGatewayException( \esc_html( Plugin::get_default_error_message() ) );
		}

		/**
		 * Recurring product at gateways without recurring support.
		 *
		 * The capability follows the payment method of this gateway.
		 * MemberPress accepts every active payment method of the membership
		 * when the registration form is posted, also a payment method that
		 * the form does not offer.
		 *
		 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/6
		 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/93
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprUser.php#L1387-L1404
		 */
		if ( ! $transaction->is_one_time_payment() && ! $this->can( 'create-subscriptions' ) ) {
			throw new \Exception( \esc_html__( 'This gateway only supports one time payments.', 'pronamic-pay-memberpress' ) );
		}

		// Create Pronamic payment.
		$payment = Pronamic::get_payment( $transaction );

		$this->apply_minimum_amount_to_payment( $payment );

		$payment->config_id = $config_id;

		$payment->set_payment_method( $this->payment_method );

		/**
		 * Pronamic Pay throws a PHP error of the gateway again after it
		 * marked the payment as failed. MemberPress only catches exceptions
		 * while processing the payment form, so the error is converted to
		 * show an error in the checkout.
		 *
		 * @link https://github.com/pronamic/wp-pay-core/blob/v4.37.0/src/Plugin.php#L1030-L1052
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L1113-L1122
		 */
		try {
			$payment = Plugin::start_payment( $payment );
		} catch ( \Error $error ) {
			throw new MeprGatewayException( \esc_html( Plugin::get_default_error_message() ), 0, $error );
		}

		$gateway->redirect( $payment );
	}

	/**
	 * Get payment method.
	 *
	 * @return string|null
	 */
	public function get_payment_method() {
		return $this->payment_method;
	}

	/**
	 * Record subscription payment.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L170-L175
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L587-L714
	 * @return void
	 */
	public function record_subscription_payment() {
	}

	/**
	 * Record payment failure.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L177-L178
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L833-L910
	 * @return void
	 */
	public function record_payment_failure() {
	}

	/**
	 * Record payment.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L154-L159
	 * @return void
	 */
	public function record_payment() {
	}

	/**
	 * Process refund.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L298-L305
	 * @param MeprTransaction $transaction MemberPress transaction object.
	 * @return void
	 * @throws MeprGatewayException Throws MemberPress gateway exception when unable to process refund.
	 */
	public function process_refund( MeprTransaction $transaction ) {
		/**
		 * A transaction can have several payments, as MemberPress processes
		 * the payment form again while the transaction is pending. The
		 * refund goes to the payment that was paid, as the Stripe gateway
		 * of MemberPress refunds the charge of the transaction. It is for
		 * the amount that is not refunded yet, the Stripe gateway requests
		 * the refund without an amount and leaves the amount to Stripe.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L512-L521
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L3412-L3418
		 */
		$payments = \array_filter(
			\get_pronamic_payments_by_source( 'memberpress_transaction', $transaction->id ),
			fn( Payment $payment ) => PaymentStatus::SUCCESS === $payment->get_status()
		);

		$payment = reset( $payments );

		if ( false === $payment ) {
			throw new MeprGatewayException( \esc_html__( 'Unable to process refund because payment does not exist.', 'pronamic-pay-memberpress' ) );
		}

		/**
		 * Creating the refund saves the payment, after which the
		 * `pronamic_pay_update_payment` action marks the MemberPress
		 * transaction as refunded and sends the refunded notices.
		 *
		 * @see \Pronamic\WordPress\Pay\Extensions\MemberPress\Extension::maybe_record_memberpress_transaction_refund()
		 */
		try {
			$refund = new Refund( $payment, $payment->get_total_amount()->subtract( $payment->get_refunded_amount() ) );

			Plugin::create_refund( $refund );
		} catch ( \Exception $exception ) {
			throw new MeprGatewayException( \esc_html( $exception->getMessage() ) );
		}
	}

	/**
	 * Record refund.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L165-L168
	 * @return void
	 */
	public function record_refund() {
	}

	/**
	 * Process trial payment.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L180-L187
	 * @param MeprTransaction $transaction MemberPress transaction object.
	 * @return void
	 */
	public function process_trial_payment( $transaction ) {
		$this->process_payment( $transaction );
	}

	/**
	 * Record trial payment.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L189-L191
	 * @param MeprTransaction $transaction MemberPress transaction object.
	 * @return void
	 */
	public function record_trial_payment( $transaction ) {
	}

	/**
	 * Process create subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L193-L197
	 * @param MeprTransaction $transaction MemberPress transaction object.
	 * @return void
	 */
	public function process_create_subscription( $transaction ) {
		$subscription = $transaction->subscription();

		/**
		 * In the `process_create_subscription` function, every MemberPress
		 * transaction will be linked to a MemberPress subscription, but
		 * just to be sure we check this.
		 *
		 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L312
		 */
		if ( false !== $subscription ) {
			/**
			 * The first payment of a subscription with a trial is the
			 * trial. MemberPress stores the amount, the tax and the total
			 * of the first period on the transaction when the signup form
			 * is submitted, the gateway only sets the expiry of the trial.
			 *
			 * A trial of 0 days, which a coupon can create, is not a trial
			 * for the checkout of MemberPress: the transaction keeps the
			 * regular amount and the expiry of the regular period.
			 *
			 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L819-L825
			 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L3846-L3852
			 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseRealGateway.php#L66-L76
			 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/13
			 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/17
			 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/100
			 */
			if ( $subscription->trial && $subscription->trial_days > 0 ) {
				$transaction->expires_at = MeprUtils::ts_to_mysql_date( \time() + MeprUtils::days( $subscription->trial_days ), 'Y-m-d 23:59:59' );

				$transaction->store();
			}
		}

		$this->process_payment( $transaction );
	}

	/**
	 * Record create subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L199-L204
	 * @return void
	 */
	public function record_create_subscription() {
	}

	/**
	 * Process update subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L206
	 * @param int $sub_id Subscription ID.
	 * @return void
	 */
	public function process_update_subscription( $sub_id ) {
	}

	/**
	 * Record update subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L208-L212
	 * @return void
	 */
	public function record_update_subscription() {
	}

	/**
	 * Process suspend subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/controllers/MeprAccountCtrl.php#L339-L360
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L214-L216
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L1429-L1459
	 * @param int $subscription_id Subscription id.
	 * @return void
	 * @throws MeprGatewayException Throws MemberPress gateway exception when the subscription is already paused, has no Pronamic subscription or has a Pronamic subscription that is cancelled or completed.
	 */
	public function process_suspend_subscription( $subscription_id ) {
		$memberpress_subscription = MemberPress::get_subscription_by_id( $subscription_id );

		if ( null === $memberpress_subscription ) {
			return;
		}

		/**
		 * MemberPress shows the success message if the gateway does not
		 * throw an exception, the gateways of MemberPress throw one if the
		 * subscription is already paused.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L724-L730
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4189-L4191
		 */
		if ( MeprSubscription::$suspended_str === $memberpress_subscription->status ) {
			throw new MeprGatewayException( \esc_html__( 'This subscription has already been paused.', 'pronamic-pay-memberpress' ) );
		}

		$pronamic_subscriptions = \get_pronamic_subscriptions_by_source( 'memberpress_subscription', $memberpress_subscription->id );

		$pronamic_subscription = \reset( $pronamic_subscriptions );

		/**
		 * Without a Pronamic subscription there is nothing to pause or to
		 * resume later. The gateways of MemberPress fail as well if the
		 * payment provider can not pause the subscription.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprPayPalStandardGateway.php#L1496-L1498
		 */
		if ( false === $pronamic_subscription ) {
			throw new MeprGatewayException( \esc_html__( 'Unable to pause subscription because Pronamic Pay subscription does not exist.', 'pronamic-pay-memberpress' ) );
		}

		/**
		 * The payments of a cancelled or completed Pronamic subscription have
		 * ended, there is nothing to pause and its status is not changed
		 * automatically. MemberPress offers "Resume" for a paused subscription
		 * and "Cancel" for an active subscription only: the subscription stays
		 * active, so the member can still cancel it. The gateways of
		 * MemberPress fail as well and leave the subscription alone if the
		 * payment provider can not pause it, as for a subscription that no
		 * longer exists there.
		 *
		 * @link https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/108
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L692-L731
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprPayPalStandardGateway.php#L827-L843
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4199-L4213
		 */
		if ( in_array( $pronamic_subscription->get_status(), [ SubscriptionStatus::CANCELLED, SubscriptionStatus::COMPLETED ], true ) ) {
			throw new MeprGatewayException( \esc_html__( 'Unable to pause subscription because the automatic payments have ended.', 'pronamic-pay-memberpress' ) );
		}

		$memberpress_subscription->status = MeprSubscription::$suspended_str;

		$memberpress_subscription->store();

		// Send suspended subscription notices.
		MeprUtils::send_suspended_sub_notices( $memberpress_subscription );

		$note = sprintf(
			/* translators: %s: extension name */
			__( '%s subscription on hold.', 'pronamic-pay-memberpress' ),
			__( 'MemberPress', 'pronamic-pay-memberpress' )
		);

		$pronamic_subscription->add_note( $note );

		$pronamic_subscription->set_status( SubscriptionStatus::ON_HOLD );

		$pronamic_subscription->save();
	}

	/**
	 * Record suspend subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L218-L221
	 * @return void
	 */
	public function record_suspend_subscription() {
	}

	/**
	 * Process resume subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/controllers/MeprAccountCtrl.php#L362-L383
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L223-L225
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L1489-L1550
	 * @param int $subscription_id Subscription id.
	 * @return void
	 * @throws MeprGatewayException Throws MemberPress gateway exception when the subscription is already active, has no Pronamic subscription or has a Pronamic subscription that is cancelled or completed.
	 */
	public function process_resume_subscription( $subscription_id ) {
		$memberpress_subscription = MemberPress::get_subscription_by_id( $subscription_id );

		if ( null === $memberpress_subscription ) {
			return;
		}

		/**
		 * As the gateways of MemberPress, see the pause above.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L754-L760
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4291-L4293
		 */
		if ( MeprSubscription::$active_str === $memberpress_subscription->status ) {
			throw new MeprGatewayException( \esc_html__( 'This subscription has already been resumed.', 'pronamic-pay-memberpress' ) );
		}

		$pronamic_subscriptions = \get_pronamic_subscriptions_by_source( 'memberpress_subscription', $memberpress_subscription->id );

		$pronamic_subscription = \reset( $pronamic_subscriptions );

		// Without a Pronamic subscription no payment would follow, see the pause above.
		if ( false === $pronamic_subscription ) {
			throw new MeprGatewayException( \esc_html__( 'Unable to resume subscription because Pronamic Pay subscription does not exist.', 'pronamic-pay-memberpress' ) );
		}

		/**
		 * A cancelled or completed Pronamic subscription does not start
		 * payments again, see the pause above. The gateways of MemberPress
		 * fail as well and leave the subscription paused if the payments can
		 * not be started at the payment provider.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprPayPalStandardGateway.php#L881-L888
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4353-L4368
		 */
		if ( in_array( $pronamic_subscription->get_status(), [ SubscriptionStatus::CANCELLED, SubscriptionStatus::COMPLETED ], true ) ) {
			throw new MeprGatewayException( \esc_html__( 'Unable to resume subscription because the automatic payments have ended.', 'pronamic-pay-memberpress' ) );
		}

		/**
		 * The Pronamic subscription is updated before the MemberPress
		 * subscription is stored, as storing it rebuilds the phases from
		 * the next payment date.
		 *
		 * @see \Pronamic\WordPress\Pay\Extensions\MemberPress\Extension::memberpress_subscription_saved()
		 */
		$note = sprintf(
			/* translators: %s: extension name */
			__( '%s subscription reactivated.', 'pronamic-pay-memberpress' ),
			__( 'MemberPress', 'pronamic-pay-memberpress' )
		);

		$pronamic_subscription->add_note( $note );

		/**
		 * A subscription resumed within the paid period is paid again at
		 * the end of that period. A subscription resumed after the paid
		 * period is paid right away, as the Stripe gateway of MemberPress
		 * does.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4300-L4325
		 */
		$now = new \DateTimeImmutable();

		$next_payment_date = $pronamic_subscription->get_next_payment_date();

		if ( null !== $next_payment_date && $next_payment_date < $now ) {
			$pronamic_subscription->set_next_payment_date( $now );
		}

		$pronamic_subscription->set_status( SubscriptionStatus::ACTIVE );

		$pronamic_subscription->save();

		$memberpress_subscription->status = MeprSubscription::$active_str;

		$memberpress_subscription->store();

		// Send resumed subscription notices.
		MeprUtils::send_resumed_sub_notices( $memberpress_subscription );
	}

	/**
	 * Record resume subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L227-L230
	 * @return void
	 */
	public function record_resume_subscription() {
	}

	/**
	 * Process cancel subscription.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L232-L236
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L1687-L1715
	 * @param int $subscription_id Subscription id.
	 * @return void
	 * @throws MeprGatewayException Throws MemberPress gateway exception when the subscription is already cancelled.
	 */
	public function process_cancel_subscription( $subscription_id ) {
		$memberpress_subscription = MemberPress::get_subscription_by_id( $subscription_id );

		if ( null === $memberpress_subscription ) {
			return;
		}

		/**
		 * As the gateways of MemberPress, see the pause above. A paused
		 * subscription can be cancelled, other than with the Stripe gateway.
		 * The upgrade and downgrade of MemberPress skip a subscription that
		 * is already cancelled.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprAccountCtrl.php#L803-L809
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4609-L4611
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L2140-L2142
		 */
		if ( MeprSubscription::$cancelled_str === $memberpress_subscription->status ) {
			throw new MeprGatewayException( \esc_html__( 'This subscription has already been cancelled.', 'pronamic-pay-memberpress' ) );
		}

		$pronamic_subscriptions = \get_pronamic_subscriptions_by_source( 'memberpress_subscription', $memberpress_subscription->id );

		$pronamic_subscription = \reset( $pronamic_subscriptions );

		/**
		 * Without a Pronamic subscription there are no payments to stop, the
		 * MemberPress subscription is cancelled as with the offline gateway.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprArtificialGateway.php#L525-L562
		 */
		if ( false === $pronamic_subscription ) {
			$this->record_cancel_subscription( $memberpress_subscription );

			return;
		}

		// Add note.
		$note = sprintf(
			/* translators: %s: extension name */
			__( '%s subscription cancelled.', 'pronamic-pay-memberpress' ),
			__( 'MemberPress', 'pronamic-pay-memberpress' )
		);

		$pronamic_subscription->add_note( $note );

		/**
		 * MemberPress sets the `expire` flag when the limit of payment
		 * cycles is reached. The Pronamic subscription then completes by
		 * itself, as its phase has the same number of periods, so it is not
		 * cancelled. The gateways of MemberPress do not cancel the
		 * subscription at the payment provider in that case either.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L1449-L1481
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprPayPalStandardGateway.php#L938-L950
		 */
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flag set by MemberPress in the same request.
		$is_limit_reached = isset( $_REQUEST['expire'] );

		/**
		 * The cancellation is recorded in MemberPress before the Pronamic
		 * subscription is cancelled. The status update of the Pronamic
		 * subscription then finds a cancelled MemberPress subscription and
		 * does not record the cancellation a second time.
		 *
		 * The gateways of MemberPress stop the payments first and record
		 * the cancellation after that. The Pronamic subscription is
		 * therefore also cancelled when the cancellation can not be
		 * recorded, such as by an exception in a hook of MemberPress.
		 *
		 * @see \Pronamic\WordPress\Pay\Extensions\MemberPress\Extension::subscription_status_update()
		 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L4631-L4633
		 */
		try {
			$this->record_cancel_subscription( $memberpress_subscription );
		} finally {
			// The status of canceled or completed subscriptions will not be changed automatically.
			if ( ! $is_limit_reached && ! in_array( $pronamic_subscription->get_status(), [ SubscriptionStatus::CANCELLED, SubscriptionStatus::COMPLETED ], true ) ) {
				$pronamic_subscription->set_status( SubscriptionStatus::CANCELLED );

				$pronamic_subscription->save();
			}
		}
	}

	/**
	 * Record cancel subscription.
	 *
	 * MemberPress passes its flags for a cancellation through the request:
	 * `expire` is set when the limit of payment cycles is reached, `silent`
	 * when the cancellation notices should not be sent, as for the old
	 * subscription of an upgrade or downgrade. The gateways of MemberPress
	 * read the flags in this method.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L439-L446
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprArtificialGateway.php#L532-L562
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L1449-L1481
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/models/MeprSubscription.php#L2136-L2142
	 * @param MeprSubscription|null $memberpress_subscription MemberPress subscription.
	 * @return void
	 */
	public function record_cancel_subscription( ?MeprSubscription $memberpress_subscription = null ) {
		if ( null === $memberpress_subscription ) {
			return;
		}

		$memberpress_subscription->status = MeprSubscription::$cancelled_str;

		$memberpress_subscription->store();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flag set by MemberPress in the same request.
		if ( isset( $_REQUEST['expire'] ) ) {
			$memberpress_subscription->limit_reached_actions();
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Flag set by MemberPress in the same request.
		if ( ! isset( $_REQUEST['silent'] ) || false === (bool) $_REQUEST['silent'] ) {
			MeprUtils::send_cancelled_sub_notices( $memberpress_subscription );
		}
	}

	/**
	 * Process signup form.
	 *
	 * Gets called when the signup form is posted used for running any payment
	 * method specific actions when processing the customer signup form.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L244-L247
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L1755-L1764
	 * @param MeprTransaction $txn MemberPress transaction object.
	 * @return void
	 */
	public function process_signup_form( $txn ) {
	}

	/**
	 * Display payment page.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L249-L253
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L1766-L1768
	 * @param MeprTransaction $txn MemberPress transaction object.
	 * @return void
	 * @throws \Exception Throws exception on gateway payment start error.
	 */
	public function display_payment_page( $txn ) {
	}

	/**
	 * Enqueue payment form scripts.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/lib/MeprBaseGateway.php#L255-L258
	 * @return void
	 */
	public function enqueue_payment_form_scripts() {
	}

	/**
	 * Display payment form.
	 *
	 * This spits out html for the payment form on the registration / payment
	 * page for the user to fill out for payment.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L1054
	 * @param float    $amount     Transaction amount to create a payment form for.
	 * @param MeprUser $user       MemberPress user object.
	 * @param int      $product_id Product ID.
	 * @param int      $txn_id     Transaction ID.
	 * @return void
	 */
	public function display_payment_form( $amount, $user, $product_id, $txn_id ) {
		// Gateway.
		$config_id = $this->get_config_id();

		$gateway = Plugin::get_gateway( (int) $config_id );

		if ( null === $gateway ) {

			$admin_message = null;

			if ( \current_user_can( 'manage_options' ) ) {
				$admin_message = __( 'For admins only: check payment method settings in MemberPress.', 'pronamic-pay-memberpress' );
			}

			printf(
				'<div class="mp_wrapper mp_payment_form_wrapper"><ul><li>%s</li>%s</ul></div>',
				\esc_html( Plugin::get_default_error_message() ),
				null === $admin_message ? '' : sprintf( '<li><em>%s</em></li>', \esc_html( $admin_message ) )
			);

			return;
		}

		// Invoice.
		$txn = new MeprTransaction( $txn_id );

		$invoice = MeprTransactionsHelper::get_invoice( $txn );

		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
		echo $invoice;

		?>
		<div class="mp_wrapper mp_payment_form_wrapper">
			<form action="" method="post" id="payment-form" class="mepr-form" novalidate>
				<input type="hidden" name="mepr_process_payment_form" value="Y"/>
				<input type="hidden" name="mepr_transaction_id" value="<?php echo \esc_attr( (string) $txn_id ); ?>"/>
				<?php

				/**
				 * Checkout token, MemberPress requires it to process the
				 * payment form for a visitor that is not logged in.
				 *
				 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/controllers/MeprCheckoutCtrl.php#L1093-L1105
				 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprArtificialGateway.php#L643
				 */
				MeprTransactionsHelper::checkout_token_field( $txn );

				?>

				<div class="mepr_spacer">&nbsp;</div>

				<?php

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped
				echo $this->spc_payment_fields();

				?>

				<div class="mepr_spacer">&nbsp;</div>

				<input type="submit" class="mepr-submit" value="<?php esc_attr_e( 'Pay', 'pronamic-pay-memberpress' ); ?>"/>
				<img src="<?php echo \esc_url( admin_url( 'images/loading.gif' ) ); ?>" style="display: none;" class="mepr-loading-gif"/>
				<?php MeprView::render( '/shared/has_errors', get_defined_vars() ); ?>

				<noscript>
					<p class="mepr_nojs">
						<?php esc_html_e( 'JavaScript is disabled in your browser. You will not be able to complete your purchase until you either enable JavaScript in your browser, or switch to a browser that supports it.', 'pronamic-pay-memberpress' ); ?>
					</p>
				</noscript>
			</form>
		</div>
		<?php
	}

	/**
	 * Single-page checkout payment fields.
	 *
	 * @return string
	 */
	public function spc_payment_fields() {
		$output = '';

		/**
		 * Description.
		 *
		 * @link https://github.com/pronamic/memberpress/blob/3a428785b5a2b6b0581ec4080b98992aef2d5b1a/app/gateways/MeprArtificialGateway.php#L100-L108
		 * @link https://github.com/pronamic/memberpress/blob/3a428785b5a2b6b0581ec4080b98992aef2d5b1a/app/gateways/MeprPayPalStandardGateway.php#L1026-L1036
		 */
		if ( $this->settings->use_desc ) {
			$output = \wpautop( $this->settings->desc );
		}

		// Gateway.
		$config_id = $this->get_config_id();

		$gateway = Plugin::get_gateway( (int) $config_id );

		if ( null === $gateway ) {
			return $output;
		}

		$payment_method = $gateway->get_payment_method( (string) $this->payment_method );

		if ( null === $payment_method ) {
			return $output;
		}

		$fields = $payment_method->get_fields();

		if ( empty( $fields ) ) {
			return $output;
		}

		foreach ( $fields as $field ) {
			try {
				$output .= sprintf(
					'<div class="mp-form-row">
						<div class="mp-form-label">
							<label>%s</label>
						</div>
						%s
					</div>',
					\esc_html( $field->get_label() ),
					$field->render()
				);
			} catch ( \Exception $e ) {
				if ( \current_user_can( 'manage_options' ) ) {
					$output .= sprintf(
						'%s<ul><li>%s</li></ul>',
						\esc_html( __( 'For admins only: an error occurred while retrieving fields for the selected payment method. Please check payment method settings.', 'pronamic-pay-memberpress' ) ),
						\esc_html( $e->getMessage() ),
					);
				}

				continue;
			}
		}

		return $output;
	}

	/**
	 * Validate payment form.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/controllers/MeprCheckoutCtrl.php#L648
	 * @param string[] $errors Array with errors.
	 * @return string[]
	 */
	public function validate_payment_form( $errors ) {
		return $errors;
	}

	/**
	 * Display options form.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/views/admin/options/gateway.php#L41
	 * @return void
	 */
	public function display_options_form() {
		$mepr_options = MeprOptions::fetch();

		?>
		<table>
			<tr>
				<?php

				$name = sprintf(
					'%s[%s][%s]',
					$mepr_options->integrations_str,
					$this->id,
					'config_id'
				);

				?>
				<td>
					<?php esc_html_e( 'Configuration', 'pronamic-pay-memberpress' ); ?>
				</td>
				<td>
					<select name="<?php echo esc_attr( $name ); ?>">
						<?php

						foreach ( Plugin::get_config_select_options( $this->payment_method ) as $value => $label ) {
							printf(
								'<option value="%s" %s>%s</option>',
								esc_attr( $value ),
								selected( $value, $this->settings->config_id, false ),
								esc_html( $label )
							);
						}

						?>
					</select>
				</td>
			</tr>
			<tr>
				<?php

				$name = sprintf(
					'%s[%s][%s]',
					$mepr_options->integrations_str,
					$this->id,
					'minimum_amount'
				);

				?>
				<td>
					<?php esc_html_e( 'Minimum Amount', 'pronamic-pay-memberpress' ); ?>
				</td>
				<td>
					<input type="number" step="any" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $this->settings->minimum_amount ); ?>" />
				</td>
			</tr>
			<tr>
				<td colspan="2">
					<label><?php esc_html_e( 'Description', 'pronamic-pay-memberpress' ); ?></label><br/>
					<?php

					/**
					 * Follow the MemberPress artificial (Offline Payment) gateway implementation.
					 *
					 * @link https://github.com/pronamic/memberpress/blob/3a428785b5a2b6b0581ec4080b98992aef2d5b1a/app/gateways/MeprArtificialGateway.php#L634-L638
					 */
					$name = sprintf(
						'%s[%s][%s]',
						$mepr_options->integrations_str,
						$this->id,
						'desc'
					);

					?>
					<textarea name="<?php echo \esc_attr( $name ); ?>" rows="3" cols="45"><?php echo \esc_textarea( $this->settings->desc ); ?></textarea>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Validate options form.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/models/MeprOptions.php#L468
	 * @ilnk https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L2006-L2026
	 * @param string[] $errors Array with errors.
	 * @return string[]
	 */
	public function validate_options_form( $errors ) {
		$mepr_options = MeprOptions::fetch();

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Nonce is verified by MemberPress before `validate_options_form()` is called.
		$minimum_amount = isset( $_POST[ $mepr_options->integrations_str ][ $this->id ]['minimum_amount'] ) ? sanitize_text_field( wp_unslash( $_POST[ $mepr_options->integrations_str ][ $this->id ]['minimum_amount'] ) ) : '';

		if ( '' !== $minimum_amount && ! is_numeric( $minimum_amount ) ) {
			$errors[] = __( 'Minimum Amount must be a valid number.', 'pronamic-pay-memberpress' );
		}

		if ( '' !== $minimum_amount && $minimum_amount < 0 ) {
			$errors[] = __( 'Minimum Amount must be greater than or equal to zero.', 'pronamic-pay-memberpress' );
		}

		return $errors;
	}

	/**
	 * Validate and parse minimum amount.
	 *
	 * @param mixed $value Value to validate.
	 * @return numeric-string|null Returns the validated numeric-string value or null if invalid.
	 */
	private function validate_minimum_amount( mixed $value ) {
		if ( ! is_numeric( $value ) ) {
			return null;
		}

		if ( $value <= 0 ) {
			return null;
		}

		return (string) $value;
	}

	/**
	 * Enqueue user account scripts.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/controllers/MeprAccountCtrl.php#L126
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L2028-L2044
	 * @return void
	 */
	public function enqueue_user_account_scripts() {
	}

	/**
	 * Hide the "Update" link of a subscription on the account page.
	 *
	 * MemberPress prints the link unless the gateway hides it. Without a
	 * Pronamic subscription there is no payment method to update, the update
	 * page can only tell that, see `display_update_account_form()`.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L602-L612
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L638-L645
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprArtificialGateway.php#L109-L119
	 * @param MeprSubscription $subscription MemberPress subscription.
	 * @return bool
	 */
	protected function hide_update_link( $subscription ) {
		// Without a source ID the lookup returns the Pronamic subscriptions of all MemberPress subscriptions.
		if ( empty( $subscription->id ) ) {
			return true;
		}

		$pronamic_subscriptions = \get_pronamic_subscriptions_by_source( 'memberpress_subscription', $subscription->id );

		return false === \reset( $pronamic_subscriptions );
	}

	/**
	 * Display update account form.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/controllers/MeprAccountCtrl.php#L438
	 * @param int      $sub_id  Subscription ID.
	 * @param string[] $errors  Array with errors.
	 * @param string   $message Update message.
	 * @return void
	 */
	public function display_update_account_form( $sub_id, $errors = [], $message = '' ) {
		$subscriptions = \get_pronamic_subscriptions_by_source( 'memberpress_subscription', $sub_id );

		$subscription = \reset( $subscriptions );

		// Without a Pronamic subscription the "Update" link to this page is hidden, see `hide_update_link()`.
		$message = \__( 'The payment method for this subscription can not be updated manually.', 'pronamic-pay-memberpress' );

		if ( false !== $subscription ) {
			// Set URL to mandate selection URL.
			$url = $subscription->get_mandate_selection_url();

			// Maybe set URL to subscription renewal,
			// to catch up with last failed payment.
			$renewal_period = $subscription->get_renewal_period();

			if ( SubscriptionStatus::ACTIVE !== $subscription->get_status() && null !== $renewal_period ) {
				$url = $subscription->get_renewal_url();
			}

			$message = \sprintf(
				/* translators: %s: mandate selection URL anchor */
				\__( 'To update the payment method for this subscription, please visit the %s page.', 'pronamic-pay-memberpress' ),
				\sprintf(
					'<a href="%1$s" title="%2$s">%3$s</a>',
					\esc_url( $url ),
					\esc_attr( \__( 'payment method update', 'pronamic-pay-memberpress' ) ),
					\esc_html( \__( 'payment method update', 'pronamic-pay-memberpress' ) )
				)
			);
		}

		?>

		<h3>
			<?php echo \esc_html( __( 'Update payment method', 'pronamic-pay-memberpress' ) ); ?>
		</h3>

		<div>
			<?php echo \wp_kses_post( $message ); ?>
		</div>

		<?php
	}

	/**
	 * Validate update account form.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprAuthorizeGateway.php#L1182-L1197
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L2100-L2103
	 * @param string[] $errors Array with errors.
	 * @return string[]
	 */
	public function validate_update_account_form( $errors = [] ) {
		return $errors;
	}

	/**
	 * Process update account form.
	 *
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/controllers/MeprAccountCtrl.php#L430
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L2105-L2111
	 * @param int $sub_id Subscription ID.
	 * @return void
	 */
	public function process_update_account_form( $sub_id ) {
	}

	/**
	 * Is test mode.
	 *
	 * The mode follows the Pronamic Pay gateway configuration, as the gateways
	 * of MemberPress follow their own test mode or sandbox setting. MemberPress
	 * reports the mode of each gateway in its usage data.
	 *
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprBaseGateway.php#L797-L802
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprStripeGateway.php#L5204-L5218
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/gateways/MeprPayPalStandardGateway.php#L1396-L1404
	 * @link https://github.com/pronamic/memberpress/blob/v1.14.4/app/lib/MeprUsage.php#L488
	 * @return boolean
	 */
	public function is_test_mode() {
		$gateway = Plugin::get_gateway( (int) $this->get_config_id() );

		if ( null === $gateway ) {
			return false;
		}

		return \Pronamic\WordPress\Pay\Core\Gateway::MODE_TEST === $gateway->get_mode();
	}

	/**
	 * Force SSL.
	 *
	 * @link https://gitlab.com/pronamic/memberpress/blob/1.2.4/app/lib/MeprBaseGateway.php#L377-378
	 * @link https://github.com/wp-premium/memberpress/blob/1.9.21/app/gateways/MeprStripeGateway.php#L2123-L2125
	 * @return boolean
	 */
	public function force_ssl() {
		return false;
	}

	/**
	 * Apply minimum amount adjustment to payment.
	 *
	 * @param Payment $payment Pronamic payment object.
	 * @return void
	 */
	protected function apply_minimum_amount_to_payment( Payment $payment ) {
		$minimum_amount = $this->validate_minimum_amount( $this->settings->minimum_amount );

		if ( null === $minimum_amount ) {
			return;
		}

		$current_total = $payment->get_total_amount();

		if ( null === $current_total ) {
			return;
		}

		/**
		 * The value of a money object is the value of its number object, a numeric string.
		 *
		 * @link https://github.com/pronamic/wp-money/blob/v2.5.0/src/Money.php#L180-L187
		 * @link https://github.com/pronamic/wp-number/blob/v1.4.1/src/Number.php#L120-L128
		 * @var numeric-string $current_total_value
		 */
		$current_total_value = $current_total->get_value();

		if ( $current_total_value >= $minimum_amount ) {
			return;
		}

		$adjustment_amount = new TaxedMoney(
			$minimum_amount - $current_total_value,
			$current_total->get_currency(),
			null,
			$current_total instanceof TaxedMoney ? $current_total->get_tax_percentage() : null
		);

		$adjustment_line = $payment->lines->new_line();

		$adjustment_line->set_name( \__( 'Minimum amount adjustment', 'pronamic-pay-memberpress' ) );
		$adjustment_line->set_quantity( new Number( 1 ) );
		$adjustment_line->set_unit_price( $adjustment_amount );
		$adjustment_line->set_total_amount( $adjustment_amount );

		$payment->set_total_amount( $payment->lines->get_amount() );
	}

	/**
	 * Get config ID.
	 *
	 * @return int|null
	 */
	protected function get_config_id() {
		// Get config ID setting.
		$config_id = $this->settings->config_id;

		// Check empty config ID.
		if ( empty( $config_id ) ) {
			$config_id = \get_option( 'pronamic_pay_config_id' );
		}

		// Check empty config ID.
		if ( empty( $config_id ) ) {
			$config_id = null;
		}

		return (int) $config_id;
	}
}
