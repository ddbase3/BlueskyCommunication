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

namespace Base3\BlueskyCommunication\Dto;

use Base3\CommunicationFoundation\Dto\PublishingTarget;

/** Current verified service-account session, in memory only. */
final class BlueskySession {
	public function __construct(
		public readonly PublishingTarget $target,
		#[\SensitiveParameter] private readonly string $accessToken
	) {}
	public function token(): string { return $this->accessToken; }
	public function __debugInfo(): array { return ['target' => $this->target]; }
	public function __serialize(): array { throw new \LogicException('Sessions are not serializable.'); }
	public function __unserialize(array $data): void { throw new \LogicException('Sessions are not serializable.'); }
}
