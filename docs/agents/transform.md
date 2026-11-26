# Transform, merge, and split

`POST /files/:assetId/transform` returns 202:

```json
{
  "launched": true,
  "jobId": "job_…",
  "assetId": "file_…",
  "sourceAssetId": "file_…",
  "replace": true
}
```

In `env=test` with `processing.mode=sync` the job id is `inline_{fileId}_transform` or `inline_{fileId}_preset`, and the job finishes before the method returns. The body is still the launch object, not the file record.

## Preset versus operations

- A preset whose `delivery` is `versions` (`pdf-text`, `poster`, `sprites`, `audio-*`, `office-pdf`, …) queues a preset job. `replace` in the response is `false`. The original stays.
- A preset whose `delivery` is `transform` (`thumbnail`, `avatar`, `og-image`, `hero`, `social-square`, `video-480p`, `video-720p`, `video-1080p`, `video-preview`) replaces the original.
- Raw `operations` replace the original unless `replace` is `false`. `replace: false` inserts a new asset id and leaves the source in place.

An empty operation list throws `TRANSFORM_REJECTED`.

Image replace encodes JPEG as JPEG quality 90 and every other image as PNG. Video replace uses libx264 and drops audio. PDF replace honors `pdf.removePages` via `qpdf` or Ghostscript.

Operations the pipeline understands: `image.resize`, `image.crop`, `video.resize`, `video.trim`, `video.poster`, `video.thumbnails`, `video.sprite`, `pdf.text`, `pdf.pages`, `pdf.removePages`, `audio.transcode`, `audio.loudnorm`, `audio.waveform`, `audio.describe`, `office.toPdf`.

`pdf.pages` needs `pdftoppm`. Missing it is `PROCESSOR_UNAVAILABLE`. `pdf.text` does not. More than a simple unencrypted PDF can yield empty page text. `/Encrypt` throws `PDF_ENCRYPTED`.

## Merge and split

`POST /pdf/merge` body `{ "assetIds": ["file_…", "file_…"] }`. Two to twenty assets, each sniffed `application/pdf`. Returns `{assetId, jobId, sourceAssetIds}` and 202. The new asset is `merged.pdf`.

`POST /files/:fileId/split` body `{ "ranges": [[1, 2], [3]] }`. One to twenty ranges. Returns `{sourceAssetId, assetIds, jobId}`.

Both need `qpdf` or Ghostscript at job time. `describe: true` marks the new rows for description and still requires stored mode plus a Gemini key when the worker runs the description.

`normalize($fileId, $input, $ctx)` runs in the caller. PDF returns extracted text. CSV uses `schema.columns` and `invalidRows` (`collect` by default). XLSX uses ZipArchive. There is no HTTP route for it.
