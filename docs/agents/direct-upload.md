# Direct upload

`POST /uploads/direct` writes to S3. `createFiles` already requires `storage.driver` `s3` and a bucket.

The client PUTs bytes to S3. Filevora never receives the body on this route. After the PUT, `POST /uploads/direct/:sessionId/complete` downloads the object, sniffs it, and runs the same preset path as a chunked upload.

Input matches a session: `filename`, `mimeType`, `bytes`. Optional `preset`, `describe`, `checksum` on complete. `mode` is `single` or `multipart`. When omitted, `multipart` is chosen when `bytes` is at least `storage.s3.multipartThresholdBytes` (default 16 MiB).

Single response: `mode`, `sessionId`, `fileId`, `key`, `expiresAt`, `url`, `headers`.

Multipart response: those fields plus `uploadId`, `partSize`, and `parts` (`partNumber`, `url`, `expiresAt`).

Complete for multipart requires `parts: [{partNumber, etag}, …]` for every part. A missing object or a short part list is `UPLOAD_PART_MISSING`. Size mismatch is `UPLOAD_SIZE_MISMATCH`.

Visibility on this path is always `private` at create time. Change it afterwards with `setVisibility` if public files are enabled.

S3 requests are Signature V4 through curl. Production chunk size must be at least 5 MiB. A custom endpoint sets `forcePathStyle` unless `FILES_S3_FORCE_PATH_STYLE` says otherwise.

`createUploadSession` uses `chunked-http`. `writePart` stores each part as an S3 object, and `completeUpload` concatenates them into the original. `partUploadUrls` is empty for that transport. Presigned part URLs belong to `POST /uploads/direct` when the mode is `multipart`.
