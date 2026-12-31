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

namespace Base3\BlueskyCommunication;

use Base3\CoreFoundation\Api\IContainer;
use Base3\CoreFoundation\Api\IPlugin;
use Base3\BlueskyCommunication\Service\BlueskyApiClient;
use Base3\BlueskyCommunication\Service\BlueskyPublisher;
use GuzzleHttp\Client;

final class BlueskyCommunicationPlugin implements IPlugin {
	public function __construct(private readonly IContainer $container) {}
	public static function getName(): string {
		return 'blueskycommunicationplugin';
	}
	public function init() {
		$this->container
			->set(self::getName(), $this, IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(BlueskyApiClient::class, fn() => new BlueskyApiClient(new Client()), IContainer::SHARED | IContainer::NOOVERWRITE)
			->set(BlueskyPublisher::class, fn($c) => new BlueskyPublisher($c->get(BlueskyApiClient::class)), IContainer::SHARED | IContainer::NOOVERWRITE);
	}
}
