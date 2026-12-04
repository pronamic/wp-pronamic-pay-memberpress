# Change Log

All notable changes to this project will be documented in this file.

This projects adheres to [Semantic Versioning](http://semver.org/) and [Keep a CHANGELOG](http://keepachangelog.com/).

## [Unreleased][unreleased]

## [5.0.0] - 2026-12-04

### Changed

- Changed text domain from `pronamic_ideal` to `pronamic-pay-memberpress`.
- Requires PHP 8.3 or higher.
- Modernized code with Rector to PHP 8.3.
- Requires WordPress 6.8 or higher. Removed dead code from the gateway, the unused `email` and `sandbox` gateway settings and the unused `Extension::SLUG` constant, and updated the repository URLs in `composer.json` and `package.json` ([#103](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/103)).
- Marked the gateways for Bitcoin, Direct Debit via SOFORT, Giropay and SOFORT Banking as deprecated in their name, such as "Pronamic - Giropay (deprecated)" in the list of gateways in the MemberPress settings, as payment providers no longer offer these payment methods. The gateways stay for existing installations ([#115](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/115)).
- Requires MemberPress 1.14.4 or higher: the gateway relies on the amount of the first payment that MemberPress stores on the transaction at checkout ([#100](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/100)).

### Fixed

- Fixed the upgrade and downgrade logic of MemberPress running for every renewal payment, it now only runs for the first payment. A renewal payment no longer cancels another subscription of the member in the same group ([#55](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/55)).
- Fixed the upgrade or downgrade notice being sent twice for the first payment of a subscription.
- Fixed the "automatic payments stopped" email being sent when MemberPress cancels the old subscription of an upgrade or downgrade silently.
- Fixed the MemberPress integration being registered twice when Pronamic Pay also bundles it, which ran every action twice and sent emails such as the failed transaction email twice ([#57](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/57)).
- Fixed a renewal paid on the renewal page of Pronamic Pay being handled as a signup. A follow-up payment is now recognized by its MemberPress transaction, not by the `mollie_sequence_type` meta of a direct debit ([#59](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/59)).
- Fixed `limit_reached_actions()` running for every cancellation and the transactions of a subscription without payments being expired on cancellation, the gateway now follows the `expire` flag of MemberPress as its own gateways do ([#61](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/61)).
- Fixed the limit of payment cycles of a membership not being applied: MemberPress now cancels the subscription, without notices, once the limit is reached ([#63](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/63)).
- Fixed the refunded transaction email being sent twice for a refund in the MemberPress admin, and the refund date of the transaction not being set ([#65](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/65)).
- Fixed the payment form of the two-step checkout without the MemberPress checkout token, MemberPress redirected visitors who are not logged in back to the membership page ([#67](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/67)).
- Fixed the redirect after a cancelled, expired or failed first payment, it now shows the error on the membership page instead of using the `payment_form` action that MemberPress no longer has ([#69](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/69)).
- Fixed the failed transaction emails being sent when a member cancels the first payment or lets it expire ([#70](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/70)).
- Fixed the next payment date of a subscription being reset to its start date when the MemberPress subscription is saved after the last period. A subscription with a limit of 1 payment cycle was charged twice ([#79](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/79)).
- Fixed a failed direct debit expiring the transaction of a later renewal that was already paid, which ended the membership. A cancelled or expired renewal, such as one cancelled at the bank on the renewal page, no longer ends the paid period either ([#25](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/25)).
- Fixed members choosing a payment method without an active MemberPress gateway on the page to update their payment method, which left the old gateway on the MemberPress subscription. The page now only offers the payment methods of the active MemberPress gateways ([#19](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/19)).
- Fixed the MemberPress subscription getting the generic or iDEAL gateway after a change of the payment method to direct debit via iDEAL or credit card on the mandate page. The gateway now follows the payment method that the member chose, not the method that Mollie reports for the payment ([#84](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/84)).
- Fixed the checkout sending the member to the thank-you page without a payment when the Pronamic Pay gateway configuration of the MemberPress payment method does not exist. The checkout now shows an error ([#87](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/87)).
- Fixed pausing, resuming, cancelling or deleting a MemberPress subscription changing the Pronamic Pay subscription of another extension with the same source ID, such as a WooCommerce subscription. The Pronamic Pay subscription is now looked up by the `memberpress_subscription` source and the source ID ([#88](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/88)).
- Fixed a change of the billing period of a membership, such as from monthly to yearly, changing the payment interval of existing subscriptions when the MemberPress subscription is saved. The interval now follows the period of the MemberPress subscription ([#89](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/89)).
- Fixed MemberPress reporting success when a subscription was not paused, resumed or cancelled. The gateway now throws an exception, as the gateways of MemberPress do, when the subscription is already paused, active or cancelled, and when a subscription to pause or resume has no Pronamic Pay subscription. Cancelling a MemberPress subscription without a Pronamic Pay subscription now cancels the MemberPress subscription ([#90](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/90)).
- Fixed the MemberPress subscription staying enabled when the Pronamic Pay subscription is cancelled, such as by the member on the cancel page of Pronamic Pay or by an administrator. The MemberPress subscription is now cancelled as well, with the cancellation notices of MemberPress ([#91](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/91)).
- Fixed the limit reached actions of MemberPress, with the `mepr_limit_payment_cycles_reached` action, running a second time when the Pronamic Pay subscription completes after the last payment cycle. They now run once, when MemberPress cancels the subscription at the limit of payment cycles ([#92](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/92)).
- Fixed the "Update" link on the account page being shown for a subscription without a Pronamic Pay subscription, where the page could only tell that the payment method can not be updated. The link is now hidden, as MemberPress allows a gateway to do ([#102](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/102)).
- Fixed the generic "Pronamic" gateway, without a fixed payment method, not having the subscription capabilities of MemberPress, so members could not pause and resume a subscription that was started with it. The gateway now has these capabilities when the Pronamic Pay gateway supports recurring payments ([#94](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/94)).
- Fixed a PHP error in the gateway of the payment provider ending the checkout with a fatal error when the payment is started. The checkout now shows an error, as it does for an exception ([#103](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/103)).
- Fixed MemberPress seeing every Pronamic Pay gateway as live. `is_test_mode()` now follows the mode of the Pronamic Pay gateway configuration, for example for the `livemode` value in the usage data of MemberPress ([#101](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/101)).
- Fixed a refund in the MemberPress admin going to the newest payment of the transaction, also when that payment was not paid, and for the total amount, also when the payment was already partly refunded. The refund now goes to the paid payment, for the amount that is not refunded yet ([#114](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/114)).
- Fixed a payment method without support for recurring payments, such as Klarna, in3 or bank transfer, being offered for a recurring membership, which left a subscription that can never be collected automatically. The payment method is now left out of the payment methods of a recurring membership, and a payment for a recurring membership fails for such a payment method ([#93](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/93)).
- Fixed the amount of the first payment of a subscription with a paid trial depending on the invoice of MemberPress being rendered when the payment starts. The gateway now keeps the amount, the tax and the total that MemberPress stores on the first transaction at checkout. A trial of 0 days, which a coupon with a trial override can create, is handled as no trial, as the checkout of MemberPress does ([#100](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/100)).
- Fixed MemberPress reporting success when a member pauses or resumes a subscription whose Pronamic Pay subscription is cancelled or completed, which left a paused or enabled MemberPress subscription without payments to follow. The gateway now throws an exception and leaves the MemberPress subscription as it is, as the gateways of MemberPress do when the payment provider can not pause or resume the subscription ([#108](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/108)).
- Fixed a refunded transaction changing to failed, with the failed transaction emails for a failed payment, when another payment of the transaction that was never paid fails, is cancelled or expires. The transaction now stays refunded ([#121](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/121)).

### Added

- Added pausing and resuming subscriptions for members, when MemberPress allows it. A subscription resumed after its paid period is paid right away, as the Stripe gateway of MemberPress does, and a limit of payment cycles still counts every payment ([#11](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/11)).
- Added the admin email for a new subscription, as the gateways of MemberPress send it ([#72](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/72)).
- Added the currency of the MemberPress transaction and subscription to the Pronamic payment and subscription, with the currency of the site as default ([#73](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/73)).
- Added the subscription ID to the thank-you page URL, as the checkout of MemberPress does ([#74](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/74)).
- Added the Dutch translation.

Full set of changes: [`4.11.2...5.0.0`][5.0.0]

[5.0.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.11.2...v5.0.0

## [4.11.2] - 2026-11-02

### Composer

- Changed `automattic/jetpack-autoloader` from `^5.0` to `^5.0 || ^6.0` to allow Jetpack Autoloader 6.x. Jetpack Autoloader 6.0.0 only raises its minimum PHP version to 7.4. Release notes: https://github.com/Automattic/jetpack-autoloader/blob/v6.0.0/CHANGELOG.md

Full set of changes: [`4.11.1...4.11.2`][4.11.2]

[4.11.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.11.1...v4.11.2

## [4.11.1] - 2026-10-21

### Fixed

- Fixed subscription cancellation for payment methods without recurring support ([#42](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/42)).

Full Changelog: [`4.11.0...4.11.1`][4.11.1]

[4.11.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.11.0...v4.11.1

## [4.11.0] - 2026-07-31

### Changed

- Updated codebase to be compatible with PHP 8.2 (via Rector).

### Removed

- Removed the unused `memberpress_subscription_transition_status()` method.

### Composer

- Changed `woocommerce/action-scheduler` from `^3.4` to `^3.4 || ^4.0`.
  - Action Scheduler `4.0.0` introduces breaking changes: action arguments are now taken into account when scheduling unique actions, and failed actions are automatically purged after 3 months by default (configurable via the `action_scheduler_retention_period_for_failed` filter). It also improves cleanup performance and raises the minimum WordPress version to 6.8. See the [Action Scheduler 4.0.0 release notes](https://github.com/woocommerce/action-scheduler/releases/tag/4.0.0).

Full set of changes: [`4.10.0...4.11.0`][4.11.0]

[4.11.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.10.0...v4.11.0

## [4.10.0] - 2026-01-27

### Added

- Added checkout description setting.
- Added minimum payment amount setting.

### Commits

- Require PHP 8.2 or higher ([6257141](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/62571416aa25a59422d398a53d2e7191720051b4))

### Composer

- Added `automattic/jetpack-autoloader` `^5.0`.
- Changed `php` from `>=7.4` to `>=8.2`.

Full set of changes: [`4.9.0...4.10.0`][4.10.0]

[4.10.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.9.0...v4.10.0

## [4.9.0] - 2026-01-05

### Commits

- Merge pull request #28 from pronamic/core-230-payment-line-quantity-type ([95c34d8](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/95c34d89146b0c75eb39d3f7459bbb65550e7cca))
- Updated for quantity `Number` (https://github.com/pronamic/wp-pay-core/issues/230). ([389d456](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/389d456e629a2b38e0b67b8d507a3019d672a2ff))

### Composer

- Added `pronamic/wp-number` `^1.4`.

Full set of changes: [`4.8.5...4.9.0`][4.9.0]

[4.9.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.8.5...v4.9.0

## [4.8.5] - 2025-11-11

### Commits

- Added this point we shoud not use translation functions. ([7bc90d5](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/7bc90d57b3cfff068c59e703a57afa32e7b1d9de))

Full set of changes: [`4.8.4...4.8.5`][4.8.5]

[4.8.5]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.8.4...v4.8.5

## [4.8.4] - 2025-09-17

### Changed

- Improve setting gateway capabilities. ([760b1ec](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/760b1ec20fec03b48ae8b9abeeb706f19c5566d9))

Full set of changes: [`4.8.3...4.8.4`][4.8.4]

[4.8.4]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.8.3...v4.8.4

## [4.8.3] - 2025-06-19

### Commits

- Updated packages. ([429fbb8](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/429fbb801cbd5f132523c7dace20c52d50b3fd1f))
- Fixed typo. ([0837c76](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/0837c76e581e97ffd4c8008ea0cde14a61e0bb21))

Full set of changes: [`4.8.2...4.8.3`][4.8.3]

[4.8.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.8.2...v4.8.3

## [4.8.2] - 2024-12-17

### Commits

- Added Composer `build` and `release` scripts. ([e77c0e6](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/e77c0e6f13914c205b6da60c123d4e2c0832f5f8))

Full set of changes: [`4.8.1...4.8.2`][4.8.2]

[4.8.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.8.1...v4.8.2

## [4.8.1] - 2024-09-27

### Fixed

- Improved updating MemberPress subscription gateway only on payment method changes. ([#22](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/22))

Full set of changes: [`4.8.0...4.8.1`][4.8.1]

[4.8.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.8.0...v4.8.1

## [4.8.0] - 2024-07-24

### Changed

- Send refund notices also for chargebacks. ([024dd78](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/024dd78b533b12c8183b8872cd4d3d2f2efb5cde))

Full set of changes: [`4.7.11...4.8.0`][4.8.0]

[4.8.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.11...v4.8.0

## [4.7.11] - 2023-12-18

### Fixed

- Fixed problem with taxes and coupon codes [#13](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/13) [#17](https://github.com/pronamic/wp-pronamic-pay-memberpress/issues/17)

Full set of changes: [`4.7.10...4.7.11`][4.7.11]

[4.7.11]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.10...v4.7.11

## [4.7.10] - 2023-07-18

### Commits

- Get invoice to get updated transaction total for trial. ([af62237](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/af62237830861ca59ad8713d143c74a1bda1e4aa))

Full set of changes: [`4.7.9...4.7.10`][4.7.10]

[4.7.10]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.9...v4.7.10

## [4.7.9] - 2023-07-12

### Commits

- Added support for in3 payment method. ([d8d7ef8](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/d8d7ef8d1197383e6b727d1e498b138084ad2681))

Full set of changes: [`4.7.8...4.7.9`][4.7.9]

[4.7.9]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.8...v4.7.9

## [4.7.8] - 2023-06-01

### Commits

- Switch from `pronamic/wp-deployer` to `pronamic/pronamic-cli`. ([b3577e0](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/b3577e035e66b47548d02c3b4b2aba9c1d50201d))
- Updated .gitattributes ([35fb2e0](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/35fb2e05b08fe9157d85dad25b2c3ff54ff9f240))

Full set of changes: [`4.7.7...4.7.8`][4.7.8]

[4.7.8]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.7...v4.7.8

## [4.7.7] - 2023-03-30

### Commits

- Fixed refunded amount check. ([7ac8c62](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/7ac8c62b3c77195203f588fab847ac2cbdf764f2))

### Composer

- Added `woocommerce/action-scheduler` `^3.4`.
Full set of changes: [`4.7.6...4.7.7`][4.7.7]

[4.7.7]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.6...v4.7.7

## [4.7.6] - 2023-03-29

### Commits

- Set Composer type to WordPress plugin. ([e963ad6](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/e963ad6107c7f6405b01e15bdb714132ccf5ab4a))
- Use new refunds API. ([a5422a3](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/a5422a3ca956a84b53d8762a3605ddc032ea51a1))
- Updated .gitattributes ([4486c56](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/4486c565d29ece75c555441a2cda3f52600fea73))

### Composer

- Changed `wp-pay/core` from `^4.6` to `v4.9.0`.
	Release notes: https://github.com/pronamic/wp-pay-core/releases/tag/v4.9.0
Full set of changes: [`4.7.5...4.7.6`][4.7.6]

[4.7.6]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.5...v4.7.6

## [4.7.5] - 2023-02-17

### Commits

- Fixed setting expiry date for trial period transaction. ([a56a0b9](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/a56a0b90a710f6cc4e4fbf520803135c4d7dee7b))

Full set of changes: [`4.7.4...4.7.5`][4.7.5]

[4.7.5]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.4...v4.7.5

## [4.7.4] - 2023-02-08
### Commits

- Don't send signup notices for recurring payments. ([8a574ea](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/8a574ea5a4342a5f660c5f2ead1271ae558fa9c5))

Full set of changes: [`4.7.3...4.7.4`][4.7.4]

[4.7.4]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.3...v4.7.4

## [4.7.3] - 2023-02-07
### Changed

- Upgrade `3.1.0` now runs asynchronously.
Full set of changes: [`4.7.2...4.7.3`][4.7.3]

[4.7.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.2...v4.7.3

## [4.7.2] - 2023-01-31
### Composer

- Changed `php` from `>=8.0` to `>=7.4`.
Full set of changes: [`4.7.1...4.7.2`][4.7.2]

[4.7.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.1...v4.7.2

## [4.7.1] - 2023-01-18

### Commits

- Trigger `pronamic_pay_payment_fulfilled` action if payment is completed. ([0449e17](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/0449e172e2952d5682b18ff40edfddbd4eb1bd5e))
- Happy 2023. ([515c4df](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/515c4df9d602b1d1deff17966f149d79cb76a70f))

Full set of changes: [`4.7.0...4.7.1`][4.7.1]

[4.7.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.7.0...v4.7.1

## [4.7.0] - 2022-12-23

### Commits

- Added "Requires Plugins" header. ([3a0c924](https://github.com/pronamic/wp-pronamic-pay-memberpress/commit/3a0c9241b862008bb28c52d5381d30565ffc3a44))

### Composer

- Changed `php` from `>=5.6.20` to `>=8.0`.
- Changed `wp-pay/core` from `^4.5` to `v4.6.0`.
	Release notes: https://github.com/pronamic/wp-pay-core/releases/tag/v4.6.0
Full set of changes: [`4.6.0...4.7.0`][4.7.0]

[4.7.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.6.0...v4.7.0

## [4.6.0] - 2022-11-07
- Prevent recurring payment at gateways without recurring support. [#7](https://github.com/pronamic/wp-pronamic-pay-memberpress/pull/7)

## [4.5.1] - 2022-09-27
- Update to `wp-pay/core` version `^4.4`.

## [4.5.0] - 2022-09-26
- Updated for new payment methods and fields registration.

## [4.4.0] - 2022-07-01
### Added
- Added support for Klarna Pay Now, Klarna Pay Later and Klarna Pay Over Time ([pronamic/wp-pronamic-pay#190](https://github.com/pronamic/wp-pronamic-pay/issues/190)).

## [4.3.0] - 2022-05-30
### Added
- Added support for refunds and chargebacks (resolves [pronamic/wp-pronamic-pay#165](https://github.com/pronamic/wp-pronamic-pay/issues/165)).

## [4.2.0] - 2022-05-04
### Changed
- Update subscription phases on MemberPress subscription updates.
- Added subscription status and next payment date to MemberPress subscription form.
- Added payment status to MemberPress transaction form.

## [4.1.0] - 2022-04-11
- Call limit reached actions on subscription completion (fixes #2).

## [4.0.1] - 2022-02-16
- Fixed MemberPress gateway capabilities based on gateway support.
- Fixed confirming subscription confirmation transaction only for recurring payments.

## [4.0.0] - 2022-01-10
### Changed
- Updated to https://github.com/pronamic/wp-pay-core/releases/tag/4.0.0.

## [3.1.0] - 2021-09-03
- Completely revised integration.
- Improved support for free (amount = 0) transactions.
- Improved support for subscription upgrades and downgrades.
- Account page 'Update' allows users to manually pay for last period if payment failed.
- Added Pronamic payment column to the MemberPress transactions table in WordPress admin dashboard.
- Temporarily removed support for suspend and resume subscriptions due to unintended behavior.

## [3.0.3] - 2021-08-19
- Added Giropay gateway.

## [3.0.2] - 2021-08-16
- Fixed "Fatal error: Uncaught Error: Call to a member function get_periods() on bool".

## [3.0.1] - 2021-08-13
- Fixed "Fatal error: Uncaught Error: Class 'Pronamic\WordPress\Pay\Extensions\MemberPress\Money' not found".

## [3.0.0] - 2021-08-05
- Updated to `pronamic/wp-pay-core`  version `3.0.0`.
- Updated to `pronamic/wp-money`  version `2.0.0`.
- Changed `TaxedMoney` to `Money`, no tax info.
- Switched to `pronamic/wp-coding-standards`.
- Added subscription email parameters.

## [2.3.3] - 2021-06-18
- Added subscription mandate selection link to account update page.
- Fixed updating gateway in subscription/transaction on payment method update (via mandate selection URL).

## [2.3.2] - 2021-05-28
- Improved setting tax amount and rate in trial phase.

## [2.3.1] - 2021-05-11
- Use default gateway configuration setting.
- Reduced magic in MemberPress payment address transformation function.
- Improved tax calculation of payment from MemberPress subscription in trial (coupon code).

## [2.3.0] - 2021-04-26
- Added support for single-page checkout.

## [2.2.3] - 2021-02-08
- Fixed showing payment method specific input fields.

## [2.2.2] - 2021-01-18
- Added support for recurring payments with Apple Pay.
- Updated payment method icons to use wp-pay/logos library.

## [2.2.1] - 2021-01-14
- Updated packages.

## [2.2.0] - 2020-11-09
- Added Przelewy24 payment method.
- Added support for new subscription phases and periods.
- Added support for trials and (prorated) upgrades/downgrade.
- Set Pronamic Pay subscription on hold if non-recurring payment fails.

## [2.1.3] - 2020-08-05
- Fixed reactivating cancelled MemberPress subscription when pending recurring payment completes.

## [2.1.2] - 2020-04-20
- Fixed setting `complete` transaction status to `pending` again on free downgrade.

## [2.1.1] - 2020-04-03
- Fixed "PHP Warning: call_user_func() expects parameter 1 to be a valid callback".
- Updated integration dependencies.
- Set plugin integration name.

## [2.1.0] - 2020-03-19
- Extension extends abstract plugin integration.

## [2.0.13] - 2020-02-03
- Explicitly set transaction expiry date.

## [2.0.12] - 2019-12-22
- Improved error handling with exceptions.

## [2.0.11] - 2019-10-04
- Fixed showing lifetime columns on MemberPress subscriptions page if plugin is loaded before MemberPress.

## [2.0.10] - 2019-09-02
- Fix error "`DatePeriod::__construct()`: The recurrence count '0' is invalid. Needs to be > 0".

## [2.0.9] - 2019-08-26
- Updated packages.

## [2.0.8] - 2019-05-15
- Fix subscription source ID bug.
- Add more payment method icons.
- Add missing capabilities to Direct Debit Bancontact/iDEAL/Sofort gateways.

## [2.0.7] - 2019-02-04
- Fixed "Given country code not ISO 3166-1 alpha-2 value".

## [2.0.6] - 2019-01-24
- Fix fatal error due to Gateway class not found when processing status updates.

## [2.0.5] - 2019-01-21
- Added admin Pronamic subscription column to MemberPress subscriptions overview.
- Updated payment and subscription creation.

## [2.0.4] - 2018-12-12
- Add support for trials with the same length as subscription period.
- Improve upgrading/downgrading.

## [2.0.3] - 2018-09-14
- Added error message on registration form for failed payment.

## [2.0.2] - 2018-08-29
- Create a 'confirmed' 'subscription_confirmation' transaction for a grace period of 15 days.

## [2.0.1] - 2018-06-01
- Improved return URL's support.
- Added subscription source URL filter.

## [2.0.0] - 2018-05-14
- Switched to PHP namespaces.

## [1.0.5] - 2017-12-12
- Added Pronamic gateway.
- Fixed MemberPress v1.3.18 redirect URL compatibility.
- Added Bitcoin and PayPal gateways.
- Updated iDEAL and PayPal icons.

## [1.0.4] - 2017-01-25
- Use MeprUtils class for sending transaction notices (Zendesk #10084).
- No longer echo invoice in payment redirect function.
- Added filter payment source description and URL.
- Use credit card alias instead of Sofort in credit card gateway.

## [1.0.3] - 2016-10-20
- Added membership slug to thank you page URL.
- Maybe cancel old subscriptions and send notices.
- Make use of new Bancontact label and constant.
- Use MemberPress transaction number in 'Thank you' redirect instead of payment source ID.

## [1.0.2] - 2016-06-08
- Added support for gateway input fields.
- Added a iDEAL icon to the iDEAL gateway.
- Only use MeprTransaction object in payment data constructor, remove unused variable `$product`

## [1.0.1] - 2016-04-13
- Implemented new redirect system.
- No longer use camelCase for payment data.
- Redirect to payment form action if payment was unsuccessful.
- Fixed number of arguments passed to send_product_welcome_notices().

## 1.0.0 - 2016-02-01
- First release.

[unreleased]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/v4.11.2...HEAD
[4.6.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.5.1...4.6.0
[4.5.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.5.0...4.5.1
[4.5.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.4.0...4.5.0
[4.4.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.3.0...4.4.0
[4.3.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.2.0...4.3.0
[4.2.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.1.0...4.2.0
[4.1.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.0.1...4.1.0
[4.0.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/4.0.0...4.0.1
[4.0.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/3.1.0...4.0.0
[3.1.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/3.0.3...3.1.0
[3.0.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/3.0.2...3.0.3
[3.0.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/3.0.1...3.0.2
[3.0.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/3.0.0...3.0.1
[3.0.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.3.3...3.0.0
[2.3.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.3.2...2.3.3
[2.3.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.3.1...2.3.2
[2.3.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.3.0...2.3.1
[2.3.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.2.3...2.3.0
[2.2.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.2.2...2.2.3
[2.2.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.2.1...2.2.2
[2.2.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.2.0...2.2.1
[2.2.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.1.3...2.2.0
[2.1.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.1.2...2.1.3
[2.1.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.1.1...2.1.2
[2.1.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.1.0...2.1.1
[2.1.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.13...2.1.0
[2.0.13]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.12...2.0.13
[2.0.12]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.11...2.0.12
[2.0.11]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.10...2.0.11
[2.0.10]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.9...2.0.10
[2.0.9]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.8...2.0.9
[2.0.8]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.7...2.0.8
[2.0.7]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.6...2.0.7
[2.0.6]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.5...2.0.6
[2.0.5]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.4...2.0.5
[2.0.4]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.3...2.0.4
[2.0.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.2...2.0.3
[2.0.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.1...2.0.2
[2.0.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/2.0.0...2.0.1
[2.0.0]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/1.0.5...2.0.0
[1.0.5]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/1.0.4...1.0.5
[1.0.4]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/1.0.3...1.0.4
[1.0.3]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/1.0.2...1.0.3
[1.0.2]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/1.0.1...1.0.2
[1.0.1]: https://github.com/pronamic/wp-pronamic-pay-memberpress/compare/1.0.0...1.0.1
