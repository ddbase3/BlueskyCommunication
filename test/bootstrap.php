<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BlueskyCommunication for BASE3 Framework.
 *
 * BlueskyCommunication publishes images through the Bluesky API.
 * It implements shared publishing and outbound authorization contracts.
 * Credential persistence and publication history belong to their owners.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de/v/blueskycommunication
 * https://github.com/ddbase3/BlueskyCommunication
 **********************************************************************/

$vendor = getenv('BASE3_TEST_COMPOSER_AUTOLOAD');
if ($vendor === false || !is_file($vendor)) {
	throw new RuntimeException('BASE3_TEST_COMPOSER_AUTOLOAD must name vendor/autoload.php.');
}
require_once $vendor;
require_once dirname(__DIR__, 2) . '/CommunicationFoundation/test/bootstrap.php';

spl_autoload_register(static function (string $class): void {
	$prefix = 'Base3\\BlueskyCommunication\\';
	if (str_starts_with($class, $prefix)) {
		$file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
		if (is_file($file)) {
			require $file;
		}
	}
}, true, true);
