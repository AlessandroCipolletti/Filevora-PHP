# Access control

Filevora has no users or roles. The host's `authenticate` callback returns `{id, tenantId}`. Every asset read is limited to that tenant.

Visibility is `private` or `public`. Default is `private`. Public upload or `setVisibility('public')` throws `FORBIDDEN` unless `defaults.allowPublicFiles` or `FILES_ALLOW_PUBLIC_FILES=true`.

## Tokens

Delivery token: `base64url(json) + "." + base64url(HMAC-SHA256 of that base64url text)`. JSON keys in order: `f` (asset id), `n` (version), `exp` (unix seconds), `s` (`url_salt`), optional `d` (download name), optional `ip`.

`Tokens::sign` and `Tokens::verify` are the primitives. `verify` tries every secret with `hash_equals`. Non-production with no configured secret uses `filevora-test-signing-secret`. Production with no secret fails at sign time with `DELIVERY_MALFORMED`.

TTL is 30–86400 seconds. Default 900.

`GET /content/:token` is unauthenticated. Salt mismatch is `DELIVERY_REVOKED`. Expiry is `DELIVERY_EXPIRED`. Bad HMAC is `DELIVERY_BAD_SIGNATURE`. IP mismatch is `DELIVERY_IP_DENIED`. Missing object is `DELIVERY_NOT_FOUND`. All of those are HTTP 403.

`POST /files/:id/revoke-urls` rotates `url_salt`. Previously issued `/content` URLs fail.

`GET /public/:assetId/:version` does not check a token. It returns `DELIVERY_PRIVATE` unless `visibility` is `public`. Version `_original` or `original` is the original object. Any other segment must match a ready variant name.

S3 originals in `getDeliveryUrls` are presigned S3 URLs. Variants still use `/content` tokens. Filesystem originals use `/content`.

`signUrl` options: `version` (`_original` maps to token name `original`), `expiresIn`, `baseUrl`, `download`, `ip`.

Signed responses are `attachment` and `Cache-Control: private, no-store`. Public responses are `inline` and `max-age=60`.
