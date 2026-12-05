# Presets

Names live in `Filevora\Presets\Presets::BUILT_IN_NAMES`. An unknown name throws `INVALID_CONFIG` and lists only the image and video names (`LISTED_IN_ERROR`), not the PDF, audio, or office names. Those longer names are still valid.

`shouldQueue` is false when the sniffed family is not in the preset's `families`. `web-optimized` and `media-library` queue only `image/*`, `video/*`, and `audio/*`. A PNG uploaded with `pdf-text` is stored and not encoded. `image/heic` and `image/heif` are allowed MIME types.

Default preset is `web-optimized`.

| Preset | Family | What the worker writes |
| --- | --- | --- |
| `media-library` | image, video, audio | Image: `HD` PNG long edge 5000, `STD` WebP 2500, `SD` WebP 640, quality 90, no enlargement. Audio: `HD` MP3 320 kbps, `SD` MP3 128 kbps. Video: `HD` 3840, `STD` 1920, `SD` 640 MP4, WebP thumbs, `AUDIO` AAC 128 kbps M4A when the file has audio. Alpha video also writes `HD_T`, `STD_T`, `SD_T` WebM and PNG thumbs. HEIC/HEIF becomes PNG first (`PROCESSOR_UNAVAILABLE` without Imagick HEIF). A video container with no picture is encoded as audio. `recipe_id` is `media-library` |
| `web-optimized` | image, video, audio | Image: WebP `thumbnail` (width `thumbnailWidth`), `optimized` (1280), `hd` (1920), without enlargement. Video: still `thumbnail`, `optimized` at 720, `hd` only when source height is above 720 and `videoMaxOutputHeight` is at least 1080. Audio: AAC `optimized`. A video container with no picture is encoded as audio and `detected_mime` becomes `audio/webm` |
| `thumbnail` | image | WebP `thumbnail` at `thumbnailWidth`, contain, no enlargement |
| `avatar` | image | `avatar` 512 cover |
| `og-image` | image | Version name `og`, 1200×630 cover |
| `hero` | image | `hero` 1920 contain |
| `social-square` | image | Version name `square`, 1080 cover |
| `video-480p`, `video-720p`, `video-1080p` | video | Version name `480p`, `720p`, or `1080p` |
| `video-preview` | video | `preview`, trim 0–5000 ms, height 480 |
| `poster` | video | `poster` |
| `thumbnails` | video | `thumb-1` … from count 4 |
| `sprites` | video | `sprite`, `sprite-vtt`, `sprite-json` |
| `pdf-pages` | pdf | Page images. Needs `pdftoppm` |
| `pdf-text` | pdf | JSON version `text`. No binary required |
| `pdf-cover` | pdf | First page. Needs `pdftoppm` |
| `audio-mp3`, `audio-aac`, `audio-loudnorm`, `audio-waveform`, `audio-describe` | audio | Needs ffmpeg. `recipe_id` stored on the variant is `web-optimized` |
| `office-pdf` | office | Needs `soffice`. Version `pdf` |

Image presets keep the original and add a sibling variant, except when `transform()` is called with a transform-delivery preset (`thumbnail`, `avatar`, `og-image`, `hero`, `social-square`, and the video resize presets). That path replaces the original. See [transform.md](transform.md).

Custom presets go in `options.presets` or `FILEVORA_PRESETS` as a JSON object. Names match `^[a-z][a-z0-9-]{0,40}$` and must not reuse a built-in name. Each operation's prefix must match the preset family. Mixing frame stills with a video edit, or `pdf.pages` with `pdf.removePages`, throws `INVALID_CONFIG`.

`listPresets()` returns `{name, families, delivery}` for built-ins plus custom presets.
