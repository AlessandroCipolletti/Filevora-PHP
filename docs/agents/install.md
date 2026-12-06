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
    'metadata' => ['url' => getenv('FILEVORA_DATABASE_URL') ?: 'sqlite://./.files/filevora.sqlite'],
    'queue' => ['redisUrl' => getenv('REDIS_URL') ?: 'redis://127.0.0.1:6379'],
    'storage' => [
        'driver' => 's3',
        'root' => './.files/objects',
        's3' => ['bucket' => getenv('FILES_S3_BUCKET') ?: 'filevora', 'region' => 'us-east-1'],
    ],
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

## Required services

`createFiles` requires a database, Redis, and S3. A missing piece throws `INVALID_CONFIG`.

`FILEVORA_DATABASE_URL` or `metadata.url` / `metadata.filename`: `postgres://`, `postgresql://`, `mysql://`, `mariadb://` (opened as MySQL), `sqlite://`, or a SQLite path. `FILEVORA_METADATA_MODE` is not read. Metadata is always stored.

`REDIS_URL` or `FILES_REDIS_URL` is the processing queue. Jobs are Filevora Redis lists. Run `php bin/filevora worker` as a separate process.

Object bytes go to S3. Set `storage.driver` to `s3` and `FILES_S3_BUCKET`. `storage.root` is a local directory for the worker lease and temporary files, not for object bytes.

`php bin/filevora migrate` creates `filevora_assets`, `filevora_asset_versions`, `filevora_asset_tags`, `filevora_asset_favorites`, and `filevora_asset_embeddings`. Auto-migrate is on unless `FILEVORA_AUTO_MIGRATE` is false. Production SQLite needs `singleHostAcknowledged` or `FILES_SINGLE_HOST_ACK=true`.

When you are wiring Filevora into a product (attrs, tags, favorites, `media-library`, proxy URLs), continue with [host-integration.md](host-integration.md).

## Binaries this package does not install

Image derivatives use Imagick when `Imagick` exists, otherwise GD with WebP (`imagewebp`). Video and audio need `ffmpeg` and `ffprobe` on `PATH` (or `FILES_FFMPEG_PATH` / `FILES_FFPROBE_PATH`). PDF page images need `pdftoppm`. PDF merge, split, and page removal need `qpdf` or Ghostscript. Office conversion needs `soffice`.

Extensions: `ext-curl` for S3, remote import, Gemini, and webhooks. `ext-pdo` with `pdo_sqlite`, `pdo_pgsql`, or `pdo_mysql` for the host database. `ext-zip` for XLSX. `ext-zlib` for PNG metadata. `ext-gd` or `ext-imagick` for images.

Redis needs no extension: the worker speaks RESP itself.
