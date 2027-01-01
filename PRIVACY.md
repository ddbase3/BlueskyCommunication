# Privacy

BlueskyCommunication transmits the selected account handle and dedicated
app password to the documented fixed HTTPS bsky.social entryway. Access
and refresh JWTs stay in memory during the operation; the adapter attempts
to delete the session afterwards. It does not persist tokens, app
passwords, full provider responses or images. Failed session deletion
may leave a remote session until expiry or revocation; remove the app
password in Bluesky settings to withdraw authorization. The native
account owner determines at-rest security of the app password, which is
currently plaintext in the XRM account schema. Protect account access,
DB backups, application logging and PHP exception configuration.

The selected image bytes (including embedded metadata), title, caption,
image descriptions, hashtags, explicit links, mentions and public identity
references are transmitted to Bluesky. No internal XRM IDs or source access
rules are sent. Mention handles are resolved through the same provider.
Images that were uploaded but not attached to a record are subject to
provider storage and retention. Published content may be public, indexed,
replicated or redistributed by other AT Protocol participants. Operator
review of publication permissions, embedded metadata, retention and any
international transfers remains necessary. The caller owns consent and
authorization; the post ledger is owned by PublishingRuntime.

Confirmed deletion removes the targeted repository record via the provider
API, not necessarily third-party copies. The operator must coordinate
remote withdrawal, ledger erasure, backup retention and app-password
revocation. No promise of legal compliance or complete remote erasure.

The caption/hashtag paragraph separator changes text formatting only; it
adds no fields, persistence, recipients or external data processing.
