# Install

Package name: `filevora/filevora`. PHP `>= 8.2`. No Filevora account.

```bash
composer require filevora/filevora
```

From this checkout, without Composer:

```bash
php bin/filevora --version
php tests/run.php
```

`bin/filevora` loads `vendor/autoload.php` when it exists, otherwise [src/autoload.php](../../src/autoload.php).

## Imports

Composer loads [src/functions.php](../../src/functions.php). These functions exist after that file loads:

```php
use function Filevora\createFiles;
use function Filevora\fail;
use function Filevora\isFileSdkError;
use function Filevora\redactConfig;
use function Filevora\Http\createFilesHandler;
use function Filevora\Client\createUploadClient;
```

Test helpers are not in the Composer `files` list. Require the file:

```php
require 'vendor/filevora/filevora/src/Testing/TestFiles.php';

use function Filevora\Testing\createTestFiles;
use function Filevora\Testing\uploadBytes;
```

## First server

```php
$files = createFiles([
    'storage' => ['driver' => 'filesystem', 'root' => './.files/objects'],
]);

$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
$session = $files->createUploadSession([
    'filename' => 'photo.png',
    'mimeType' => 'image/png',
    'bytes' => strlen($bytes),
    'preset' => 'thumbnail',
], $ctx);
$files->writePart($session['id'], 1, $bytes, $ctx);
$file = $files->completeUpload($session['id'], [], $ctx);
```

`completeUpload` means the original is stored and sniffed. Derivatives run in the worker unless `env` is `test` and `processing.mode` is `sync`.

Store `id` from the completed file. That is the asset id (`file_…`). The session id (`upl_…`) is only for the upload.

## Modes

Lite is the default: JSON cards under `{storageRoot}/.filevora/`. No database.

Stored mode starts when `FILEVORA_DATABASE_URL` or `metadata.url` is set: `postgres://`, `postgresql://`, `mysql://`, `mariadb://` (opened as MySQL), `sqlite://`, or a SQLite path. `FILEVORA_METADATA_MODE=lite` forces lite and drops the URL. Stored without a URL throws `INVALID_CONFIG`.

`php bin/filevora migrate` creates the tables in stored mode and throws `FEATURE_REQUIRES_STORED_MODE` in lite. Auto-migrate is on unless `FILEVORA_AUTO_MIGRATE` is false.

## Binaries this package does not install

Image derivatives use Imagick when `Imagick` exists, otherwise GD with WebP (`imagewebp`). Video and audio need `ffmpeg` and `ffprobe` on `PATH` (or `FILES_FFMPEG_PATH` / `FILES_FFPROBE_PATH`). PDF page images need `pdftoppm`. PDF merge, split, and page removal need `qpdf` or Ghostscript. Office conversion needs `soffice`. S3, remote import, Gemini, and webhooks need `ext-curl`.
