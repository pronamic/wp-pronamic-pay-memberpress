<?php
/**
 * Mail catcher.
 *
 * Emails are not sent, but remembered, so the tests can check which notices
 * a member and the administrator would have received.
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress\E2E
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\E2E;

/**
 * Get the caught emails.
 *
 * @return array<int, array{to: array<int, string>, subject: string, date: string}>
 */
function get_mails() {
	$mails = \get_option( 'pronamic_pay_memberpress_e2e_mails', [] );

	return \is_array( $mails ) ? $mails : [];
}

\add_filter(
	'pre_wp_mail',
	function ( $pre, $atts ) {
		$to = $atts['to'] ?? [];

		if ( ! \is_array( $to ) ) {
			$to = \array_map( trim( ... ), \explode( ',', (string) $to ) );
		}

		$mails = get_mails();

		$mails[] = [
			'to'      => \array_values( $to ),
			'subject' => (string) ( $atts['subject'] ?? '' ),
			'date'    => \gmdate( 'Y-m-d H:i:s' ),
		];

		\update_option( 'pronamic_pay_memberpress_e2e_mails', $mails, false );

		return true;
	},
	10,
	2
);
