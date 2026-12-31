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

namespace Base3\BlueskyCommunication\Service;

use Base3\BlueskyCommunication\Dto\BlueskyApiResponse;
use Base3\BlueskyCommunication\Dto\BlueskyCredentials;
use Base3\BlueskyCommunication\Dto\BlueskySession;
use Base3\CommunicationFoundation\Dto\PublishingTarget;
use Base3\CommunicationFoundation\Exception\CommunicationPublishException;
use GuzzleHttp\ClientInterface;
use Throwable;

/**
 * Bluesky-hosted XRPC transport. The documented entryway bsky.social routes
 * hosted sessions/repository calls. No account-supplied host, redirects or retries.
 */
final class BlueskyApiClient {
	public function __construct(private readonly ClientInterface $http) {}

	/**
	 * Authenticate once for an operation, verify the returned handle and DID,
	 * use its access JWT only inside the callback, then request session deletion
	 * using the refresh JWT. No tokens or provider responses are persisted.
	 * @template T
	 * @param BlueskyCredentials $credentials Current authorized service account.
	 * @param callable(BlueskySession):T $work One bounded adapter operation.
	 * @return T Result of the callback; a failed remote session cleanup does not change it.
	 * @throws CommunicationPublishException On unconfirmed or wrong-account session.
	 */
	public function withSession(BlueskyCredentials $credentials, callable $work): mixed {
		$response = $this->send('POST', 'com.atproto.server.createSession', null, ['json' => [
			'identifier' => $credentials->handle, 'password' => $credentials->password()
		]]);
		$data = $response->data();
		$refresh = $data['refreshJwt'] ?? null;
		try {
			if (!$response->confirmed(200)) {
				throw new CommunicationPublishException('publishing_bluesky_session_' . ($response->status === null ? 'transport_failed' : 'http_' . $response->status));
			}
			if (!BlueskyCredentials::validToken($data['accessJwt'] ?? null)
				|| !BlueskyCredentials::validToken($refresh)
				|| !BlueskyCredentials::validDid($data['did'] ?? null)
				|| !is_string($data['handle'] ?? null)
				|| strcasecmp($credentials->handle, $data['handle']) !== 0
				|| (array_key_exists('active', $data) && $data['active'] !== true)) {
				throw new CommunicationPublishException('publishing_bluesky_identity_mismatch');
			}
			$target = new PublishingTarget('bluesky', $data['did'], $data['handle']);
			return $work(new BlueskySession($target, $data['accessJwt']));
		} finally {
			if ($response->confirmed(200) && BlueskyCredentials::validToken($refresh)) {
				// Closing this session is best-effort, not revocation of the app password.
				// Do not mask a confirmed publication if cleanup cannot be confirmed.
				$this->send('POST', 'com.atproto.server.deleteSession', $refresh);
			}
		}
	}

	public function request(string $method, string $nsid, BlueskySession $session, array $options = []): BlueskyApiResponse {
		return $this->send($method, $nsid, $session->token(), $options);
	}

	/** Resolve a mention via the trusted service, never a user-supplied host. */
	public function resolveHandle(string $handle): ?string {
		$response = $this->send('GET', 'com.atproto.identity.resolveHandle', null, ['query' => ['handle' => $handle]]);
		$did = $response->data()['did'] ?? null;
		return $response->confirmed(200) && BlueskyCredentials::validDid($did) ? $did : null;
	}

	private function send(string $method, string $nsid, #[\SensitiveParameter] ?string $token, #[\SensitiveParameter] array $options = []): BlueskyApiResponse {
		$status = null;
		try {
			$headers = ['Accept' => 'application/json'];
			if ($token !== null) $headers['Authorization'] = 'Bearer ' . $token;
			if (isset($options['headers']['Content-Type'])) $headers['Content-Type'] = $options['headers']['Content-Type'];
			$response = $this->http->request($method, BlueskyCredentials::ORIGIN . '/xrpc/' . $nsid, array_merge($options, [
				'headers' => $headers, 'http_errors' => false, 'allow_redirects' => false, 'verify' => true,
				'connect_timeout' => 10, 'timeout' => 40, 'debug' => false
			]));
			$status = $response->getStatusCode();
			$stream = $response->getBody();
			$body = '';
			while (!$stream->eof() && strlen($body) <= 2097152) {
				$chunk = $stream->read(min(65536, 2097153 - strlen($body)));
				if ($chunk === '') break;
				$body .= $chunk;
			}
			$payload = $stream->eof() && strlen($body) <= 2097152 && str_starts_with(ltrim($body), '{')
				? json_decode($body, true, 64, JSON_BIGINT_AS_STRING) : null;
			return new BlueskyApiResponse($status, is_array($payload) ? $payload : null);
		} catch (Throwable) {
			return new BlueskyApiResponse($status, null);
		}
	}
}
