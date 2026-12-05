# Install

Package name: `filevora/filevora`. PHP `>= 8.2`. Composer is required. No Filevora account.

```bash
composer require filevora/filevora
```

From this checkout:

```bash
composer install
php bin/filevora --version
composer test
```

`bin/filevora` loads `vendor/autoload.php`. [src/autoload.php](../../src/autoload.php) does the same for code that requires it directly. Without `vendor/`, it throws a `RuntimeException` that says to run `composer install`.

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

Test helpers (`Filevora\Testing\*`) are loaded only in development. See [testing.md](testing.md).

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

`createFiles($options = [], $env = null, $logger = null, $http = null)`:

- `$logger` is any PSR-3 `LoggerInterface`. The default is `NullLogger`. `Filevora\Cli\StreamLogger` writes JSON lines to a stream.
- `$http` is any PSR-18 `ClientInterface`. It is used for Gemini, webhooks, and remote URL import. The default is a cURL client with timeouts.

`completeUpload` means the original is stored and sniffed. Derivatives run in the worker unless `env` is `test` and `processing.mode` is `sync`. A production host runs `php bin/filevora worker` as a separate process.

Store `id` from the completed file. That is the asset id (`file_…`). The session id (`upl_…`) is only for the upload.

## Modes

Lite is the default: JSON cards under `{storageRoot}/.filevora/`. No database.

Stored mode starts when `FILEVORA_DATABASE_URL` or `metadata.url` is set: `postgres://`, `postgresql://`, `mysql://`, `mariadb://` (opened as MySQL), `sqlite://`, or a SQLite path. `FILEVORA_METADATA_MODE=lite` forces lite and drops the URL. Stored without a URL throws `INVALID_CONFIG`.

`php bin/filevora migrate` creates the tables in stored mode and throws `FEATURE_REQUIRES_STORED_MODE` in lite. Auto-migrate is on unless `FILEVORA_AUTO_MIGRATE` is false. Migrate creates `filevora_assets`, `filevora_asset_versions`, `filevora_asset_tags`, `filevora_asset_favorites`, and `filevora_asset_embeddings`.

When you are wiring Filevora into a product (attrs, tags, favorites, `media-library`, proxy URLs), continue with [host-integration.md](host-integration.md).

## Binaries this package does not install

Image derivatives use Imagick when `Imagick` exists, otherwise GD with WebP (`imagewebp`). Video and audio need `ffmpeg` and `ffprobe` on `PATH` (or `FILES_FFMPEG_PATH` / `FILES_FFPROBE_PATH`). PDF page images need `pdftoppm`. PDF merge, split, and page removal need `qpdf` or Ghostscript. Office conversion needs `soffice`.

Extensions: `ext-curl` for S3, remote import, Gemini, and webhooks. `ext-pdo` with `pdo_sqlite`, `pdo_pgsql`, or `pdo_mysql` for stored mode. `ext-zip` for XLSX. `ext-zlib` for PNG metadata. `ext-gd` or `ext-imagick` for images.

Redis needs no extension: the worker speaks RESP itself.
