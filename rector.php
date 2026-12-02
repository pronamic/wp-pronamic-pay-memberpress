<?php
/**
 * Rector
 *
 * @author    Pronamic <info@pronamic.eu>
 * @copyright 2005-2026 Pronamic
 * @license   GPL-3.0-or-later
 * @package   Pronamic\WordPress\Pay\Extensions\MemberPress
 */

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\Php80\Rector\Class_\ClassPropertyAssignToConstructorPromotionRector;
use Rector\Php83\Rector\ClassMethod\AddOverrideAttributeToOverriddenMethodsRector;

return RectorConfig::configure()
	->withPaths(
		[
			__DIR__ . '/gateways',
			__DIR__ . '/src',
			__DIR__ . '/tests',
			__DIR__ . '/views',
		]
	)
	->withPhpSets()
	->withSkip(
		[
			ClassPropertyAssignToConstructorPromotionRector::class,
			/**
			 * MemberPress is a third-party plugin, an `#[\Override]` attribute on
			 * its gateway methods would cause a fatal error when MemberPress
			 * removes or renames a parent method.
			 */
			AddOverrideAttributeToOverriddenMethodsRector::class => [
				__DIR__ . '/gateways',
				__DIR__ . '/src/Gateways/Gateway.php',
			],
		]
	)
	->withTypeCoverageLevel( 0 );
