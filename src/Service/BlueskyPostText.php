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

use Base3\BlueskyCommunication\Dto\BlueskyCredentials;
use Base3\CommunicationFoundation\Api\ICommunicationPost;
use Base3\CommunicationFoundation\Exception\CommunicationValidationException;

/** Compose one UTF-8 text with AT Protocol byte-indexed rich-text facets. */
final class BlueskyPostText {
	public const MAX_GRAPHEMES = 300;
	public const MAX_BYTES = 3000;

	/**
	 * @return array{text:string,facets:array} Facets for links, hashtags and explicit mentions.
	 * Explicit mention handles are kept separately until the remote identity is verified.
	 */
	public function compose(ICommunicationPost $post): array {
		$text = '';
		$explicit = [];
		$line = static function(string $value) use (&$text): void {
			if ($value !== '') $text .= ($text === '' ? '' : "\n") . $value;
		};
		foreach ([$post->getTitle(), $post->getCaption()] as $value) if ($value !== null) $line($value);
		foreach ($post->getMentions() as $mention) {
			$handle = ltrim($mention->accountIdentifier, '@');
			if (!BlueskyCredentials::validHandle($handle)) throw new CommunicationValidationException('publishing_bluesky_invalid_mention');
			$label = $mention->label === '@' . $handle ? '' : $mention->label . ' ';
			$line($label . '@' . $handle);
			$end = strlen($text);
			$explicit[] = $this->facet($end - strlen($handle) - 1, $end, ['$type' => 'app.bsky.richtext.facet#mention', 'handle' => $handle]);
		}
		if ($post->getLink() !== null) {
			if (!$this->validUrl($post->getLink())) throw new CommunicationValidationException('publishing_bluesky_invalid_link');
			$line($post->getLink());
			$end = strlen($text);
			$explicit[] = $this->facet($end - strlen($post->getLink()), $end, ['$type' => 'app.bsky.richtext.facet#link', 'uri' => $post->getLink()]);
		}
		foreach ($post->getLinks() as $link) {
			if (!$this->validUrl($link->url)) throw new CommunicationValidationException('publishing_bluesky_invalid_link');
			$line($link->label . ' ' . $link->url);
			$end = strlen($text);
			$explicit[] = $this->facet($end - strlen($link->url), $end, ['$type' => 'app.bsky.richtext.facet#link', 'uri' => $link->url]);
		}
		$tags = [];
		foreach ($post->getTags() as $tag) {
			$tag = ltrim(trim($tag), '#');
			if (!$this->validTag($tag)) throw new CommunicationValidationException('publishing_bluesky_invalid_hashtag');
			$tags[mb_strtolower($tag, 'UTF-8')] ??= '#' . $tag;
		}
		if ($tags !== []) {
			$text = rtrim($text, "\r\n");
			$text .= ($text === '' ? '' : "\n\n") . implode(' ', $tags);
		}
		if (!mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $text)
			|| strlen($text) > self::MAX_BYTES || preg_match_all('/\X/u', $text) > self::MAX_GRAPHEMES) {
			throw new CommunicationValidationException('publishing_bluesky_text_invalid');
		}
		// Inline HTTP(S) links and hashtags are also clickable. Explicit facets
		// take priority. Offsets from PREG_OFFSET_CAPTURE are UTF-8 byte offsets.
		$facets = $explicit;
		preg_match_all('~https?://[^\s<>"\x00-\x20]+~iu', $text, $matches, PREG_OFFSET_CAPTURE);
		foreach ($matches[0] as [$value, $start]) {
			$value = rtrim($value, '.,;:!?)]}');
			if ($this->validUrl($value)) $this->append($facets, $this->facet($start, $start + strlen($value), ['$type' => 'app.bsky.richtext.facet#link', 'uri' => $value]));
		}
		preg_match_all('/(?<![\p{L}\p{M}\p{N}_#])#([\p{L}\p{M}\p{N}_]+)/u', $text, $matches, PREG_OFFSET_CAPTURE);
		foreach ($matches[0] as $i => [$value, $start]) {
			$tag = $matches[1][$i][0];
			if ($this->validTag($tag)) $this->append($facets, $this->facet($start, $start + strlen($value), ['$type' => 'app.bsky.richtext.facet#tag', 'tag' => $tag]));
		}
		usort($facets, static fn(array $a, array $b) => $a['index']['byteStart'] <=> $b['index']['byteStart']);
		return ['text' => $text, 'facets' => $facets];
	}

	private function facet(int $start, int $end, array $feature): array {
		return ['index' => ['byteStart' => $start, 'byteEnd' => $end], 'features' => [$feature]];
	}

	private function append(array &$facets, array $candidate): void {
		foreach ($facets as $facet) {
			if ($candidate['index']['byteStart'] < $facet['index']['byteEnd'] && $facet['index']['byteStart'] < $candidate['index']['byteEnd']) return;
		}
		$facets[] = $candidate;
	}
	private function validTag(string $tag): bool {
		return strlen($tag) <= 640 && preg_match('/^[\p{L}\p{M}\p{N}_]+$/uD', $tag) === 1 && preg_match_all('/\X/u', $tag) <= 64;
	}
	private function validUrl(string $url): bool {
		return filter_var($url, FILTER_VALIDATE_URL) !== false && in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http','https'], true)
			&& parse_url($url, PHP_URL_USER) === null && strlen($url) <= 3000;
	}
}
