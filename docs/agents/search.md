# Semantic search

`POST /files/semantic-search` and `$files->semanticSearch($input, $ctx)`.

Required: `FILEVORA_GEMINI_API_KEY` and `query` of 1–2000 characters after whitespace collapse. Embeddings are rows in the host database.

| Field | Default | Constraint |
| --- | --- | --- |
| `minScore` | `0.65` | 0–1 |
| `maxResults` | `100` | 1–1000, cap before paging |
| `limit` | `20` | 1–100, page size |

Invalid list-style fields are rethrown as `SEMANTIC_SEARCH_QUERY_INVALID`.

The score is the dot product of L2-normalized vectors, which is cosine similarity. Hits below `minScore` are dropped. Sort is score descending, then id descending.

Response:

```json
{
  "items": [{ "score": 0.82, "file": {} }],
  "nextCursor": null,
  "meta": {
    "model": "gemini-embedding-2",
    "dimensions": 768,
    "minScore": 0.65,
    "maxResults": 100,
    "candidatesScored": 0,
    "capped": false
  }
}
```

`nextCursor` is base64url JSON `{ "v": 1, "s": scoreMicros, "id", "n", "qh" }`. Pass it back with the same `query`, `minScore`, `maxResults`, and filters. A different query or a tampered cursor throws `SEMANTIC_SEARCH_QUERY_INVALID`. `n` is how many hits were already returned, so `maxResults` applies across pages. `capped` is true when matches were dropped because `maxResults` was reached. Same-tenant embeddings whose blob length is not `dimensions * 4` are skipped.

`rowMatches` still applies, with the limits in [list.md](list.md). A tag filter does not narrow semantic hits.

Use `GET /files` for exact filters. This route is the meaning search, and only after assets have embeddings.
