<?php

declare(strict_types=1);

/*
 * Path-style S3 emulator for tests. Started by S3EmulatorServer with `php -S`.
 * It stores objects under FILEVORA_S3_EMULATOR_ROOT. It does not verify signatures.
 * It supports PUT/GET/HEAD/DELETE objects (with Range), list-type=2, and multipart
 * create/upload-part/complete.
 */

// Keep Content-Type exactly as sent (PHP adds a charset to text/* types otherwise).
ini_set('default_charset', '');

$root = (string) getenv('FILEVORA_S3_EMULATOR_ROOT');
if ($root === '') {
    http_response_code(500);

    return;
}

$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$uri = (string) ($_SERVER['REQUEST_URI'] ?? '/');
$path = rawurldecode((string) parse_url($uri, PHP_URL_PATH));
$query = [];
parse_str((string) parse_url($uri, PHP_URL_QUERY), $query);

$segments = explode('/', ltrim($path, '/'), 2);
$bucket = $segments[0];
$key = $segments[1] ?? '';

$bucketDir = $root . '/buckets/' . $bucket;
$uploadsDir = $root . '/uploads';

/** @return array{0: string, 1: string} */
$paths = static function (string $bucketDir, string $key): array {
    $base = $bucketDir . '/' . sha1($key);

    return [$base . '.bin', $base . '.json'];
};

/** Reads the request body. Returns null when it is shorter than Content-Length. */
$readBody = static function (): ?string {
    $body = (string) file_get_contents('php://input');
    $declared = $_SERVER['CONTENT_LENGTH'] ?? null;
    if ($declared !== null && (int) $declared !== strlen($body)) {
        return null;
    }

    return $body;
};

$xml = static function (string $body): void {
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . $body;
};

$error = static function (int $status, string $code, string $message): void {
    http_response_code($status);
    header('Content-Type: application/xml');
    echo '<?xml version="1.0" encoding="UTF-8"?><Error><Code>' . $code . '</Code><Message>' . htmlspecialchars($message, ENT_XML1) . '</Message></Error>';
};

if (!is_dir($bucketDir)) {
    mkdir($bucketDir, 0700, true);
}

// Multipart: create upload.
if ($method === 'POST' && $key !== '' && array_key_exists('uploads', $query)) {
    $uploadId = bin2hex(random_bytes(16));
    mkdir($uploadsDir . '/' . $uploadId, 0700, true);
    $xml('<InitiateMultipartUploadResult><Bucket>' . htmlspecialchars($bucket, ENT_XML1) . '</Bucket><Key>' . htmlspecialchars($key, ENT_XML1) . '</Key><UploadId>' . $uploadId . '</UploadId></InitiateMultipartUploadResult>');

    return;
}

// Multipart: upload part.
if ($method === 'PUT' && isset($query['uploadId'], $query['partNumber'])) {
    $uploadId = preg_replace('/[^a-f0-9]/', '', (string) $query['uploadId']) ?? '';
    $dir = $uploadsDir . '/' . $uploadId;
    if ($uploadId === '' || !is_dir($dir)) {
        $error(404, 'NoSuchUpload', 'The specified upload does not exist.');

        return;
    }
    $body = $readBody();
    if ($body === null) {
        $error(400, 'IncompleteBody', 'The request body is shorter than Content-Length.');

        return;
    }
    file_put_contents($dir . '/' . str_pad((string) (int) $query['partNumber'], 6, '0', STR_PAD_LEFT), $body);
    header('ETag: "' . md5($body) . '"');

    return;
}

// Multipart: complete.
if ($method === 'POST' && isset($query['uploadId'])) {
    $uploadId = preg_replace('/[^a-f0-9]/', '', (string) $query['uploadId']) ?? '';
    $dir = $uploadsDir . '/' . $uploadId;
    if ($uploadId === '' || !is_dir($dir)) {
        $error(404, 'NoSuchUpload', 'The specified upload does not exist.');

        return;
    }
    $requested = simplexml_load_string((string) file_get_contents('php://input'));
    $numbers = [];
    if ($requested !== false) {
        foreach ($requested->Part ?? [] as $part) {
            $numbers[] = (int) $part->PartNumber;
        }
    }
    sort($numbers);
    [$dataPath, $metaPath] = $paths($bucketDir, $key);
    $out = fopen($dataPath, 'wb');
    if ($out === false) {
        $error(500, 'InternalError', 'Could not write the object.');

        return;
    }
    $total = 0;
    foreach ($numbers as $number) {
        $partPath = $dir . '/' . str_pad((string) $number, 6, '0', STR_PAD_LEFT);
        if (!is_file($partPath)) {
            fclose($out);
            $error(400, 'InvalidPart', 'One or more of the specified parts could not be found.');

            return;
        }
        $bytes = (string) file_get_contents($partPath);
        fwrite($out, $bytes);
        $total += strlen($bytes);
    }
    fclose($out);
    $etag = md5((string) file_get_contents($dataPath)) . '-' . count($numbers);
    file_put_contents($metaPath, json_encode(['key' => $key, 'contentType' => 'application/octet-stream', 'etag' => $etag], JSON_THROW_ON_ERROR));
    $dirItems = glob($dir . '/*') ?: [];
    array_map('unlink', $dirItems);
    rmdir($dir);
    $xml('<CompleteMultipartUploadResult><Key>' . htmlspecialchars($key, ENT_XML1) . '</Key><ETag>"' . $etag . '"</ETag></CompleteMultipartUploadResult>');

    return;
}

// List objects (ListObjectsV2) on the bucket.
if ($method === 'GET' && $key === '' && ($query['list-type'] ?? '') === '2') {
    $prefix = (string) ($query['prefix'] ?? '');
    $contents = '';
    foreach (glob($bucketDir . '/*.json') ?: [] as $metaFile) {
        $meta = json_decode((string) file_get_contents($metaFile), true);
        if (!is_array($meta) || !str_starts_with((string) $meta['key'], $prefix)) {
            continue;
        }
        $bin = substr($metaFile, 0, -5) . '.bin';
        clearstatcache(true, $bin);
        $size = (int) filesize($bin);
        $modified = gmdate('Y-m-d\TH:i:s.000\Z', (int) (filemtime($bin) ?: time()));
        $contents .= '<Contents><Key>' . htmlspecialchars((string) $meta['key'], ENT_XML1) . '</Key><Size>' . $size . '</Size><LastModified>' . $modified . '</LastModified><ETag>"' . $meta['etag'] . '"</ETag></Contents>';
    }
    $xml('<ListBucketResult><Name>' . htmlspecialchars($bucket, ENT_XML1) . '</Name><Prefix>' . htmlspecialchars($prefix, ENT_XML1) . '</Prefix><IsTruncated>false</IsTruncated>' . $contents . '</ListBucketResult>');

    return;
}

if ($key === '') {
    $error(400, 'InvalidRequest', 'Unsupported bucket request.');

    return;
}

[$dataPath, $metaPath] = $paths($bucketDir, $key);

if ($method === 'PUT') {
    $body = $readBody();
    if ($body === null) {
        $error(400, 'IncompleteBody', 'The request body is shorter than Content-Length.');

        return;
    }
    $contentType = (string) ($_SERVER['CONTENT_TYPE'] ?? 'application/octet-stream');
    $etag = md5($body);
    file_put_contents($dataPath, $body);
    file_put_contents($metaPath, json_encode(['key' => $key, 'contentType' => $contentType, 'etag' => $etag], JSON_THROW_ON_ERROR));
    header('ETag: "' . $etag . '"');

    return;
}

if ($method === 'DELETE') {
    @unlink($dataPath);
    @unlink($metaPath);
    http_response_code(204);

    return;
}

if ($method === 'GET' || $method === 'HEAD') {
    if (!is_file($dataPath) || !is_file($metaPath)) {
        if ($method === 'HEAD') {
            http_response_code(404);

            return;
        }
        $error(404, 'NoSuchKey', 'The specified key does not exist.');

        return;
    }
    $meta = json_decode((string) file_get_contents($metaPath), true);
    $data = (string) file_get_contents($dataPath);
    $size = strlen($data);
    header('ETag: "' . $meta['etag'] . '"');
    header('Content-Type: ' . $meta['contentType']);
    header('Accept-Ranges: bytes');
    $range = (string) ($_SERVER['HTTP_RANGE'] ?? '');
    if ($method === 'GET' && preg_match('/^bytes=(\d+)-(\d*)$/', $range, $m) === 1) {
        $start = (int) $m[1];
        $end = $m[2] === '' ? $size - 1 : min((int) $m[2], $size - 1);
        if ($start > $end) {
            $error(416, 'InvalidRange', 'The requested range is not satisfiable.');

            return;
        }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
        header('Content-Length: ' . ($end - $start + 1));
        echo substr($data, $start, $end - $start + 1);

        return;
    }
    header('Content-Length: ' . $size);
    if ($method === 'GET') {
        echo $data;
    }

    return;
}

$error(405, 'MethodNotAllowed', 'Unsupported method.');
