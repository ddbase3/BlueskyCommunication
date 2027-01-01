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

namespace Base3\BlueskyCommunication\Test\Service;

use Base3\BlueskyCommunication\Dto\BlueskyCredentials;
use Base3\BlueskyCommunication\Service\BlueskyApiClient;
use Base3\BlueskyCommunication\Service\BlueskyPublisher;
use Base3\CommunicationFoundation\Api\ICommunicationPublishResult;
use Base3\CommunicationFoundation\Dto\CommunicationLink;
use Base3\CommunicationFoundation\Dto\CommunicationMention;
use Base3\CommunicationFoundation\Dto\PublishingTarget;
use Base3\CommunicationFoundation\Exception\CommunicationPublishException;
use Base3\CommunicationFoundation\Exception\CommunicationValidationException;
use Base3\CommunicationFoundation\Model\CommunicationPost;
use Base3\CommunicationFoundation\Model\CommunicationPostMedia;
use Base3\CommunicationFoundation\Model\CommunicationPublishRequest;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;

final class BlueskyPublisherTest extends TestCase {
	private const DID = 'did:plc:abcdefghijklmnopqrstuvwx';
	private const OTHER = 'did:plc:zyxwvutsrqponmlkjihgfedc';
	private const HANDLE = 'example.bsky.social';
	private const KEY = '3k43tv4rft22g';
	private const URI = 'at://' . self::DID . '/app.bsky.feed.post/' . self::KEY;
	private const BLOB = 'bafkreibabalobzn6cd366ukcsjycp4yymjymgfxcv6xczmlgpemzkz3cfa';
	private const CID = 'bafyreig2fjxi3rptqdgylg7e5hmjl6mcke7rn2bqzlqq3i4zu6rq52q';
	private const PASS = 'abcd-efgh-ijkl-mnop';
	private MockHandler $mock;
	private array $history = [];
	private BlueskyPublisher $publisher;
	private BlueskyCredentials $credentials;
	private PublishingTarget $target;
	private string $file;

	protected function setUp(): void {
		$this->mock = new MockHandler();
		$stack = HandlerStack::create($this->mock);
		$stack->push(Middleware::history($this->history));
		$this->publisher = new BlueskyPublisher(new BlueskyApiClient(new Client(['handler' => $stack])));
		$this->credentials = new BlueskyCredentials(self::HANDLE, self::PASS);
		$this->target = new PublishingTarget('bluesky', self::DID, self::HANDLE);
		$this->file = tempnam(sys_get_temp_dir(), 'base3-bsky-test-');
		file_put_contents($this->file, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRfoAAAAASUVORK5CYII='));
	}
	protected function tearDown(): void { unlink($this->file); }

	private function json(int $code, array $data): Response {
		return new Response($code, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
	}
	private function session(string $did = self::DID, string $handle = self::HANDLE, bool $active = true): Response {
		return $this->json(200, ['did' => $did, 'handle' => $handle, 'accessJwt' => 'test.access.jwt', 'refreshJwt' => 'test.refresh.jwt', 'active' => $active]);
	}
	private function closed(): Response { return new Response(200); }
	private function blob(?int $size = null): Response {
		return $this->json(200, ['blob' => ['$type' => 'blob', 'ref' => ['$link' => self::BLOB],
			'mimeType' => 'image/png', 'size' => $size ?? strlen(file_get_contents($this->file))]]);
	}
	private function record(string $uri = self::URI): Response {
		return $this->json(200, ['uri' => $uri, 'cid' => self::CID, 'value' => ['$type' => 'app.bsky.feed.post', 'text' => 'Example']]);
	}
	private function request(string $caption = '🩰 Example', array $tags = ['balletphotography','ballerina','ballet'], array $mentions = [], array $links = [], ?string $alt = 'Photo description'): CommunicationPublishRequest {
		return new CommunicationPublishRequest(new CommunicationPost(null, $caption, null, $tags,
			[new CommunicationPostMedia($this->file, 'image', 'image/png', null, $alt)], null, [], $mentions, $links), $this->target);
	}
	private function methods(): array {
		return array_map(static fn($v) => basename($v['request']->getUri()->getPath()), $this->history);
	}
	private function body(int $i): array { return json_decode((string) $this->history[$i]['request']->getBody(), true); }

	public function testPublishReadDeleteAndUtf8FacetOffsets(): void {
		$this->mock->append($this->session(), $this->json(200, ['did' => self::OTHER]), $this->blob(),
			$this->json(200, ['uri' => self::URI, 'cid' => self::CID]), $this->closed(),
			$this->session(), $this->record(), $this->closed(),
			$this->session(), $this->record(), $this->json(200, ['commit' => ['cid' => self::CID, 'rev' => self::KEY]]), $this->closed());
		$result = $this->publisher->publish($this->request('🩰 Élena #dance', ['ballet','Ballet'],
			[new CommunicationMention('other.bsky.social', '@other.bsky.social')],
			[new CommunicationLink('https://example.com/photo', 'Photo')]), $this->credentials);
		self::assertSame(ICommunicationPublishResult::SUCCEEDED, $result->getStatus());
		self::assertSame(self::URI, $result->getExternalId());
		self::assertSame('https://bsky.app/profile/' . self::DID . '/post/' . self::KEY, $result->getExternalUrl());
		self::assertSame(['identifier' => self::HANDLE, 'password' => self::PASS], $this->body(0));
		self::assertSame('image/png', $this->history[2]['request']->getHeaderLine('Content-Type'));
		self::assertSame(file_get_contents($this->file), (string)$this->history[2]['request']->getBody());
		$payload = $this->body(3);
		self::assertSame(self::DID, $payload['repo']);
		self::assertSame('app.bsky.feed.post', $payload['collection']);
		self::assertTrue($payload['validate']);
		$r = $payload['record'];
		self::assertSame("🩰 Élena #dance\n@other.bsky.social\nPhoto https://example.com/photo\n\n#ballet", $r['text']);
		self::assertSame('Photo description', $r['embed']['images'][0]['alt']);
		self::assertSame(['width'=>1,'height'=>1], $r['embed']['images'][0]['aspectRatio']);
		self::assertSame(self::BLOB, $r['embed']['images'][0]['image']['ref']['$link']);
		$expected = ['#dance','@other.bsky.social','https://example.com/photo','#ballet'];
		foreach ($r['facets'] as $i => $f) {
			self::assertSame($expected[$i], substr($r['text'], $f['index']['byteStart'], $f['index']['byteEnd']-$f['index']['byteStart']));
		}
		self::assertSame(self::OTHER, $r['facets'][1]['features'][0]['did']);
		self::assertArrayNotHasKey('handle', $r['facets'][1]['features'][0]);
		self::assertSame(ICommunicationPublishResult::SUCCEEDED, $this->publisher->getPost($this->target,self::URI,$this->credentials)->getStatus());
		self::assertSame(ICommunicationPublishResult::SUCCEEDED, $this->publisher->deletePost($this->target,self::URI,$this->credentials)->getStatus());
		self::assertSame(['com.atproto.server.createSession','com.atproto.identity.resolveHandle','com.atproto.repo.uploadBlob','com.atproto.repo.createRecord','com.atproto.server.deleteSession',
			'com.atproto.server.createSession','com.atproto.repo.getRecord','com.atproto.server.deleteSession',
			'com.atproto.server.createSession','com.atproto.repo.getRecord','com.atproto.repo.deleteRecord','com.atproto.server.deleteSession'], $this->methods());
		self::assertSame(['repo'=>self::DID,'collection'=>'app.bsky.feed.post','rkey'=>self::KEY,'swapRecord'=>self::CID],$this->body(10));
		foreach ($this->history as $h) {
			$req = $h['request'];
			self::assertSame('https', $req->getUri()->getScheme());
			self::assertSame('bsky.social', $req->getUri()->getHost());
			self::assertFalse($h['options']['allow_redirects']);
			self::assertTrue($h['options']['verify']);
			$path = basename($req->getUri()->getPath());
			$auth = in_array($path,['com.atproto.server.createSession','com.atproto.identity.resolveHandle'],true) ? '' :
				($path === 'com.atproto.server.deleteSession' ? 'Bearer test.refresh.jwt' : 'Bearer test.access.jwt');
			self::assertSame($auth,$req->getHeaderLine('Authorization'));
		}
	}

	public function testWrongAccountAndInactiveSessionCannotUpload(): void {
		$this->mock->append($this->session(self::OTHER),$this->closed(),$this->session(self::DID,'wrong.bsky.social'),$this->closed(),$this->session(self::DID,self::HANDLE,false),$this->closed());
		for ($i=0;$i<3;$i++) self::assertSame('rejected',$this->publisher->publish($this->request(),$this->credentials)->getStatus());
		self::assertSame(array_merge(...array_fill(0,3,['com.atproto.server.createSession','com.atproto.server.deleteSession'])),$this->methods());
	}

	public function testRevokedPasswordIsRejectedBeforeUpload(): void {
		$this->mock->append($this->json(401,['error'=>'AuthenticationRequired','message'=>self::PASS]));
		$r = $this->publisher->publish($this->request(),$this->credentials);
		self::assertSame('rejected',$r->getStatus());
		self::assertSame('publishing_bluesky_session_http_401',$r->getDiagnosticCode());
		self::assertCount(1,$this->history);
	}

	public function testUnknownCreateIsNotRetriedAndSessionCloseFailureDoesNotMaskConfirmation(): void {
		$this->mock->append($this->session(),$this->blob(),new Response(503),$this->closed(),
			$this->session(),$this->blob(),$this->json(200,['uri'=>self::URI,'cid'=>self::CID]),new Response(503));
		self::assertSame('unknown',$this->publisher->publish($this->request(),$this->credentials)->getStatus());
		self::assertSame('succeeded',$this->publisher->publish($this->request(),$this->credentials)->getStatus());
		self::assertCount(8,$this->history);
		self::assertSame(2,count(array_filter($this->methods(),static fn($m)=>$m==='com.atproto.repo.createRecord')));
	}

	public function testWrongRecordOwnerAndInvalidBlobAreNeverAccepted(): void {
		$wrongUri = str_replace(self::DID,self::OTHER,self::URI);
		$this->mock->append($this->session(),$this->blob(999),$this->closed(),
			$this->session(),$this->blob(),$this->json(200,['uri'=>$wrongUri,'cid'=>self::CID]),$this->closed(),
			$this->session(),$this->record($wrongUri),$this->closed());
		self::assertSame('rejected',$this->publisher->publish($this->request(),$this->credentials)->getStatus());
		self::assertSame('unknown',$this->publisher->publish($this->request(),$this->credentials)->getStatus());
		self::assertSame('rejected',$this->publisher->deletePost($this->target,self::URI,$this->credentials)->getStatus());
		self::assertNotContains('com.atproto.repo.deleteRecord',$this->methods());
	}

	public function testForeignUriIsRejectedLocally(): void {
		$this->expectException(CommunicationValidationException::class);
		try { $this->publisher->deletePost($this->target,str_replace(self::DID,self::OTHER,self::URI),$this->credentials); }
		finally { self::assertCount(0,$this->history); }
	}

	public function testDeleteInvalidSwapRejectedAndUnknownNotRetried(): void {
		$this->mock->append($this->session(),$this->record(),$this->json(400,['error'=>'InvalidSwap']),$this->closed(),
			$this->session(),$this->record(),new Response(500),$this->closed());
		self::assertSame('rejected',$this->publisher->deletePost($this->target,self::URI,$this->credentials)->getStatus());
		self::assertSame('unknown',$this->publisher->deletePost($this->target,self::URI,$this->credentials)->getStatus());
		self::assertCount(8,$this->history);
	}
	public function testEmptyObjectDeleteResponseAllowedByLexicon(): void {
		$this->mock->append($this->session(),$this->record(),new Response(200,[],'{}'),$this->closed());
		self::assertSame('succeeded',$this->publisher->deletePost($this->target,self::URI,$this->credentials)->getStatus());
	}
	public function testUnresolvedMentionStopsBeforeUpload(): void {
		$this->mock->append($this->session(),new Response(400),$this->closed());
		self::assertSame('rejected',$this->publisher->publish($this->request('Caption',[],[new CommunicationMention('other.bsky.social','Other')]),$this->credentials)->getStatus());
		self::assertSame(['com.atproto.server.createSession','com.atproto.identity.resolveHandle','com.atproto.server.deleteSession'],$this->methods());
	}
	public function testTextGraphemeAndByteLimitsBeforeMutation(): void {
		$this->publisher->validate($this->request(str_repeat("e\u{0301}",300),[])->getPost());
		try {
			$this->publisher->validate($this->request(str_repeat("e\u{0301}",301),[])->getPost());
			self::fail('Overlong text accepted');
		} catch (CommunicationValidationException $e) { self::assertSame('publishing_bluesky_text_invalid',$e->getMessage()); }
		$this->expectExceptionMessage('publishing_bluesky_text_invalid');
		try { $this->publisher->validate($this->request(str_repeat("e".str_repeat("\u{0301}",10),150),[])->getPost()); }
		finally { self::assertCount(0,$this->history); }
	}
	public function testOversizeImageRejectedWithoutRemoteCalls(): void {
		file_put_contents($this->file,str_repeat('x',2000001));
		$this->expectExceptionMessage('publishing_bluesky_media_too_large');
		try { $this->publisher->publish($this->request(),$this->credentials); }
		finally { self::assertCount(0,$this->history); }
	}
	public function testFourImagesKeepOrder(): void {
		$post = new CommunicationPost(null,'Album',null,[],array_map(fn($i) => new CommunicationPostMedia($this->file,'image','image/png',null,'Image '.$i),range(1,4)));
		$this->mock->append($this->session(),$this->blob(),$this->blob(),$this->blob(),$this->blob(),$this->json(200,['uri'=>self::URI,'cid'=>self::CID]),$this->closed());
		self::assertSame('succeeded',$this->publisher->publish(new CommunicationPublishRequest($post,$this->target),$this->credentials)->getStatus());
		self::assertSame(['Image 1','Image 2','Image 3','Image 4'],array_column($this->body(5)['record']['embed']['images'],'alt'));
	}
	public function testAppPasswordNeverSerializes(): void {
		ob_start();
		var_dump($this->credentials);
		$debug = ob_get_clean();
		self::assertStringNotContainsString(self::PASS,$debug);
		self::assertStringNotContainsString(self::PASS,json_encode($this->credentials));
		$this->expectException(\LogicException::class);
		serialize($this->credentials);
	}
	public function testForeignHostCannotBeConfigured(): void {
		$this->expectExceptionMessage('publishing_bluesky_invalid_credentials');
		new BlueskyCredentials('example.evil.test',self::PASS);
	}
}
