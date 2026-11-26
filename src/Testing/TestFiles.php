<?php

declare(strict_types=1);

namespace Filevora\Testing;

use Filevora\Server\FileService;

function createTestFiles(array $options = []): FileService
{
    $dir = sys_get_temp_dir() . '/filevora-php-' . bin2hex(random_bytes(4));
    mkdir($dir, 0700, true);
    $base = [
        'env' => 'test',
        'storage' => ['driver' => 'filesystem', 'root' => $dir . '/objects'],
        'processing' => ['mode' => 'sync', 'spawn' => 'never'],
        'signingSecret' => 'filevora-test-signing-secret',
    ];

    return \Filevora\createFiles(array_replace_recursive($base, $options), ['FILES_ENV' => 'test']);
}

function samplePng(int $width = 32, int $height = 24): string
{
    $image = imagecreatetruecolor($width, $height);
    $color = imagecolorallocate($image, 220, 30, 40);
    imagefilledrectangle($image, 0, 0, $width - 1, $height - 1, $color);
    ob_start();
    imagepng($image);
    $bytes = (string) ob_get_clean();

    return $bytes;
}

function samplePdf(): string
{
    return "%PDF-1.1\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n2 0 obj<</Type/Pages/Count 1/Kids[3 0 R]>>endobj\n3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]/Contents 4 0 R>>endobj\n4 0 obj<</Length 44>>stream\nBT /F1 12 Tf 20 100 Td (Hello Filevora) Tj ET\nendstream\nendobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
}

/** @param array<string, mixed> $ctx */
function uploadBytes(FileService $files, string $filename, string $mime, string $bytes, array $ctx, array $extra = []): array
{
    $session = $files->createUploadSession($extra + [
        'filename' => $filename,
        'mimeType' => $mime,
        'bytes' => strlen($bytes),
    ], $ctx);
    $partSize = (int) $session['partSize'];
    $offset = 0;
    $part = 1;
    while ($offset < strlen($bytes)) {
        $chunk = substr($bytes, $offset, $partSize);
        $files->writePart($session['id'], $part, $chunk, $ctx);
        $offset += strlen($chunk);
        $part++;
    }

    return $files->completeUpload($session['id'], [], $ctx);
}
