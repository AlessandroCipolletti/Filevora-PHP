# Integrate Filevora into another app

Read this when you are adding Filevora to a project you are building. Do not invent a second upload, encode, or signed-URL stack beside it.

Filevora is a library. The host authenticates. Filevora stores bytes, encodes versions, and signs download URLs. It does not create accounts, bill, or render UI. `provider: "managed"` and `provider: "hybrid"` throw `FEATURE_NOT_AVAILABLE`.

Confirm a feature in [capabilities.json](capabilities.json) before you tell a user it works. `tested` means a PHPUnit test with `#[Group('cap:<name>')]` asserts it. `php bin/filevora capabilities --json` and `php bin/filevora doctor --json` return the manifest and the host checks. `php bin/filevora mcp` exposes `manifest_lookup`, `validate_config`, `doctor`, `list_files`, and `semantic_search_assets` on stdio.

## Wire the host

```php
use function Filevora\createFiles;
use function Filevora\Http\createFilesHandler;

$files = createFiles([
    'metadata' => ['url' => getenv('FILEVORA_DATABASE_URL') ?: 'sqlite://./.files/filevora.sqlite'],
    'queue' => ['redisUrl' => getenv('REDIS_URL') ?: 'redis://127.0.0.1:6379'],
    'storage' => [
        'driver' => 's3',
        'root' => './.files/objects',
        's3' => [
            'bucket' => getenv('FILES_S3_BUCKET') ?: 'filevora',
            'region' => 'us-east-1',
            'endpoint' => getenv('FILES_S3_ENDPOINT') ?: 'http://127.0.0.1:9000',
            'forcePathStyle' => true,
        ],
    ],
    'defaults' => ['preset' => 'media-library'],
]);

$handler = createFilesHandler([
    'files' => $files,
    'authenticate' => static function ($request) {
        $user = yourAuth($request);
        if ($user === null) {
            return null;
        }

        return ['id' => $user->id, 'tenantId' => $user->workspaceId];
    },
    'authorize' => static fn () => true,
    'policy' => static fn () => [],
]);
```

`tenantId` is the workspace or organization. `id` is the signed-in user. Ignore `ownerId` and `tenantId` in a request body. Filevora does not store membership or roles. Your app decides who may act for a tenant before it calls a method.

In-process calls use the same rules. Pass `['principal' => ['id' => $id, 'tenantId' => $tenantId]]` as the last argument. Failures throw `Filevora\Errors\FileSdkError`. Read `$error->code`. Do not show `$error->message` as the only contract. The catalog lists the cause and the fix for each code.

Run `php bin/filevora migrate` after you set `FILEVORA_DATABASE_URL`. It creates `filevora_assets`, `filevora_asset_versions`, `filevora_asset_tags`, `filevora_asset_favorites`, and `filevora_asset_embeddings`. Encode jobs need a worker: `REDIS_URL=redis://127.0.0.1:6379 php bin/filevora worker`. Several workers can share that Redis URL.

Missing database, Redis, or bucket throws `INVALID_CONFIG`. Do not retry that error unchanged. Set the three services and migrate.

Tags, favorites, Gemini descriptions, and semantic search use the host database. Descriptions and semantic search also need `FILEVORA_GEMINI_API_KEY`. A missing key throws `DESCRIPTION_NOT_CONFIGURED`.

## Choose a preset

`FILES_DEFAULT_PRESET` defaults to `web-optimized`. Versions are `thumbnail`, `optimized`, and `hd`.

Set `defaults.preset` or `FILES_DEFAULT_PRESET` to `media-library` when the product needs the standard media ladder. Pass `preset` `media-library` on one upload when only that file should use it.

`media-library` version names:

| Kind | Versions |
| --- | --- |
| Image | `HD` PNG (long edge 5000), `STD` WebP (2500), `SD` WebP (640) |
| Video | `HD` / `STD` / `SD` MP4, `HD_thumb` / `STD_thumb` / `SD_thumb` WebP, `AUDIO` M4A when the file has audio |
| Video with alpha | also `HD_T` / `STD_T` / `SD_T` WebM and `HD_thumb_png` / `STD_thumb_png` / `SD_thumb_png` |
| Audio | `HD` MP3 320 kbps, `SD` MP3 128 kbps |

Request those names in `signUrl`, `signProxyUrl`, and `mintDownloadTicket`. An unknown name is `DELIVERY_NOT_FOUND`. HEIC and HEIF are converted to PNG before the image ladder. If Imagick cannot decode them the job fails with `PROCESSOR_UNAVAILABLE`. A video container with no picture (microphone WebM) is encoded as audio. Pass `createFromUrl` one progressive http(s) file. Do not pass a YouTube watch page, an HLS playlist, or DASH. Resolve those to a file URL in the host first. The importer downloads the bytes and sniffs them. It does not extract a stream.

## Product fields

`attrs` are string keys on the asset. At most 64 keys, each value at most 4000 characters, 32 KB together. Keys must match `^[A-Za-z0-9_.:-]{1,64}$`. A key starting with `filevora` is rejected. Read them on the record `attrs`. Internal keys never appear there.

| Action | Method | HTTP |
| --- | --- | --- |
| Set on create | `metadata` or `attrs` on `createUploadSession`, `createDirectUpload`, `createFromUrl`, `createTextAsset` | same bodies |
| Merge | `patchAttrs($id, $attrs, $ctx)` | `PATCH /files/:id/attrs` body `{ "attrs": { ... } }` |
| Replace host keys | `patchAttrs($id, $attrs, $ctx, 'replace')` | `PUT /files/:id/attrs` body `{ "attrs": { ... } }` |

Tags live in the host database. Category defaults to `custom`. Allowed categories: `subject`, `action`, `style`, `purpose`, `emotion`, `kind`, `language`, `custom`.

| Action | Method | HTTP |
| --- | --- | --- |
| Replace manual tags | `replaceTags($id, $tags, $ctx)` | `PUT /files/:id/tags` |
| Add | `addTags` | `POST /files/:id/tags` |
| Remove manual tags | `removeTags` | `DELETE /files/:id/tags` |

A Gemini description deletes only tags it wrote (`origin` gemini, or a null origin from an older row) and leaves manual tags. List with `tags`, `tagsAll`, or `tagCategory` without a Gemini key. `q`, `descriptionStatus`, and `hasDescription` still need `FILEVORA_GEMINI_API_KEY` or the response is `DESCRIPTION_NOT_CONFIGURED`.

`createTextAsset(['text' => $text, 'name' => 'note.txt', 'attrs' => [], 'visibility' => 'private'], $ctx)` stores text and does not enqueue an encode. `text` is required and at most 200000 characters. `get` returns `textContent`. List with `type=text`.

`setFavorite($id, true, $ctx)` is per user inside the tenant. List with `favorited=true`. `setLibraryHidden($id, true, $ctx)` hides the asset from `GET /files` until `includeHidden=true`. `pinned` is retention only. Do not use it as a favorite.

## Hand a file to a browser or another service

| Goal | Call | Result |
| --- | --- | --- |
| Default delivery | `getDeliveryUrls` or `GET /files/:id/versions` | S3 may presign the private original. Other versions use `/content/:token`. |
| Always stream through Filevora | `signProxyUrl` or `POST /files/:id/proxy` | HMAC URL, `Content-Disposition: inline`. Use this when the caller cannot read the bucket. |
| Browser save dialog | `mintDownloadTicket` or `POST /files/:id/download-ticket` | HMAC URL, `Content-Disposition: attachment`. TTL 30–600 seconds, default 120. Open it with navigation, not `fetch` into a blob. |

`POST /files/:id/revoke-urls` invalidates older tokens. Ready delivery maps are cached in Redis under `filevora:delivery:` and dropped when the asset changes. Set `FILEVORA_DELIVERY_URL_CACHE_ENABLED=false` to sign on every request. A Redis error does not fail delivery.

## Do not

- Do not read `tenantId` from the JSON body.
- Do not pass a shell string or a raw FFmpeg argument list. Use a preset name or a transform operation from the catalog.
- Do not log signing secrets, database URLs, or cloud keys. `redactConfig` is the safe dump.
- Do not store a signed URL and reuse it after revoke or expiry. Call `signUrl` again.
- Do not mark a capability `tested` in this repo unless a test asserts it.
