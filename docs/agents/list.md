# List

`GET /files` and `$files->list($query, $ctx)` return `{items, nextCursor}`. Default `limit` is 20, maximum 100. Default sort is `created` descending, then `id`. Pass the same `sort`, `order`, and filters back with `cursor` set to the previous `nextCursor`.

`GET /assets` and `listAssetIds` exist only in stored mode. Lite throws `FEATURE_REQUIRES_STORED_MODE`.

Only verified, non-deleted assets in the caller's tenant are returned.

## Filters that change the result

| Query | Rule |
| --- | --- |
| `type` | `image`, `video`, `document`, or `audio`. Comma-separated or an array. PDF, Office, CSV, and other non-media types are `document` |
| `visibility` | `public` or `private` |
| `preset` | Exact preset name stored on the asset |
| `status` | Compared with `processing_state`. `completed` matches `ready` |
| `filename` | Case-insensitive substring of `original_name` |
| `sizeMin`, `sizeMax` | Integers, inclusive, on `bytes` |
| `sort` | `created`, `updated`, `size`, `filename` |
| `order` | `asc` or `desc` |
| `limit` | 1–100 |

Anything else in that table throws `LIST_QUERY_INVALID`.

## Filters that do not change the result

`ListQuery::parse` accepts `mime`, `q`, `tags`, `tagsAll`, `tagCategory`, `descriptionStatus`, `hasDescription`, `createdFrom`, `createdTo`, and the cursor. `rowMatches` ignores `mime`, dates, tags, and description fields. Do not tell a user that a tag or date query narrowed the list.

`tags`, `tagsAll`, `tagCategory`, `q`, `descriptionStatus`, and `hasDescription` throw `LIST_QUERY_INVALID` with the message `Description filters require stored mode and FILEVORA_GEMINI_API_KEY` unless both are set. After that check they still do not filter.

Duration and dimension query keys are not parsed.

`nextCursor` is base64url of `{sort value}\n{id}`.
