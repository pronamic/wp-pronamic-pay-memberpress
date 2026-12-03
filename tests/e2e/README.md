# End-to-end tests

Scenarios for renewals, upgrades, downgrades and cancellations of MemberPress
subscriptions that are paid through Pronamic Pay. They run against `wp-env`
with Playwright and need no account at a payment provider.

The tests in `specs/mollie/` run in the browser against the test mode of
Mollie and need a Mollie test API key, see
[Tests against Mollie](#tests-against-mollie). Without a key they are skipped.

## Run

```sh
npm install
npx playwright install chromium
npx wp-env start
npm run e2e:seed
npm run e2e
```

- `npm run e2e -- -g "older subscription"` runs the tests with a matching title.
- `npm run e2e:report` opens the HTML report, with the steps, a video, a trace
  and screenshots of each test.
- `npm run e2e:clean` removes everything the seed and the tests created.

A run takes about three minutes. Every test adds its own member, so the suite
can run again without a reset.

A failing test is a known issue that is not fixed yet: the tests describe the
intended behaviour and are not marked as expected failures.

## How it works

| Part | What it does |
|---|---|
| `.wp-env.json` | Pronamic Pay from WordPress.org, MemberPress, this repository as the plugin `pronamic-pay-memberpress` and the helper plugin. `JETPACK_AUTOLOAD_DEV` makes the working copy win from the copy that Pronamic Pay bundles. |
| `plugin/includes/mollie-mock.php` | Answers the requests to `api.mollie.com` with the API key of the seeded mock configuration. Payments run through the real Pronamic Pay and Mollie gateway code. A recurring payment starts as a pending direct debit. Requests with another API key go to Mollie. |
| `plugin/includes/mail-catcher.php` | Remembers emails instead of sending them. |
| `plugin/includes/class-command.php` | The `wp pronamic-pay-memberpress-e2e` commands. |
| `helpers/wp.js` | Runs the commands from Playwright and takes the screenshots. |
| `helpers/mollie.js` | Checks out in the browser and completes the pages of Mollie. |
| `specs/` | The scenarios. |
| `specs/mollie/` | The scenarios against the test mode of Mollie. |

The seed adds a Mollie configuration, three MemberPress payment methods
(generic "Pronamic", iDEAL and direct debit via iDEAL), the memberships Ontdek
(free), Plus (maand), Plus (jaar) and Premium (maand) in a group with an
upgrade path and Ontdek as fallback, a membership in a group without upgrade
path, a one-time membership, and 30 members. It allows members to pause their
subscription.

## Walk through a scenario by hand

```sh
alias e2e='npx wp-env run cli wp pronamic-pay-memberpress-e2e'

# A member whose monthly membership is due, prints the IDs.
e2e member --gateway=generic

# Start the follow-up payment of the MemberPress subscription.
e2e renew <memberpress-subscription>

# Two days pass, MemberPress handles the expired transaction.
e2e shift <user> --days=2
e2e expire-events

# The direct debit succeeds (or --status=failed).
e2e pay <pronamic-payment>

# Subscriptions, transactions, events, notes and emails of the member.
e2e state <user>
```

Other commands: `signup <user> <product>` (upgrade), `free <user>`
(downgrade to the free membership), `cancel <memberpress-subscription>`,
`refund <memberpress-transaction>` (the refund button in the MemberPress admin),
`pause <memberpress-subscription>` and `resume <memberpress-subscription>` (the pause and resume links on the account page)
and `renew <memberpress-subscription> --manual` (a payment on the renewal page
of Pronamic Pay instead of a direct debit).
`e2e member --limit-cycles=2` ends the subscription after two payments and
`e2e member --first-payment=canceled` lets the first payment fail.
`e2e member --with=old-sub,fallback` adds an older subscription that was never
cancelled or an active fallback transaction. With `old-sub-due` the direct debit of that older subscription is
due today. `e2e help <command>` describes the options.

Log in at http://localhost:8888/wp-admin/ with `admin` / `password` to look at
the result.

## Tests against Mollie

```sh
export MOLLIE_API_KEY=test_…
npm run e2e:seed
npm run e2e:seed-mollie
npm run e2e -- specs/mollie
```

`e2e:seed-mollie` adds the gateway configuration "Mollie (E2E test mode)" with
the key and four MemberPress payment methods with the label "Mollie test:":
generic, iDEAL, direct debit via iDEAL and credit card. The tests run it
themselves as well. The key stays in the environment variable and in the
database of `wp-env`, never in the repository.

A member checks out on the MemberPress registration page in the browser, goes
to Mollie and chooses the status of the test payment there: the payment method
(generic), the bank (iDEAL), the test card of Mollie (credit card) and then
paid, failed, canceled or expired.

| Spec | Scenarios |
|---|---|
| `checkout.spec.js` | Checkout as a new member with every payment method, a one-time membership and a second membership of a member that is logged in. |
| `checkout-failed.spec.js` | A first payment that fails, is canceled or expires: the error on the membership page, the failed transaction email and a second checkout. |
| `renewal.spec.js` | The recurring payment on the mandate (direct debit, credit card), a direct debit that fails and a payment on the renewal page of Pronamic Pay. |
| `mandate.spec.js` | A new payment method on the mandate page of Pronamic Pay, with a verification payment at Mollie. |
| `account.spec.js` | The account page of MemberPress: update the payment method, pause, resume, change plan and cancel. |
| `refund.spec.js` | The refund button in the MemberPress admin, the refund at Mollie. |

Mollie can not reach the webhook on localhost. Pronamic Pay gets the status of
a payment when the member returns from Mollie, and `e2e check <pronamic-payment>`
gets it as the webhook does. A direct debit stays pending at Mollie, the tests
set its status on the test mode page of Mollie (`mollie_change_state_url` of
`check`). Mollie charges a credit card right away.

Commands for these tests: `seed-mollie --api-key=<key>`,
`member-by-email <email>` (the IDs and the renewal and mandate page URLs of a
member that signed up in the browser), `due <memberpress-subscription>` (the
next payment is due today) and `check <pronamic-payment>`.

To pay by hand with the key, choose a "Mollie test:" payment method on a
registration page, for example http://localhost:8888/register/plus-maand/.

## Screenshots and videos

- `artifacts/screenshots/<test>/timeline.md`: what changed for the member at
  each step: statuses, expiry dates, events, notes and emails. Lines that
  start with `WARNING` take a paid membership away (a cancelled subscription,
  an expiry date in the past, the "automatic payments stopped" email). That
  is intended in the upgrade, downgrade and cancellation tests and a defect
  in a renewal.
- `artifacts/screenshots/<test>/<step>-<screen>.png`: the MemberPress
  subscriptions and transactions of the member and the Pronamic Pay
  subscription, at each documented step.
- `artifacts/test-results/<test>/video.webm` and `trace.zip`. The tests
  against Mollie also attach the video of the browser of the member and
  screenshots of the pages of Mollie.
- `artifacts/report/`: the HTML report, `npm run e2e:report` opens it. Each
  test lists its steps with the changes, the state as JSON, the screenshots,
  the video and the trace.

## Limits

- The Mollie mock tests this integration and the Mollie gateway, not Mollie.
  The tests in `specs/mollie/` do, and depend on the pages of the test mode
  of Mollie: a change there can break `helpers/mollie.js`.
- Pronamic Pay only starts a follow-up payment within a day of the next
  payment date. A direct debit that stays pending for days is simulated by
  starting the payment first and moving the MemberPress dates back after
  (`shift`).
- `.wp-env.json` pins the MemberPress version. To test another one, change
  the tag and run `composer update pronamic/memberpress` to get the same
  version in `vendor`: that development dependency is part of the autoloader
  of the working copy and its classes win from those of the MemberPress
  plugin. The commands stop if the versions differ.
