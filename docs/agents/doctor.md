# Doctor

`php bin/filevora doctor --json` and `$files->doctor()` return:

```json
{ "ok": true, "version": "0.1.0", "metadataExportVersion": 1, "checks": [] }
```

`ok` is true only when every check with `required: true` has `status: "pass"`. Warnings do not fail `ok`.

| id | Required | Pass condition |
| --- | --- | --- |
| `php` | yes | PHP `>= 8.2`. Failure code `DOCTOR_PHP` |
| `config` | yes | Always pass. Configuration already resolved |
| `mode` | yes | Always pass. Message names `lite` or `stored` |
| `storage` | yes | Put, get, and delete `.filevora/doctor-{hex}.txt` |
| `metadata` | yes | Lite always passes. Stored runs `migrate()` |
| `redis` | no when unset | Unset is `warn` / `DOCTOR_REDIS_UNSET` (filesystem queue). Set and required: TCP PING must return PONG or `DOCTOR_REDIS_UNREACHABLE` |
| `delivery-url-cache` | no | Always pass. The message says whether the Redis delivery map under `filevora:delivery:` is on |
| `ffmpeg`, `ffprobe` | no | Missing is `fail` but not required, so `ok` can stay true |
| `ffmpeg-webp` | no | `warn` / `DOCTOR_FFMPEG_WEBP` when libwebp is absent |
| `pdftoppm` | no | `warn` / `DOCTOR_PDFTOPPM_MISSING` |
| `libreoffice` | no | `warn` / `DOCTOR_LIBREOFFICE_MISSING` when `soffice` is missing |
| `scanner` | no | Pass when malware scanning is off. When the scanner is ClamAV, pass only if a TCP connection to the configured host and port succeeds. Otherwise `DOCTOR_SCANNER_UNREACHABLE` |
| `webhook` | no | Fail `DOCTOR_WEBHOOK_SECRET` only when a URL is set and the secret is empty |
| `signing` | no | `warn` / `DOCTOR_SIGNING_SECRET` when visibility is private and `signingSecrets` is empty. Non-production delivery still uses the built-in test secret |
| `presets` | no | Always pass |
| `descriptions` | no | `warn` / `DESCRIPTION_NOT_CONFIGURED` until stored mode and a Gemini key are both set |

`GET /health` runs this report. 200 when `ok`, otherwise 503. Health does not require a principal.

Exit code of the CLI is 0 when `ok`, else 1.
