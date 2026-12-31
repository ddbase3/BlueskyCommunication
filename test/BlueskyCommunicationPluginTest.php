<?php declare(strict_types=1);

/***********************************************************************
 * This file is part of BlueskyCommunication for BASE3 Framework.
 *
 * BlueskyCommunication publishes images through the Bluesky API.
 * It implements the shared publisher contract.
 * Credential persistence and publication history belong to their owners.
 *
 * Developed by Daniel Dahme
 * Licensed under GPL-3.0-or-later
 * https://www.gnu.org/licenses/gpl-3.0.en.html
 *
 * https://base3.de/v/blueskycommunication
 * https://github.com/ddbase3/BlueskyCommunication
 **********************************************************************/

namespace Base3\BlueskyCommunication\Test;

use Base3\BlueskyCommunication\BlueskyCommunicationPlugin;
use Base3\BlueskyCommunication\Dto\BlueskyCredentials;
use Base3\BlueskyCommunication\Service\BlueskyApiClient;
use Base3\CommunicationFoundation\Api\ICommunicationPublisher;
use Base3\Core\PluginClassMap;
use Base3\Core\ServiceLocator;
use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IModuleRegistry;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

final class BlueskyCommunicationPluginTest extends TestCase {
	#[RunInSeparateProcess]
	#[PreserveGlobalState(false)]
	public function testDiscoveredPublisherUsesRegisteredClient(): void {
		$core = getenv('BASE3_TEST_CORE') ?: dirname((string)getenv('BASE3_TEST_COREFOUNDATION')) . '/Core';
		require_once $core . '/src/ServiceLocator.php';
		require_once $core . '/src/PluginClassMap.php';
		$directory = sys_get_temp_dir() . '/base3-bluesky-classmap-' . bin2hex(random_bytes(8));
		mkdir($directory,0700);
		if (!defined('DIR_TMP')) define('DIR_TMP',$directory . DIRECTORY_SEPARATOR);
		try {
			$container = new ServiceLocator();
			$registry = $this->createStub(IModuleRegistry::class);
			$registry->method('getModuleNames')->willReturn(['BlueskyCommunication']);
			$registry->method('requireModulePath')->willReturn(dirname(__DIR__));
			$container->set(IModuleRegistry::class,$registry,IContainer::SHARED);
			$history = [];
			$http = new MockHandler([new Response(200,[],'{"did":"did:plc:abcdefghijklmnopqrstuvwx","handle":"example.bsky.social","accessJwt":"test.access.jwt","refreshJwt":"test.refresh.jwt"}'),new Response(200)]);
			$stack = HandlerStack::create($http);
			$stack->push(Middleware::history($history));
			$api = new BlueskyApiClient(new Client(['handler' => $stack]));
			$container->set(BlueskyApiClient::class,$api,IContainer::SHARED);
			(new BlueskyCommunicationPlugin($container))->init();
			$map = new PluginClassMap($container,['BlueskyCommunication']);
			$publishers = $map->getInstancesByInterface(ICommunicationPublisher::class);
			self::assertCount(1,$publishers);
			self::assertSame('bluesky_publish',$publishers[0]->getAccountTag());
			self::assertSame('bluesky',$publishers[0]->getPlatform());
			self::assertSame('did:plc:abcdefghijklmnopqrstuvwx',$publishers[0]->resolveTarget(new BlueskyCredentials('example.bsky.social','abcd-efgh-ijkl-mnop'))->externalId);
			self::assertCount(2,$history);
			self::assertSame('/xrpc/com.atproto.server.createSession',$history[0]['request']->getUri()->getPath());
			self::assertSame('Bearer test.refresh.jwt',$history[1]['request']->getHeaderLine('Authorization'));
			self::assertSame($api,$container->get(BlueskyApiClient::class));
		} finally {
			foreach (glob($directory . '/*') ?: [] as $file) unlink($file);
			rmdir($directory);
		}
	}
}
