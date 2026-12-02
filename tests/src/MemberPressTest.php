<?php
/**
 * MemberPress test
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

namespace Pronamic\WordPress\Pay\Extensions\MemberPress;

use Yoast\PHPUnitPolyfills\TestCases\TestCase;

/**
 * MemberPress test class
 */
class MemberPressTest extends TestCase {
	/**
	 * Test class.
	 */
	public function test_class() {
		$this->assertTrue( class_exists( __NAMESPACE__ . '\MemberPress' ) );
	}
}
