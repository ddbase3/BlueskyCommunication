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
use Base3\CommunicationFoundation\Api\ICommunicationPost;
use Base3\CommunicationFoundation\Api\ICommunicationPublishRequest;
use Base3\CommunicationFoundation\Api\ICommunicationPublishResult;
use Base3\CommunicationFoundation\Api\IPublishingCredentials;
use Base3\CommunicationFoundation\Base\AbstractCommunicationPublisher;
use Base3\CommunicationFoundation\Dto\PublishingCapabilities;
use Base3\CommunicationFoundation\Dto\PublishingTarget;
use Base3\CommunicationFoundation\Exception\CommunicationPublishException;
use Base3\CommunicationFoundation\Exception\CommunicationValidationException;
use Base3\CommunicationFoundation\Model\CommunicationPublishResult;

/** Native Bluesky photo posts on the existing publishing service and ledger. */
final class BlueskyPublisher extends AbstractCommunicationPublisher {
	private const COLLECTION = 'app.bsky.feed.post';
	private const MAX_IMAGES = 4;
	private const MAX_IMAGE_BYTES = 2000000;
	private const MAX_ALT = 2000;
	private const IMAGE_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

	public function __construct(private readonly BlueskyApiClient $api) {}
	public static function getName(): string { return 'blueskypublisher'; }
	public function getPlatform(): string { return 'bluesky'; }
	public function getAccountTag(): string { return 'bluesky_publish'; }

	public function getCapabilities(): PublishingCapabilities {
		return new PublishingCapabilities(['image'], 1, self::MAX_IMAGES, true, true, true,
			textLimits: ['title' => 3000, 'caption' => 3000, 'alt_text' => self::MAX_ALT],
			combinedWeightedTextLimit: BlueskyPostText::MAX_GRAPHEMES, mediaTitle: false, language: false);
	}

	public function validate(ICommunicationPost $post): void {
		parent::validate($post);
		(new BlueskyPostText())->compose($post);
		foreach ($post->getMedia() as $item) $this->image($item->getSource(), $item->getMimeType());
	}

	public function resolveTarget(IPublishingCredentials $credentials): PublishingTarget {
		return $this->api->withSession($this->credentials($credentials), static fn(BlueskySession $session) => $session->target);
	}

	public function publish(ICommunicationPublishRequest $request, IPublishingCredentials $credentials): ICommunicationPublishResult {
		$c = $this->credentials($credentials);
		$target = $request->getTarget();
		$this->assertTarget($target);
		$post = $request->getPost();
		$this->validate($post);
		$content = (new BlueskyPostText())->compose($post);
		try {
			return $this->api->withSession($c, function(BlueskySession $session) use ($target, $post, $content) {
				if ($session->target->externalId !== $target->externalId) return $this->rejected('publishing_bluesky_target_changed');
				$facets = $content['facets'];
				$resolved = [];
				foreach ($facets as &$facet) {
					$feature = &$facet['features'][0];
					if ($feature['$type'] === 'app.bsky.richtext.facet#mention') {
						$handle = $feature['handle'];
						if (!array_key_exists($handle, $resolved)) $resolved[$handle] = $this->api->resolveHandle($handle);
						if ($resolved[$handle] === null) return $this->rejected('publishing_bluesky_mention_unresolved');
						unset($feature['handle']);
						$feature['did'] = $resolved[$handle];
					}
					unset($feature);
				}
				unset($facet);

				$images = [];
				foreach ($post->getMedia() as $item) {
					$image = $this->image($item->getSource(), $item->getMimeType());
					$response = $this->api->request('POST', 'com.atproto.repo.uploadBlob', $session, [
						'headers' => ['Content-Type' => $image['mime']], 'body' => $image['bytes']
					]);
					$blob = $response->data()['blob'] ?? null;
					if (!$response->confirmed(200) || !$this->validBlob($blob, $image)) {
						// No record was created. Unattached uploads remain provider-managed.
						return $this->rejected('publishing_bluesky_media_upload_failed', null, $response->status);
					}
					$images[] = [
						'image' => ['$type' => 'blob', 'ref' => ['$link' => $blob['ref']['$link']], 'mimeType' => $blob['mimeType'], 'size' => $blob['size']],
						'alt' => $item->getAltText() ?? '',
						'aspectRatio' => ['width' => $image['width'], 'height' => $image['height']]
					];
				}

				$record = [
					'$type' => self::COLLECTION, 'text' => $content['text'], 'createdAt' => gmdate('Y-m-d\TH:i:s\Z'),
					'embed' => ['$type' => 'app.bsky.embed.images', 'images' => $images]
				];
				if ($facets !== []) $record['facets'] = $facets;
				// Exactly one createRecord. Never retry an uncertain publication internally.
				$response = $this->api->request('POST', 'com.atproto.repo.createRecord', $session, ['json' => [
					'repo' => $target->externalId, 'collection' => self::COLLECTION, 'validate' => true, 'record' => $record
				]]);
				$data = $response->data();
				$uri = $data['uri'] ?? null;
				if ($response->confirmed(200) && $this->recordKey($target, $uri) !== null && $this->validCid($data['cid'] ?? null)) {
					return new CommunicationPublishResult(ICommunicationPublishResult::SUCCEEDED, $uri, $this->postUrl($target, $uri), null, 200);
				}
				return $this->failure($response, 'publishing_bluesky_create');
			});
		} catch (CommunicationPublishException $e) { return $this->rejected($e->getMessage()); }
	}

	public function getPost(PublishingTarget $target, string $externalId, IPublishingCredentials $credentials): ICommunicationPublishResult {
		return $this->existing($target, $externalId, $credentials, false);
	}

	public function deletePost(PublishingTarget $target, string $externalId, IPublishingCredentials $credentials): ICommunicationPublishResult {
		return $this->existing($target, $externalId, $credentials, true);
	}

	private function existing(PublishingTarget $target, string $externalId, IPublishingCredentials $credentials, bool $delete): ICommunicationPublishResult {
		$this->assertTarget($target);
		$rkey = $this->recordKey($target, $externalId);
		if ($rkey === null) throw new CommunicationValidationException('publishing_bluesky_invalid_target');
		$c = $this->credentials($credentials);
		try {
			return $this->api->withSession($c, function(BlueskySession $session) use ($target, $externalId, $rkey, $delete) {
				if ($session->target->externalId !== $target->externalId) return $this->rejected('publishing_bluesky_target_changed', $externalId);
				$ref = ['repo' => $target->externalId, 'collection' => self::COLLECTION, 'rkey' => $rkey];
				$response = $this->api->request('GET', 'com.atproto.repo.getRecord', $session, ['query' => $ref]);
				$data = $response->data();
				$cid = $data['cid'] ?? null;
				if (!$response->confirmed(200) || ($data['uri'] ?? null) !== $externalId || !$this->validCid($cid)
					|| !is_array($data['value'] ?? null) || ($data['value']['$type'] ?? null) !== self::COLLECTION) {
					return $delete ? $this->rejected('publishing_bluesky_delete_precondition_failed', $externalId, $response->status)
						: $this->failure($response, 'publishing_bluesky_read', $externalId);
				}
				if (!$delete) return new CommunicationPublishResult(ICommunicationPublishResult::SUCCEEDED, $externalId, $this->postUrl($target, $externalId), null, 200);

				// The CID precondition prevents removal if the record was changed
				// between reading and deleting. No retry on InvalidSwap or ambiguity.
				$response = $this->api->request('POST', 'com.atproto.repo.deleteRecord', $session, ['json' => $ref + ['swapRecord' => $cid]]);
				$data = $response->data();
				if ($response->confirmed(200) && ($data === [] ||
					(is_array($data['commit'] ?? null) && $this->validCid($data['commit']['cid'] ?? null)
						&& $this->validTid($data['commit']['rev'] ?? null)))) {
					return new CommunicationPublishResult(ICommunicationPublishResult::SUCCEEDED, $externalId, null, null, 200);
				}
				return $this->failure($response, 'publishing_bluesky_delete', $externalId);
			});
		} catch (CommunicationPublishException $e) { return $this->rejected($e->getMessage(), $externalId); }
	}

	private function credentials(IPublishingCredentials $credentials): BlueskyCredentials {
		if (!$credentials instanceof BlueskyCredentials) throw new CommunicationValidationException('publishing_bluesky_invalid_credentials');
		return $credentials;
	}
	private function assertTarget(PublishingTarget $target): void {
		if ($target->platform !== 'bluesky' || !BlueskyCredentials::validDid($target->externalId) || !BlueskyCredentials::validHostedHandle($target->handle)) {
			throw new CommunicationValidationException('publishing_bluesky_invalid_target');
		}
	}
	private function validTid(mixed $value): bool {
		return is_string($value) && preg_match('/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/D', $value) === 1;
	}
	private function validCid(mixed $value): bool {
		return is_string($value) && preg_match('/^b[a-z2-7]{20,120}$/D', $value) === 1;
	}
	private function recordKey(PublishingTarget $target, mixed $uri): ?string {
		$prefix = 'at://' . $target->externalId . '/' . self::COLLECTION . '/';
		if (!is_string($uri) || !str_starts_with($uri, $prefix)) return null;
		$key = substr($uri, strlen($prefix));
		return $this->validTid($key) ? $key : null;
	}
	private function postUrl(PublishingTarget $target, string $uri): string {
		return 'https://bsky.app/profile/' . $target->externalId . '/post/' . $this->recordKey($target, $uri);
	}
	private function rejected(string $code, ?string $id = null, ?int $http = null): ICommunicationPublishResult {
		return new CommunicationPublishResult(ICommunicationPublishResult::REJECTED, $id, null, $code, $http);
	}
	private function failure(BlueskyApiResponse $response, string $operation, ?string $id = null): ICommunicationPublishResult {
		return new CommunicationPublishResult($response->rejected() ? ICommunicationPublishResult::REJECTED : ICommunicationPublishResult::UNKNOWN,
			$id, null, $operation . ($response->rejected() ? '_rejected' : '_unknown'), $response->status);
	}

	/** Read at most the provider's limit. No implicit resize, metadata stripping or source modification. */
	private function image(string $path, ?string $expectedMime): array {
		if (str_contains($path, '://') || str_contains($path, "\0") || !is_readable($path) || !is_file($path)) {
			throw new CommunicationValidationException('publishing_bluesky_media_invalid');
		}
		$bytes = @file_get_contents($path, false, null, 0, self::MAX_IMAGE_BYTES + 1);
		if ($bytes === false || $bytes === '') throw new CommunicationValidationException('publishing_bluesky_media_invalid');
		if (strlen($bytes) > self::MAX_IMAGE_BYTES) throw new CommunicationValidationException('publishing_bluesky_media_too_large');
		$image = @getimagesizefromstring($bytes);
		if ($image === false || $image[0] < 1 || $image[1] < 1 || !in_array($image['mime'], self::IMAGE_TYPES, true)
			|| ($expectedMime !== null && $expectedMime !== $image['mime'])) throw new CommunicationValidationException('publishing_bluesky_media_invalid');
		return ['bytes' => $bytes, 'mime' => $image['mime'], 'width' => $image[0], 'height' => $image[1]];
	}
	private function validBlob(mixed $blob, array $image): bool {
		return is_array($blob) && ($blob['$type'] ?? null) === 'blob' && is_array($blob['ref'] ?? null)
			&& $this->validCid($blob['ref']['$link'] ?? null) && ($blob['mimeType'] ?? null) === $image['mime']
			&& ($blob['size'] ?? null) === strlen($image['bytes']);
	}
}
