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

/** Transport result; callers must verify HTTP status and operation-specific data. */
final class BlueskyApiResponse {
	public function __construct(public readonly ?int $status, private readonly ?array $payload) {}
	public function data(): array {
		return $this->payload ?? [];
	}
	public function confirmed(int $status): bool {
		return $this->status === $status && $this->payload !== null
			&& !array_key_exists('error', $this->payload) && !array_key_exists('errors', $this->payload);
	}
	public function rejected(): bool {
		// In particular, a duplicate idempotency key (409) or 5xx is not proof of no mutation.
		return in_array($this->status, [400, 401, 403, 404, 405, 413, 415, 422, 429, 451], true);
	}
	public function __debugInfo(): array {
		return ['status' => $this->status];
	}
	public function __serialize(): array {
		throw new \LogicException('API responses are not serializable.');
	}
	public function __unserialize(array $data): void {
		throw new \LogicException('API responses are not serializable.');
	}
}
