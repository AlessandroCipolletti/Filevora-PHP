<?php

declare(strict_types=1);

namespace Filevora\Storage;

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

    public function getObject(string $key): string
    {
        return $this->request('GET', $key);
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
        $body = '';
        foreach ($keys as $key) {
            $body .= $this->getObject($key);
        }

        return $this->putObject($destKey, $body, $contentType);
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

    /** @return array{0:string,1:array<string,string>} */
    private function raw(string $method, string $key, string $body = '', array $headers = [], array $query = []): array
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
            $canonicalUri = '/' . $bucket . ($encodedKey !== '' ? '/' . $encodedKey : '');
            $urlHost = $host . ($port ? ':' . $port : '');
        } else {
            $canonicalUri = '/' . ($encodedKey !== '' ? $encodedKey : '');
            $urlHost = $bucket . '.' . $host . ($port ? ':' . $port : '');
        }
        $amzDate = gmdate('Ymd\THis\Z');
        $date = gmdate('Ymd');
        $payloadHash = hash('sha256', $body);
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
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_POSTFIELDS => $method === 'GET' || $method === 'HEAD' ? null : $body,
            CURLOPT_NOBODY => $method === 'HEAD',
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw \Filevora\fail('STORAGE_UNAVAILABLE', ['message' => 'Object storage is unavailable.', 'context' => ['curl' => $err]]);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);
        $headerText = substr((string) $raw, 0, $headerSize);
        $respBody = substr((string) $raw, $headerSize);
        if ($status >= 400) {
            throw \Filevora\fail('STORAGE_UNAVAILABLE', [
                'message' => 'Object storage is unavailable.',
                'context' => ['httpStatus' => $status],
            ]);
        }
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
