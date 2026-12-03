<?php
/**
 * Mollie API mock.
 *
 * Answers the requests to `api.mollie.com` from a store in the options table,
 * so payments run through the real Pronamic Pay and Mollie gateway code
 * without a Mollie account. The status of a mock payment is changed with
 * `wp pronamic-pay-memberpress-e2e pay`.
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress\E2E
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\E2E;

/**
 * Get the mock store.
 *
 * @return array{payments: array<string, array<string, mixed>>, customers: array<string, array<string, mixed>>, unhandled: array<int, string>}
 */
function get_mollie_store() {
	$store = \get_option( 'pronamic_pay_memberpress_e2e_mollie', [] );

	if ( ! \is_array( $store ) ) {
		$store = [];
	}

	return \array_merge(
		[
			'payments'  => [],
			'customers' => [],
			'unhandled' => [],
		],
		$store
	);
}

/**
 * Update the mock store.
 *
 * @param array<string, mixed> $store Store.
 * @return void
 */
function update_mollie_store( $store ) {
	\update_option( 'pronamic_pay_memberpress_e2e_mollie', $store, false );
}

/**
 * Set the status of a mock payment.
 *
 * @param string $id     Mollie payment ID.
 * @param string $status Mollie status: open, pending, paid, failed, expired or canceled.
 * @return bool False if the mock payment does not exist.
 */
function set_mollie_payment_status( $id, $status ) {
	$store = get_mollie_store();

	if ( ! isset( $store['payments'][ $id ] ) ) {
		return false;
	}

	$store['payments'][ $id ]['status'] = $status;

	if ( 'paid' === $status ) {
		$store['payments'][ $id ]['paidAt'] = \gmdate( 'c' );

		// A paid first payment results in a mandate.
		if ( null === $store['payments'][ $id ]['mandateId'] && 'first' === $store['payments'][ $id ]['sequenceType'] ) {
			$store['payments'][ $id ]['mandateId'] = 'mdt_e2e' . \substr( $id, 6 );
		}
	}

	update_mollie_store( $store );

	return true;
}

/**
 * Build a mock HTTP response.
 *
 * @param int                  $code HTTP status code.
 * @param array<string, mixed> $data Data.
 * @return array<string, mixed>
 */
function mollie_response( $code, $data ) {
	return [
		'headers'  => [ 'content-type' => 'application/hal+json' ],
		'body'     => (string) \wp_json_encode( $data ),
		'response' => [
			'code'    => $code,
			'message' => $code < 300 ? 'OK' : 'Error',
		],
		'cookies'  => [],
		'filename' => null,
	];
}

/**
 * Build a mock mandate.
 *
 * @param string $customer_id Mollie customer ID.
 * @param string $mandate_id  Mollie mandate ID.
 * @return array<string, mixed>
 */
function mollie_mandate( $customer_id, $mandate_id ) {
	return [
		'resource'         => 'mandate',
		'id'               => $mandate_id,
		'mode'             => 'test',
		'status'           => 'valid',
		'method'           => 'directdebit',
		'details'          => [
			'consumerName'    => 'E2E Test',
			'consumerAccount' => 'NL55INGB0000000000',
			'consumerBic'     => 'INGBNL2A',
		],
		'mandateReference' => null,
		'signatureDate'    => \gmdate( 'Y-m-d' ),
		'createdAt'        => \gmdate( 'c' ),
		'_links'           => [
			'self'     => [
				'href' => 'https://api.mollie.com/v2/customers/' . $customer_id . '/mandates/' . $mandate_id,
				'type' => 'application/hal+json',
			],
			'customer' => [
				'href' => 'https://api.mollie.com/v2/customers/' . $customer_id,
				'type' => 'application/hal+json',
			],
		],
	];
}

/**
 * Decode the body of a request.
 *
 * @param mixed $body Body.
 * @return array<string, mixed>
 */
function mollie_request_data( mixed $body ) {
	if ( \is_string( $body ) ) {
		$data = \json_decode( $body, true );

		if ( ! \is_array( $data ) ) {
			\parse_str( $body, $data );
		}

		return $data;
	}

	return \is_array( $body ) ? $body : [];
}

\add_filter(
	'pre_http_request',
	function ( $pre, $args, $url ) {
		if ( 'api.mollie.com' !== \wp_parse_url( $url, \PHP_URL_HOST ) ) {
			return $pre;
		}

		/**
		 * Only answer the requests with the API key of the seeded mock
		 * configuration, a configuration with a real Mollie API key talks
		 * to Mollie.
		 */
		$headers = \array_change_key_case( (array) ( $args['headers'] ?? [] ) );

		if ( 'Bearer test_e2eMockKeyNotARealMollieKey00' !== ( $headers['authorization'] ?? '' ) ) {
			return $pre;
		}

		$method = \strtoupper( $args['method'] ?? 'GET' );
		$path   = \trim( (string) \preg_replace( '#^/v2/#', '', (string) \wp_parse_url( $url, \PHP_URL_PATH ) ), '/' );
		$parts  = \explode( '/', $path );
		$data   = mollie_request_data( $args['body'] ?? null );
		$store  = get_mollie_store();

		// Create payment.
		if ( 'POST' === $method && 'payments' === $path ) {
			// Random, the Mollie customers table of Pronamic Pay outlives the mock store.
			$id = 'tr_e2e' . \bin2hex( \random_bytes( 4 ) );

			$sequence_type = $data['sequenceType'] ?? 'oneoff';
			$is_recurring  = 'recurring' === $sequence_type;

			$payment_method = $data['method'] ?? null;

			if ( \is_array( $payment_method ) ) {
				$payment_method = \reset( $payment_method );
			}

			$payment = [
				'resource'     => 'payment',
				'id'           => $id,
				'mode'         => 'test',
				'createdAt'    => \gmdate( 'c' ),
				// A SEPA Direct Debit stays pending for a few days.
				'status'       => $is_recurring ? 'pending' : 'open',
				'amount'       => $data['amount'] ?? [
					'currency' => 'EUR',
					'value'    => '0.00',
				],
				'description'  => $data['description'] ?? '',
				'redirectUrl'  => $data['redirectUrl'] ?? null,
				'webhookUrl'   => $data['webhookUrl'] ?? null,
				'method'       => $is_recurring ? 'directdebit' : ( empty( $payment_method ) ? 'ideal' : $payment_method ),
				'metadata'     => $data['metadata'] ?? null,
				'profileId'    => 'pfl_e2e',
				'sequenceType' => $sequence_type,
				'customerId'   => $data['customerId'] ?? null,
				'mandateId'    => $is_recurring ? ( $data['mandateId'] ?? 'mdt_e2e' ) : null,
				'_links'       => [
					'self'      => [
						'href' => 'https://api.mollie.com/v2/payments/' . $id,
						'type' => 'application/hal+json',
					],
					'checkout'  => [
						'href' => \home_url( '/?e2e-mollie-checkout=' . $id ),
						'type' => 'text/html',
					],
					'dashboard' => [
						'href' => 'https://www.mollie.com/dashboard/payments/' . $id,
						'type' => 'text/html',
					],
				],
			];

			$store['payments'][ $id ] = $payment;

			update_mollie_store( $store );

			return mollie_response( 201, $payment );
		}

		// Get payment.
		if ( 'GET' === $method && 2 === \count( $parts ) && 'payments' === $parts[0] && isset( $store['payments'][ $parts[1] ] ) ) {
			return mollie_response( 200, $store['payments'][ $parts[1] ] );
		}

		// Create payment refund.
		if ( 'POST' === $method && 3 === \count( $parts ) && 'payments' === $parts[0] && 'refunds' === $parts[2] && isset( $store['payments'][ $parts[1] ] ) ) {
			$id = 're_e2e' . \bin2hex( \random_bytes( 4 ) );

			$refund = [
				'resource'    => 'refund',
				'id'          => $id,
				'amount'      => $data['amount'] ?? $store['payments'][ $parts[1] ]['amount'],
				'description' => $data['description'] ?? '',
				'status'      => 'pending',
				'paymentId'   => $parts[1],
				'createdAt'   => \gmdate( 'c' ),
				'metadata'    => $data['metadata'] ?? null,
			];

			$store['refunds'][ $id ] = $refund;

			update_mollie_store( $store );

			return mollie_response( 201, $refund );
		}

		// Create customer.
		if ( 'POST' === $method && 'customers' === $path ) {
			$id = 'cst_e2e' . \bin2hex( \random_bytes( 4 ) );

			$customer = [
				'resource'  => 'customer',
				'id'        => $id,
				'mode'      => 'test',
				'name'      => $data['name'] ?? null,
				'email'     => $data['email'] ?? null,
				'locale'    => $data['locale'] ?? null,
				'metadata'  => $data['metadata'] ?? null,
				'createdAt' => \gmdate( 'c' ),
				'_links'    => [
					'self' => [
						'href' => 'https://api.mollie.com/v2/customers/' . $id,
						'type' => 'application/hal+json',
					],
				],
			];

			$store['customers'][ $id ] = $customer;

			update_mollie_store( $store );

			return mollie_response( 201, $customer );
		}

		// Get customer.
		if ( 'GET' === $method && 2 === \count( $parts ) && 'customers' === $parts[0] && isset( $store['customers'][ $parts[1] ] ) ) {
			return mollie_response( 200, $store['customers'][ $parts[1] ] );
		}

		// Get mandates.
		if ( 'GET' === $method && 3 === \count( $parts ) && 'customers' === $parts[0] && 'mandates' === $parts[2] ) {
			return mollie_response(
				200,
				[
					'count'     => 1,
					'_embedded' => [
						'mandates' => [ mollie_mandate( $parts[1], 'mdt_e2e' ) ],
					],
					'_links'    => [
						'self' => [
							'href' => $url,
							'type' => 'application/hal+json',
						],
					],
				]
			);
		}

		// Get mandate.
		if ( 'GET' === $method && 4 === \count( $parts ) && 'customers' === $parts[0] && 'mandates' === $parts[2] ) {
			return mollie_response( 200, mollie_mandate( $parts[1], $parts[3] ) );
		}

		// Anything else is remembered, so missing routes show up in the state.
		$store['unhandled'][] = $method . ' ' . $path;

		update_mollie_store( $store );

		return mollie_response(
			404,
			[
				'status' => 404,
				'title'  => 'Not Found',
				'detail' => 'E2E Mollie mock: no route for ' . $method . ' ' . $path,
				'_links' => [
					'documentation' => [
						'href' => 'https://docs.mollie.com/',
						'type' => 'text/html',
					],
				],
			]
		);
	},
	10,
	3
);
