# BlueskyCommunication

Photo publishing through the AT Protocol using CommunicationFoundation's
existing publisher contract. Intended for an operator's own Bluesky-hosted
service account (app password); not an interactive third-party client login.
The documented HTTPS entryway https://bsky.social routes requests to hosted
accounts. This adapter does not depend on XRM, Manager or KeyHarbor.

## Contract

- Platform `bluesky`, account tag `bluesky_publish`.
- Hosted handle without @ and separate dedicated app password. No main
  password, direct-message permission, OAuth2 callback or developer app.
  Other PDS hosts and custom handle domains are outside this first adapter.
- Each operation opens a session with com.atproto.server.createSession,
  verifies the requested handle and stable did:plc identity, performs its
  bounded work and requests com.atproto.server.deleteSession using the
  refresh JWT in finally. There is no persisted JWT, independent credentials
  store, refresh job or retry. Failed session cleanup cannot alter a
  confirmed publishing result; revoke the app password in Bluesky settings
  to withdraw access. This bounded approach is for manual publishing:
  createSession itself is rate-limited (30 per 5 min, 300 per day per
  account in the documented hosted limits); preview, submission and status
  may require separate sessions. A future high-volume job needs appropriate
  session lifecycle management at the existing credential owner, not a
  parallel token store or aggressive login retries.
- 1 to 4 images, JPEG/PNG/WebP, at most 2,000,000 bytes each (current
  app.bsky.embed.images lexicon). XRM's first source remains a single
  photo. Files are read without recompression or stripping metadata.
- Combined caption, title, links, mentions and hashtags at most 300
  grapheme clusters and 3000 UTF-8 bytes. Alt text up to 2000 code points
  (local boundary). Images include alt text and actual aspect ratio.
  Links and hashtags use byte-indexed rich-text facets; explicit mention
  handles must resolve to did:plc. Inline caption mentions are plain text
  unless supplied through the explicit mention field. No truncation.
  Explicit language and per-image title are not supported.
- Upload with com.atproto.repo.uploadBlob, then one validated
  com.atproto.repo.createRecord in app.bsky.feed.post. Verify response URI
  ownership and CID. Store complete AT URI, stable DID and bsky.app link
  in the existing ledger; IDs are not numeric.
- Read com.atproto.repo.getRecord and delete com.atproto.repo.deleteRecord;
  exact repo, collection and record key, verified owner and CID. Deletion
  supplies swapRecord to avoid a changed-record race. Unconfirmed mutations
  are never retried internally.
- All API requests use fixed HTTPS bsky.social, no redirects and bounded
  request/response sizes. No credentials in debug output, post results or
  serialized DTOs. The separate XRM extractor owns native field semantics.

## References

- https://atproto.com/guides/sdk-auth
- https://github.com/bluesky-social/bsky-docs/blob/main/docs/advanced-guides/posts.md
- https://github.com/bluesky-social/bsky-docs/blob/main/docs/advanced-guides/api-directory.mdx
- https://github.com/bluesky-social/bsky-docs/blob/main/docs/advanced-guides/rate-limits.md
- https://github.com/bluesky-social/atproto/tree/main/lexicons/com/atproto
- https://github.com/bluesky-social/atproto/tree/main/lexicons/app/bsky

## Tests

Use the existing project Composer autoload and CoreFoundation path
(BASE3_TEST_COMPOSER_AUTOLOAD, BASE3_TEST_COREFOUNDATION); for discovery
tests optionally set BASE3_TEST_CORE. Run PHPUnit with test/bootstrap.php.
Mock HTTP covers actual payloads, rich-text byte offsets, album order,
confirmed status/delete, changed identity, revoked password, session
cleanup, invalid media and ambiguous outcomes. No live token or test DB.

Appended hashtags are separated from preceding post text by one blank line.
The full composed text, including both newlines, is checked against the
platform limit. A hashtag-only post has no leading blank line.
