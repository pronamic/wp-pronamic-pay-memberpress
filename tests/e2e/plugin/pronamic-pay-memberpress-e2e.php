<?php
/**
 * Plugin Name: Pronamic Pay MemberPress E2E
 * Description: Test helper for the end-to-end tests of the Pronamic Pay MemberPress integration: mocks the Mollie API, captures emails and adds WP-CLI commands to seed data and to run scenarios. Never use this on a live site.
 * Version: 1.0.0
 * Requires PHP: 8.2
 * Author: Pronamic
 * License: GPL-3.0-or-later
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress\E2E
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress\E2E;

if ( ! \defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/includes/mollie-mock.php';
require_once __DIR__ . '/includes/mail-catcher.php';
require_once __DIR__ . '/includes/third-party.php';

if ( \defined( 'WP_CLI' ) && WP_CLI ) {
	require_once __DIR__ . '/includes/data.php';
	require_once __DIR__ . '/includes/class-command.php';

	\WP_CLI::add_command( 'pronamic-pay-memberpress-e2e', Command::class );
}
