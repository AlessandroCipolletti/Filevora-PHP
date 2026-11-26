<?php

declare(strict_types=1);

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/../src/Testing/TestFiles.php';

use Filevora\Errors\FileSdkError;
use Filevora\Http\Handler;
use Filevora\Http\Request;
use Filevora\Mime;
use Filevora\Security\Tokens;
use Filevora\Support;
use function Filevora\createFiles;
use function Filevora\fail;
use function Filevora\Http\createFilesHandler;
use function Filevora\isFileSdkError;
use function Filevora\redactConfig;
use function Filevora\Testing\createTestFiles;
use function Filevora\Testing\samplePdf;
use function Filevora\Testing\samplePng;
use function Filevora\Testing\uploadBytes;

$failures = 0;
$checks = 0;

function check(bool $condition, string $message): void
{
    global $failures, $checks;
    $checks++;
    if ($condition) {
        fwrite(STDOUT, "  ok  {$message}\n");
        return;
    }
    $failures++;
    fwrite(STDOUT, "  FAIL {$message}\n");
}

function expectCode(callable $fn, string $code): void
{
    try {
        $fn();
        check(false, "expected {$code}");
    } catch (FileSdkError $error) {
        check($error->code === $code, "{$code} (got {$error->code})");
    }
}

fwrite(STDOUT, "config\n");
$resolved = \Filevora\Config\Config::resolve(['env' => 'test'], []);
check($resolved['metadata']['mode'] === 'lite', 'default mode is lite');
check($resolved['storage']['driver'] === 'filesystem', 'default storage is filesystem');
check($resolved['defaults']['preset'] === 'web-optimized', 'default preset');
check($resolved['defaults']['thumbnailWidth'] === 480, 'default thumbnail width');
check($resolved['upload']['chunkBytes'] === 8388608, 'default chunk is 8 MiB');
$redacted = redactConfig(['signingSecret' => 'super-secret-value', 'storage' => ['root' => './objects']]);
check(($redacted['signingSecret'] ?? '') === '[redacted]', 'signing secret is redacted');
expectCode(static fn () => createFiles(['provider' => 'managed'], []), 'FEATURE_NOT_AVAILABLE');
expectCode(static fn () => createFiles(['metadata' => ['mode' => 'stored']], []), 'INVALID_CONFIG');
expectCode(static fn () => createFiles(['defaults' => ['thumbnailWidth' => 100]], []), 'INVALID_CONFIG');
expectCode(static fn () => createFiles(['processing' => ['mode' => 'sync']], []), 'INVALID_CONFIG');

fwrite(STDOUT, "mime and tokens\n");
$png = samplePng();
check(Mime::sniff(substr($png, 0, 64)) === 'image/png', 'sniff png');
check(Mime::sniff("%PDF-1.4\n") === 'application/pdf', 'sniff pdf');
check(Mime::sniff("\xFF\xD8\xFF\x00") === 'image/jpeg', 'sniff jpeg');
$secret = 'filevora-test-signing-secret';
$token = Tokens::sign($secret, ['f' => 'file_abc', 'n' => 'original', 'exp' => time() + 60, 's' => 'salt']);
$claims = Tokens::verify($token, [$secret]);
check($claims['f'] === 'file_abc' && $claims['n'] === 'original', 'delivery token roundtrip');
expectCode(static fn () => Tokens::verify($token . 'x', [$secret]), 'DELIVERY_BAD_SIGNATURE');
expectCode(static fn () => Tokens::verify(Tokens::sign($secret, ['f' => 'a', 'n' => 'original', 'exp' => time() - 10, 's' => 's']), [$secret]), 'DELIVERY_EXPIRED');
check(Tokens::verifyWebhook($secret, '{"ok":true}', (string) time(), 'sha256=' . hash_hmac('sha256', time() . '.{"ok":true}', $secret)), 'webhook signature');

fwrite(STDOUT, "upload lifecycle\n");
$files = createTestFiles();
$ctx = ['principal' => ['id' => 'user-1', 'tenantId' => 'acme']];
$uploaded = uploadBytes($files, 'photo.png', 'image/png', $png, $ctx, ['preset' => 'thumbnail']);
check($uploaded['uploadState'] === 'verified', 'upload is verified');
check($uploaded['detectedMime'] === 'image/png', 'detected mime');
check($uploaded['processingState'] === 'ready', 'thumbnail preset finished');
check($uploaded['asset']['kind'] === 'image', 'asset kind');
$names = array_column($uploaded['variants'], 'name');
check(in_array('thumbnail', $names, true), 'thumbnail variant exists');
$again = $files->get($uploaded['id'], $ctx);
check($again['id'] === $uploaded['id'], 'get returns the asset');
$missing = false;
expectCode(static fn () => $files->get('file_missing', $ctx), 'ASSET_NOT_FOUND');
$page = $files->list(['type' => 'image'], $ctx);
check(count($page['items']) === 1, 'list finds the image');
expectCode(static fn () => $files->list(['type' => 'nope'], $ctx), 'LIST_QUERY_INVALID');
expectCode(static fn () => $files->listAssetIds([], $ctx), 'FEATURE_REQUIRES_STORED_MODE');
$delivery = $files->getDeliveryUrls($uploaded['id'], ['baseUrl' => 'http://localhost/api/files'], $ctx);
check(isset($delivery['versions']['_original']['url']), 'original delivery url');
check(isset($delivery['versions']['thumbnail']['url']), 'thumbnail delivery url');
$signed = $files->signUrl($uploaded['id'], ['baseUrl' => 'http://localhost/api/files'], $ctx);
$piece = rawurldecode((string) preg_replace('#^.*/content/#', '', $signed['url']));
$opened = $files->openOriginal($piece);
check(str_starts_with($opened['body'], "\x89PNG"), 'signed url returns the original png');
$files->revokeUrls($uploaded['id'], $ctx);
expectCode(static fn () => $files->openOriginal($piece), 'DELIVERY_REVOKED');
expectCode(static fn () => $files->setVisibility($uploaded['id'], 'public', $ctx), 'FORBIDDEN');

fwrite(STDOUT, "parts, checksum, idempotency\n");
$chunked = createTestFiles(['upload' => ['chunkBytes' => 65536]]);
$big = $png . random_bytes(70000);
$session = $chunked->createUploadSession([
    'filename' => 'big.png',
    'mimeType' => 'image/png',
    'bytes' => strlen($big),
    'preset' => 'pdf-text',
], $ctx);
check($session['partCount'] >= 2, 'large file uses more than one part');
$offset = 0;
for ($part = 1; $part <= $session['partCount']; $part++) {
    $slice = substr($big, $offset, $session['partSize']);
    $written = $chunked->writePart($session['id'], $part, $slice, $ctx);
    check($written['bytes'] === strlen($slice), "part {$part} stored");
    $offset += strlen($slice);
}
$done = $chunked->completeUpload($session['id'], [], $ctx);
check($done['bytes'] === strlen($big), 'assembled size matches');
expectCode(static function () use ($chunked, $ctx, $png) {
    $session = $chunked->createUploadSession([
        'filename' => 'bad.png',
        'mimeType' => 'image/png',
        'bytes' => strlen($png),
        'checksum' => hash('sha256', 'nope'),
        'preset' => 'pdf-text',
    ], $ctx);
    $chunked->writePart($session['id'], 1, $png, $ctx);
    $chunked->completeUpload($session['id'], [], $ctx);
}, 'CHECKSUM_MISMATCH');
$first = $files->createUploadSession([
    'filename' => 'same.png',
    'mimeType' => 'image/png',
    'bytes' => strlen($png),
    'idempotencyKey' => 'key-1',
    'preset' => 'pdf-text',
], $ctx);
$second = $files->createUploadSession([
    'filename' => 'same.png',
    'mimeType' => 'image/png',
    'bytes' => strlen($png),
    'idempotencyKey' => 'key-1',
    'preset' => 'pdf-text',
], $ctx);
check($first['id'] === $second['id'], 'idempotency returns the same session');
expectCode(static fn () => $files->createUploadSession([
    'filename' => 'other.png',
    'mimeType' => 'image/png',
    'bytes' => strlen($png),
    'idempotencyKey' => 'key-1',
], $ctx), 'IDEMPOTENCY_CONFLICT');
expectCode(static fn () => $files->createUploadSession([
    'filename' => 'note.txt',
    'mimeType' => 'text/plain',
    'bytes' => 10,
], $ctx), 'UNSUPPORTED_MIME');

fwrite(STDOUT, "pdf, http, sqlite, doctor\n");
$pdf = uploadBytes($files, 'note.pdf', 'application/pdf', samplePdf(), $ctx, ['preset' => 'pdf-text']);
check($pdf['detectedMime'] === 'application/pdf', 'pdf sniffed');
check($pdf['processingState'] === 'ready', 'pdf text preset finished');
check(in_array('text', array_column($pdf['variants'], 'name'), true), 'pdf text variant');
$files->delete($pdf['id'], $ctx);
expectCode(static fn () => $files->get($pdf['id'], $ctx), 'ASSET_NOT_FOUND');

$handler = createFilesHandler([
    'files' => $files,
    'basePath' => '/api/files',
    'health' => true,
    'authenticate' => static fn (Request $request) => [
        'id' => $request->header('x-user'),
        'tenantId' => $request->header('x-tenant'),
    ],
    'authorize' => static fn () => true,
    'policy' => static fn () => [],
]);
$health = $handler->handle(new Request('GET', '/api/files/health', [], '', []));
check($health->status === 200, 'health is 200');
$denied = $handler->handle(new Request('GET', '/api/files/files', [], '', []));
check($denied->status === 401, 'missing principal is 401');
$created = $handler->handle(new Request('POST', '/api/files/sessions', [
    'x-user' => 'user-1',
    'x-tenant' => 'acme',
    'content-type' => 'application/json',
], Support::json([
    'filename' => 'via-http.png',
    'mimeType' => 'image/png',
    'bytes' => strlen($png),
    'preset' => 'pdf-text',
]), []));
check($created->status === 201, 'HTTP create session is 201');
$payload = json_decode($created->body, true);
$part = $handler->handle(new Request('PUT', '/api/files/sessions/' . $payload['id'] . '/parts/1', [
    'x-user' => 'user-1',
    'x-tenant' => 'acme',
], $png, []));
check($part->status === 200, 'HTTP write part is 200');
$completed = $handler->handle(new Request('POST', '/api/files/sessions/' . $payload['id'] . '/complete', [
    'x-user' => 'user-1',
    'x-tenant' => 'acme',
    'content-type' => 'application/json',
], '{}', []));
check($completed->status === 200, 'HTTP complete is 200');
$completedBody = json_decode($completed->body, true);
check(isset($completedBody['file']['id']), 'HTTP complete wraps the file');

$sqlite = sys_get_temp_dir() . '/filevora-' . bin2hex(random_bytes(3)) . '.sqlite';
$stored = createFiles([
    'env' => 'test',
    'metadata' => ['mode' => 'stored', 'url' => 'sqlite://' . $sqlite],
    'storage' => ['driver' => 'filesystem', 'root' => sys_get_temp_dir() . '/filevora-sql-' . bin2hex(random_bytes(3))],
    'processing' => ['mode' => 'sync', 'spawn' => 'never'],
], []);
$migrated = $stored->migrate();
check($migrated['ok'] === true && $migrated['mode'] === 'stored', 'sqlite migrate');
$storedFile = uploadBytes($stored, 'photo.png', 'image/png', $png, $ctx, ['preset' => 'thumbnail']);
$ids = $stored->listAssetIds(['limit' => 10], $ctx);
check($ids['assetIds'] === [$storedFile['id']], 'stored mode lists asset ids');
$report = $stored->doctor();
check($report['ok'] === true, 'doctor passes');
check(isFileSdkError(fail('NOT_FOUND')), 'isFileSdkError');

$version = shell_exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../bin/filevora') . ' --version');
check(trim((string) $version) === Support::VERSION, 'cli version');

fwrite(STDOUT, "\n{$checks} checks, {$failures} failed\n");
exit($failures === 0 ? 0 : 1);
