<?php
/**
 * Plugin Name: Pronamic Pay MemberPress Add-On
 * Plugin URI: https://www.pronamic.eu/plugins/pronamic-pay-memberpress/
 * Description: Extend the Pronamic Pay plugin with MemberPress support to receive payments through a variety of payment providers.
 *
 * Version: 4.11.2
 * Requires at least: 6.8
 * Requires PHP: 8.3
 *
 * Author: Pronamic
 * Author URI: https://www.pronamic.eu/
 *
 * Text Domain: pronamic-pay-memberpress
 * Domain Path: /languages/
 *
 * License: GPL-3.0-or-later
 *
 * Requires Plugins: pronamic-ideal
 * Depends: wp-pay/core
 *
 * GitHub URI: https://github.com/pronamic/wp-pronamic-pay-memberpress
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Autoload.
 */
$autoload_path = __DIR__ . '/vendor/autoload_packages.php';

if ( \file_exists( $autoload_path ) ) {
	require_once $autoload_path;
}

/**
 * Setup.
 */
\add_filter(
	'pronamic_pay_plugin_integrations',
	function ( $integrations ) {
		foreach ( $integrations as $integration ) {
			if ( $integration instanceof \Pronamic\WordPress\Pay\Extensions\MemberPress\Extension ) {
				return $integrations;
			}
		}

		/**
		 * Pronamic Pay adds the integrations it bundles by class name, if
		 * that key does not exist yet.
		 *
		 * @link https://github.com/pronamic/wp-pronamic-pay/blob/v11.6.1/pronamic-ideal.php#L95-L120
		 */
		$integrations[ \Pronamic\WordPress\Pay\Extensions\MemberPress\Extension::class ] = new \Pronamic\WordPress\Pay\Extensions\MemberPress\Extension();

		return $integrations;
	},
	9
);
