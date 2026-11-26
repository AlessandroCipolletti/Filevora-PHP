# Testing

The repository suite is `php tests/run.php`. It does not boot Redis, S3, Postgres, or MySQL. A change to upload, delivery, HTTP, presets, or config is not done until this command exits 0.

Helpers live in [src/Testing/TestFiles.php](../../src/Testing/TestFiles.php). Composer does not autoload those functions. Require the file.

```php
require 'vendor/filevora/filevora/src/Testing/TestFiles.php';

use function Filevora\Testing\createTestFiles;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\samplePdf;
use function Filevora\Testing\uploadBytes;

$files = createTestFiles();
$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
$uploaded = uploadBytes($files, 'photo.png', 'image/png', samplePng(), $ctx, ['preset' => 'thumbnail']);
```

`createTestFiles()` sets `env` to `test`, filesystem storage in a new temp directory, `processing.mode` to `sync`, `spawn` to `never`, and the test signing secret. It passes an explicit env array so the shell's `FILEVORA_DATABASE_URL` cannot flip the instance into stored mode.

`processing.mode = sync` outside `env=test` throws `INVALID_CONFIG`. Do not use sync in production examples.

`samplePng()` is a small truecolor PNG. `thumbnail` keeps the original and adds a WebP variant named `thumbnail`. A source smaller than `thumbnailWidth` stays that size (`withoutEnlargement`). `samplePdf()` is a one-page PDF whose text extractor can see `Hello Filevora`. `pdf-text` adds a JSON variant named `text`.

`uploadBytes` creates a session, writes one or more parts of `chunkBytes`, and completes.

Chunk size cannot be below 65536. A multipart test sets `upload.chunkBytes` to 65536 and uses a payload larger than that. Use a preset that does not decode the padded file (`pdf-text` on a PNG does not queue).

Assert error codes with `Filevora\Errors\FileSdkError` and `$error->code`. Do not match exception messages when the code is enough.

There is no `assertProgress` helper. Call `processingSnapshot` or `get` and read `processingState`.

Do not mark a capability `tested` in [capabilities.json](capabilities.json) unless this suite asserts it.
