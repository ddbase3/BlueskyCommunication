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

use Base3\CommunicationFoundation\Api\IPublishingCredentials;
use RuntimeException;

/** Server-only service-account credentials; neither the password nor session tokens are serialized. */
final class BlueskyCredentials implements IPublishingCredentials {
	public const ORIGIN = 'https://bsky.social';

	public function __construct(
		public readonly string $handle,
		#[\SensitiveParameter] private readonly string $appPassword
	) {
		// This adapter is for Bluesky-hosted .bsky.social handles, not arbitrary PDS URLs.
		if (!self::validHostedHandle($handle) || !preg_match('/^[a-z0-9]{4}(?:-[a-z0-9]{4}){3}$/Di', $appPassword)) {
			throw new RuntimeException('publishing_bluesky_invalid_credentials');
		}
	}

	public static function validHostedHandle(string $handle): bool {
		return self::validHandle($handle) && str_ends_with(strtolower($handle), '.bsky.social');
	}
	public static function validHandle(string $handle): bool {
		return strlen($handle) <= 253 && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/Di', $handle) === 1;
	}
	public static function validDid(mixed $did): bool {
		return is_string($did) && preg_match('/^did:plc:[a-z2-7]{24}$/D', $did) === 1;
	}
	public static function validToken(mixed $token): bool {
		return is_string($token) && strlen($token) <= 16384 && preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $token) === 1;
	}
	public function getPlatform(): string { return 'bluesky'; }
	public function password(): string { return $this->appPassword; }
	public function __debugInfo(): array { return ['platform' => 'bluesky', 'handle' => $this->handle]; }
	public function __serialize(): array { throw new \LogicException('Credentials are not serializable.'); }
	public function __unserialize(array $data): void { throw new \LogicException('Credentials are not serializable.'); }
}
