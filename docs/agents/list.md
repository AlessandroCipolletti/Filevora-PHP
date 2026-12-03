# List

`GET /files` and `$files->list($query, $ctx)` return `{items, nextCursor}`. Default `limit` is 20, maximum 100. Default sort is `created` descending, then `id`. Pass the same `sort`, `order`, and filters back with `cursor` set to the previous `nextCursor`.

`GET /assets` and `listAssetIds` exist only in stored mode. Lite throws `FEATURE_REQUIRES_STORED_MODE`.

Only verified, non-deleted assets in the caller's tenant are returned.

## Filters that change the result

| Query | Rule | Test |
| --- | --- | --- |
| `type` | `image`, `video`, `document`, or `audio`. Comma-separated or an array. PDF, Office, CSV, and other non-media types are `document` | `UploadLifecycleTest` |
| `visibility` | `public` or `private` | not asserted |
| `preset` | Exact preset name stored on the asset | not asserted |
| `status` | Compared with `processing_state`. `completed` matches `ready` | not asserted |
| `filename` | Case-insensitive substring of `original_name` | not asserted |
| `mime` | Prefix of the detected MIME (or declared MIME when detection is empty). `image/` matches every image | `UploadLifecycleTest` |
| `createdFrom`, `createdTo` (`createdAfter` is an alias for `createdFrom`) | Compared as strings with `created_at`. Use full ISO 8601 timestamps. A date-only `createdTo` excludes that day's records | not asserted |
| `updatedFrom`, `updatedTo` | Compared as strings with `updated_at` | `ParityPortsTest` |
| `durationMin`, `durationMax` | Any ready variant whose `duration_ms` is inside the inclusive range. A null duration does not match `durationMax` | `ParityPortsTest` |
| `widthMin`, `heightMin` | Any ready variant whose `width` or `height` is at least the bound | `ParityPortsTest` |
| `sizeMin`, `sizeMax` | Integers, inclusive, on `bytes` | not asserted |
| `sort` | `created`, `updated`, `size`, `filename` | `UploadLifecycleTest` (invalid value) |
| `order` | `asc` or `desc` | not asserted |
| `limit` | 1–100 | `UploadLifecycleTest` (0 rejected) |

Anything outside the allowed values throws `LIST_QUERY_INVALID`.

## Filters that need stored mode and a Gemini key

These are applied only when metadata mode is `stored` and `FILEVORA_GEMINI_API_KEY` is set. Otherwise they throw `LIST_QUERY_INVALID` with the message `Description filters require stored mode and FILEVORA_GEMINI_API_KEY`.

| Query | Rule |
| --- | --- |
| `q` | Every whitespace-separated word must appear in `description_short` or `description_long`. The filename is not part of this match |
| `tags` | Asset has at least one of these tag names |
| `tagsAll` | Asset has every one of these tag names |
| `tagCategory` | Only tags in this category count for `tags` and `tagsAll`. Alone, it requires at least one tag in the category |
| `descriptionStatus` | Compared with `description_status` (`pending`, `done`, `failed`) |
| `hasDescription` | `true` when a long description exists |

`ParityPortsTest` seeds descriptions and tags and asserts `q` and `tags` without calling Gemini. See [gaps.md](gaps.md) for anything still partial.

## `nextCursor`

`nextCursor` is base64url of `{sort value}\n{id}`. Pass it back unchanged. Do not build cursors by hand.
