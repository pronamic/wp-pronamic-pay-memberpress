<?php
/**
 * Third-party simulation.
 *
 * Imitates a plugin that enrolls a member in the free membership of a group
 * when a recurring payment completes, the way a CRM integration does with a
 * "linked tag". The enrollment uses MemberPress' own free transaction, which
 * runs the upgrade path of the group.
 *
 * Only members that were created with `--with=linked-tag` are affected.
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress\E2E
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\E2E;

use MeprEvent;
use MeprProduct;
use MeprTransaction;

\add_action(
	'mepr-event-recurring-transaction-completed',
	function ( $event ): void {
		if ( ! $event instanceof MeprEvent ) {
			return;
		}

		$transaction = $event->get_data();

		if ( ! $transaction instanceof MeprTransaction ) {
			return;
		}

		$user_id = (int) $transaction->user_id;

		if ( '1' !== \get_user_meta( $user_id, '_pronamic_pay_memberpress_e2e_linked_tag', true ) ) {
			return;
		}

		$group = $transaction->product()->group();

		if ( false === $group ) {
			return;
		}

		$fallback = $group->fallback_membership();

		if ( ! $fallback instanceof MeprProduct ) {
			return;
		}

		$free_transaction = new MeprTransaction();

		$free_transaction->user_id    = $user_id;
		$free_transaction->product_id = $fallback->ID;

		$free_transaction->store();

		MeprTransaction::create_free_transaction( $free_transaction, false );
	}
);
