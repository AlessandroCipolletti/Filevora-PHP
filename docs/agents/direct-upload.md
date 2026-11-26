# Direct upload

`POST /uploads/direct` requires `storage.driver = s3`. Filesystem storage throws `INVALID_CONFIG` with the message `Direct upload needs S3 storage`.

The client PUTs bytes to S3. Filevora never receives the body on this route. After the PUT, `POST /uploads/direct/:sessionId/complete` downloads the object, sniffs it, and runs the same preset path as a chunked upload.

Input matches a session: `filename`, `mimeType`, `bytes`. Optional `preset`, `describe`, `checksum` on complete. `mode` is `single` or `multipart`. When omitted, `multipart` is chosen when `bytes` is at least `storage.s3.multipartThresholdBytes` (default 16 MiB).

Single response: `mode`, `sessionId`, `fileId`, `key`, `expiresAt`, `url`, `headers`.

Multipart response: those fields plus `uploadId`, `partSize`, and `parts` (`partNumber`, `url`, `expiresAt`).

Complete for multipart requires `parts: [{partNumber, etag}, …]` for every part. A missing object or a short part list is `UPLOAD_PART_MISSING`. Size mismatch is `UPLOAD_SIZE_MISMATCH`.

Visibility on this path is always `private` at create time. Change it afterwards with `setVisibility` if public files are enabled.

S3 requests are Signature V4 through curl. Production chunk size must be at least 5 MiB. A custom endpoint sets `forcePathStyle` unless `FILES_S3_FORCE_PATH_STYLE` says otherwise.

`createUploadSession` on S3 uses multipart as well (`transport: s3-multipart`) and `partUploadUrls` returns the presigned part map. `writePart` is the filesystem path.
