<?php

declare(strict_types=1);

namespace Filevora\Storage;

use GuzzleHttp\Psr7\Stream;
use Psr\Http\Message\StreamInterface;

/**
 * S3-compatible storage using AWS Signature Version 4 over HTTP.
 * Credentials come from the resolved config. Nothing is logged.
 */
final class S3Storage implements Storage
{
    public function __construct(private array $s3)
    {
        if (!function_exists('curl_init')) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'S3 storage requires the curl extension.']);
        }
    }

    public function capabilities(): array
    {
        return [
            'driver' => 's3',
            'multipart' => true,
            'presignedUpload' => true,
            'presignedDownload' => true,
            'rangeReads' => true,
        ];
    }

    public function putObject(string $key, string $body, ?string $contentType = null): array
    {
        $this->request('PUT', $key, $body, ['content-type' => $contentType ?: 'application/octet-stream']);
        $sum = hash('sha256', $body);

        return ['key' => $key, 'bytes' => strlen($body), 'etag' => $sum, 'checksum' => $sum];
    }

    public function putObjectFile(string $key, string $path, string $contentType): array
    {
        $this->raw('PUT', $key, '', ['content-type' => $contentType ?: 'application/octet-stream'], [], $path);
        $sum = hash_file('sha256', $path);

        return ['key' => $key, 'bytes' => (int) filesize($path), 'etag' => $sum, 'checksum' => $sum];
    }

    public function putObjectStream(string $key, StreamInterface $stream, string $contentType): array
    {
        $tmp = $this->tempFile();
        try {
            $out = fopen($tmp, 'wb');
            if ($out === false) {
                throw \Filevora\fail('STORAGE_UNAVAILABLE');
            }
            Streams::copy($stream, $out);
            fclose($out);

            return $this->putObjectFile($key, $tmp, $contentType);
        } finally {
            @unlink($tmp);
        }
    }

    public function getObject(string $key): string
    {
        return $this->request('GET', $key);
    }

    public function getObjectToFile(string $key, string $path): int
    {
        try {
            $this->raw('GET', $key, '', [], [], null, $path);
        } catch (\Throwable $error) {
            @unlink($path);

            throw $error;
        }

        return (int) filesize($path);
    }

    /**
     * Downloads the object to a temp file and streams it from there. The temp file
     * is unlinked as soon as it is open. On POSIX the handle keeps the data.
     */
    public function openRead(string $key): StreamInterface
    {
        $tmp = $this->tempFile();
        $this->getObjectToFile($key, $tmp);

        return $this->openAndForget($tmp);
    }

    /** Downloads exactly the requested byte range with an HTTP Range header. */
    public function openRange(string $key, int $start, int $length): StreamInterface
    {
        $tmp = $this->tempFile();
        try {
            $this->raw('GET', $key, '', ['range' => 'bytes=' . $start . '-' . ($start + $length - 1)], [], null, $tmp);
        } catch (\Throwable $error) {
            @unlink($tmp);

            throw $error;
        }

        return $this->openAndForget($tmp);
    }

    private function openAndForget(string $path): StreamInterface
    {
        $fh = @fopen($path, 'rb');
        @unlink($path);
        if ($fh === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return new Stream($fh);
    }

    private function tempFile(): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'fvs3');
        if ($tmp === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return $tmp;
    }

    public function headObject(string $key): ?array
    {
        try {
            [, $headers] = $this->raw('HEAD', $key);
        } catch (\Filevora\Errors\FileSdkError $error) {
            if (($error->context['httpStatus'] ?? null) === 404) {
                return null;
            }
            throw $error;
        }
        $len = (int) ($headers['content-length'] ?? 0);

        return [
            'key' => $key,
            'bytes' => $len,
            'etag' => $headers['etag'] ?? null,
            'contentType' => $headers['content-type'] ?? null,
        ];
    }

    public function deleteObject(string $key): void
    {
        $this->request('DELETE', $key);
    }

    public function getObjectRange(string $key, int $start, int $end): string
    {
        return $this->request('GET', $key, '', ['range' => 'bytes=' . $start . '-' . $end]);
    }

    public function list(string $prefix): array
    {
        $out = [];
        $token = null;
        do {
            $query = ['list-type' => '2', 'prefix' => $prefix];
            if ($token) {
                $query['continuation-token'] = $token;
            }
            $xml = $this->request('GET', '', '', [], $query);
            $doc = @simplexml_load_string($xml);
            if ($doc === false) {
                break;
            }
            foreach ($doc->Contents ?? [] as $item) {
                $key = (string) $item->Key;
                if (!str_starts_with($key, $prefix)) {
                    continue;
                }
                $out[] = [
                    'key' => $key,
                    'bytes' => (int) $item->Size,
                    'modifiedAt' => (string) $item->LastModified,
                ];
            }
            $token = isset($doc->NextContinuationToken) ? (string) $doc->NextContinuationToken : null;
            $truncated = ((string) ($doc->IsTruncated ?? 'false')) === 'true';
        } while ($truncated && $token);

        return $out;
    }

    public function localPath(string $key): ?string
    {
        return null;
    }

    public function concat(array $keys, string $destKey, string $contentType): array
    {
        $tmp = $this->tempFile();
        try {
            $out = fopen($tmp, 'wb');
            if ($out === false) {
                throw \Filevora\fail('STORAGE_UNAVAILABLE');
            }
            foreach ($keys as $key) {
                $in = $this->openRead($key);
                Streams::copy($in, $out);
                $in->close();
            }
            fclose($out);

            return $this->putObjectFile($destKey, $tmp, $contentType);
        } finally {
            @unlink($tmp);
        }
    }

    public function close(): void
    {
    }

    /** @return array{key:string,uploadId:string} */
    public function createMultipartUpload(string $key, string $contentType): array
    {
        $xml = $this->request('POST', $key, '', ['content-type' => $contentType], ['uploads' => '']);
        $doc = @simplexml_load_string($xml);
        $id = $doc ? (string) $doc->UploadId : '';
        if ($id === '') {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }

        return ['key' => $key, 'uploadId' => $id];
    }

    /** @param list<array{partNumber:int,etag:string}> $parts */
    public function completeMultipartUpload(string $key, string $uploadId, array $parts): array
    {
        $xml = '<CompleteMultipartUpload>';
        foreach ($parts as $part) {
            $xml .= '<Part><PartNumber>' . (int) $part['partNumber'] . '</PartNumber><ETag>' . htmlspecialchars($part['etag'], ENT_XML1) . '</ETag></Part>';
        }
        $xml .= '</CompleteMultipartUpload>';
        $this->request('POST', $key, $xml, ['content-type' => 'application/xml'], ['uploadId' => $uploadId]);
        $head = $this->headObject($key);

        return ['key' => $key, 'bytes' => $head['bytes'] ?? 0, 'etag' => (string) ($head['etag'] ?? ''), 'checksum' => null];
    }

    /** @return array{url:string,headers:array<string,string>,expiresAt:string} */
    public function signPut(string $key, string $contentType, int $contentLength, int $expires): array
    {
        $url = $this->presign('PUT', $key, $expires, ['content-type' => $contentType]);

        return [
            'url' => $url,
            'headers' => ['content-type' => $contentType],
            'expiresAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() + $expires),
        ];
    }

    /** @return array{url:string,headers:array<string,string>,expiresAt:string} */
    public function signPart(string $key, string $uploadId, int $partNumber, int $expires): array
    {
        $url = $this->presign('PUT', $key, $expires, [], [
            'partNumber' => (string) $partNumber,
            'uploadId' => $uploadId,
        ]);

        return ['url' => $url, 'headers' => [], 'expiresAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() + $expires)];
    }

    /** @return array{url:string,headers:array<string,string>,expiresAt:string} */
    public function signDownload(string $key, int $expires, ?string $fileName, ?string $contentType): array
    {
        $query = [];
        if ($contentType) {
            $query['response-content-type'] = $contentType;
        }
        if ($fileName) {
            $query['response-content-disposition'] = 'attachment; filename="' . $fileName . '"';
        }
        $url = $this->presign('GET', $key, $expires, [], $query);

        return ['url' => $url, 'headers' => [], 'expiresAt' => gmdate('Y-m-d\TH:i:s.000\Z', time() + $expires)];
    }

    private function request(string $method, string $key, string $body = '', array $headers = [], array $query = []): string
    {
        [$body] = $this->raw($method, $key, $body, $headers, $query);

        return $body;
    }

    /**
     * Signs and sends one request. A file path in $uploadPath streams the request
     * body from disk. A file path in $downloadPath streams the response body to disk.
     * Otherwise the response body is returned as a string.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $query
     * @return array{0:string,1:array<string,string>}
     */
    private function raw(string $method, string $key, string $body = '', array $headers = [], array $query = [], ?string $uploadPath = null, ?string $downloadPath = null): array
    {
        $endpoint = rtrim((string) ($this->s3['endpoint'] ?? ''), '/');
        $bucket = (string) $this->s3['bucket'];
        $region = (string) ($this->s3['region'] ?? 'us-east-1');
        $pathStyle = (bool) ($this->s3['forcePathStyle'] ?? ($endpoint !== ''));
        if ($endpoint === '') {
            $endpoint = 'https://s3.' . $region . '.amazonaws.com';
        }
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $scheme = (string) (parse_url($endpoint, PHP_URL_SCHEME) ?: 'https');
        $port = parse_url($endpoint, PHP_URL_PORT);
        $encodedKey = $key === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $key)));
        if ($pathStyle) {
            $canonicalUri = '/' . $bucket . ($key === '' ? '' : '/' . $encodedKey);
            $urlHost = $host . ($port ? ':' . $port : '');
        } else {
            $canonicalUri = '/' . $encodedKey;
            $urlHost = $bucket . '.' . $host . ($port ? ':' . $port : '');
        }
        $amzDate = gmdate('Ymd\THis\Z');
        $date = gmdate('Ymd');
        $payloadHash = $uploadPath !== null ? hash_file('sha256', $uploadPath) : hash('sha256', $body);
        $signedHeaders = ['host' => $urlHost, 'x-amz-content-sha256' => $payloadHash, 'x-amz-date' => $amzDate];
        if (!empty($this->s3['sessionToken'])) {
            $signedHeaders['x-amz-security-token'] = (string) $this->s3['sessionToken'];
        }
        foreach ($headers as $name => $value) {
            $signedHeaders[strtolower($name)] = $value;
        }
        ksort($signedHeaders);
        ksort($query);
        $canonicalQuery = [];
        foreach ($query as $name => $value) {
            $canonicalQuery[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        $canonicalHeaders = '';
        $names = [];
        foreach ($signedHeaders as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim((string) $value) . "\n";
            $names[] = $name;
        }
        $signedHeaderNames = implode(';', $names);
        $canonical = $method . "\n" . $canonicalUri . "\n" . implode('&', $canonicalQuery) . "\n" . $canonicalHeaders . "\n" . $signedHeaderNames . "\n" . $payloadHash;
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $signingKey = $this->signingKey($date, $region);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);
        $auth = 'AWS4-HMAC-SHA256 Credential=' . ($this->s3['accessKeyId'] ?? '') . '/' . $scope . ', SignedHeaders=' . $signedHeaderNames . ', Signature=' . $signature;
        $headerLines = ['Authorization: ' . $auth];
        foreach ($signedHeaders as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $url = $scheme . '://' . $urlHost . $canonicalUri;
        if ($canonicalQuery !== []) {
            $url .= '?' . implode('&', $canonicalQuery);
        }
        $sink = $downloadPath !== null ? @fopen($downloadPath, 'wb') : fopen('php://temp', 'w+b');
        if ($sink === false) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE');
        }
        $input = null;
        $headerText = '';
        $ch = curl_init($url);
        $options = [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_FILE => $sink,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headerText): int {
                $headerText .= $line;

                return strlen($line);
            },
            CURLOPT_NOBODY => $method === 'HEAD',
        ];
        if ($uploadPath !== null) {
            $input = @fopen($uploadPath, 'rb');
            if ($input === false) {
                curl_close($ch);
                fclose($sink);
                throw \Filevora\fail('STORAGE_UNAVAILABLE');
            }
            $options[CURLOPT_UPLOAD] = true;
            $options[CURLOPT_INFILE] = $input;
            $options[CURLOPT_INFILESIZE] = (int) filesize($uploadPath);
        } elseif ($method !== 'GET' && $method !== 'HEAD') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $options);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if (is_resource($input)) {
            fclose($input);
        }
        if ($ok === false || $status >= 400) {
            fclose($sink);
            if ($downloadPath !== null) {
                @unlink($downloadPath);
            }
            if ($ok === false) {
                throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Object storage is unavailable.', 'context' => ['curl' => $err]]);
            }

            throw \Filevora\fail('STORAGE_UNAVAILABLE', [
                'message' => 'Object storage is unavailable.',
                'context' => ['httpStatus' => $status],
            ]);
        }
        $respBody = '';
        if ($downloadPath === null) {
            rewind($sink);
            $respBody = (string) stream_get_contents($sink);
        }
        fclose($sink);
        $parsed = [];
        foreach (preg_split("/\r\n|\n|\r/", $headerText) ?: [] as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $parsed[strtolower(trim(substr($line, 0, $pos)))] = trim(substr($line, $pos + 1));
        }

        return [$respBody, $parsed];
    }

    /** @param array<string, string> $query */
    private function presign(string $method, string $key, int $expires, array $headers = [], array $query = []): string
    {
        $endpoint = rtrim((string) ($this->s3['endpoint'] ?? ''), '/');
        $bucket = (string) $this->s3['bucket'];
        $region = (string) ($this->s3['region'] ?? 'us-east-1');
        $pathStyle = (bool) ($this->s3['forcePathStyle'] ?? ($endpoint !== ''));
        if ($endpoint === '') {
            $endpoint = 'https://s3.' . $region . '.amazonaws.com';
        }
        $host = (string) parse_url($endpoint, PHP_URL_HOST);
        $scheme = (string) (parse_url($endpoint, PHP_URL_SCHEME) ?: 'https');
        $port = parse_url($endpoint, PHP_URL_PORT);
        $encodedKey = implode('/', array_map('rawurlencode', explode('/', $key)));
        if ($pathStyle) {
            $canonicalUri = '/' . $bucket . '/' . $encodedKey;
            $urlHost = $host . ($port ? ':' . $port : '');
        } else {
            $canonicalUri = '/' . $encodedKey;
            $urlHost = $bucket . '.' . $host . ($port ? ':' . $port : '');
        }
        $amzDate = gmdate('Ymd\THis\Z');
        $date = gmdate('Ymd');
        $scope = $date . '/' . $region . '/s3/aws4_request';
        $credential = ($this->s3['accessKeyId'] ?? '') . '/' . $scope;
        $query['X-Amz-Algorithm'] = 'AWS4-HMAC-SHA256';
        $query['X-Amz-Credential'] = $credential;
        $query['X-Amz-Date'] = $amzDate;
        $query['X-Amz-Expires'] = (string) $expires;
        $query['X-Amz-SignedHeaders'] = 'host';
        if (!empty($this->s3['sessionToken'])) {
            $query['X-Amz-Security-Token'] = (string) $this->s3['sessionToken'];
        }
        ksort($query);
        $canonicalQuery = [];
        foreach ($query as $name => $value) {
            $canonicalQuery[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
        }
        $canonical = $method . "\n" . $canonicalUri . "\n" . implode('&', $canonicalQuery) . "\n" . 'host:' . $urlHost . "\n\nhost\nUNSIGNED-PAYLOAD";
        $stringToSign = "AWS4-HMAC-SHA256\n" . $amzDate . "\n" . $scope . "\n" . hash('sha256', $canonical);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date, $region));
        $canonicalQuery[] = 'X-Amz-Signature=' . $signature;

        return $scheme . '://' . $urlHost . $canonicalUri . '?' . implode('&', $canonicalQuery);
    }

    private function signingKey(string $date, string $region): string
    {
        $secret = (string) ($this->s3['secretAccessKey'] ?? '');
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);

        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }
}
