<?php

declare(strict_types=1);

namespace Filevora\Remote;

/** Remote URL policy and download. Private and metadata addresses are rejected. */
final class Remote
{
    /** @param array<string, mixed> $remote */
    public static function assertUrl(string $url, array $remote, bool $allowPrivateOnFirstHop = true): array
    {
        $parts = parse_url($url);
        if ($parts === false || empty($parts['scheme']) || empty($parts['host'])) {
            throw \Filevora\fail('REMOTE_URL_SCHEME');
        }
        $scheme = strtolower((string) $parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw \Filevora\fail('REMOTE_URL_SCHEME');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw \Filevora\fail('REMOTE_URL_CREDENTIALS');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $allowed = $remote['allowedPorts'] ?? [80, 443];
        if (!in_array($port, $allowed, true)) {
            throw \Filevora\fail('REMOTE_URL_PORT');
        }
        $host = strtolower((string) $parts['host']);
        if (self::isMetadataHost($host)) {
            throw \Filevora\fail('REMOTE_URL_BLOCKED');
        }
        $deny = array_map('strtolower', $remote['denyHosts'] ?? []);
        $allow = array_map('strtolower', $remote['allowHosts'] ?? []);
        if (in_array($host, $deny, true) || ($allow !== [] && !in_array($host, $allow, true))) {
            throw \Filevora\fail('REMOTE_URL_HOST');
        }
        $ips = self::resolve($host);
        if ($ips === []) {
            throw \Filevora\fail('REMOTE_URL_BLOCKED');
        }
        foreach ($ips as $ip) {
            if (self::blocked($ip, $allowPrivateOnFirstHop && (bool) ($remote['allowPrivate'] ?? false))) {
                throw \Filevora\fail('REMOTE_URL_BLOCKED');
            }
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ips' => $ips];
    }

    /**
     * Streams the response body into $dest. The byte cap is enforced while the
     * transfer runs, so an oversized response is aborted instead of stored.
     *
     * @param array<string, mixed> $remote
     * @param ?callable(int, ?int): void $onProgress
     * @return array{bytes:int,sha256:string,mime:?string,filename:string}
     */
    public static function download(string $url, array $remote, string $dest, ?callable $onProgress = null): array
    {
        if (!function_exists('curl_init')) {
            throw \Filevora\fail('REMOTE_URL_BLOCKED', ['message' => 'Remote import requires the curl extension.']);
        }
        $max = (int) ($remote['maxBytes'] ?? 104857600);
        $redirects = (int) ($remote['maxRedirects'] ?? 3);
        $timeout = max(1, (int) ceil(((int) ($remote['timeoutMs'] ?? 120000)) / 1000));
        $connect = max(1, (int) ceil(((int) ($remote['connectTimeoutMs'] ?? 10000)) / 1000));
        $current = $url;
        $first = true;
        for ($hop = 0; $hop <= $redirects; $hop++) {
            $checked = self::assertUrl($current, $remote, $first);
            $first = false;
            $fh = @fopen($dest, 'wb');
            if ($fh === false) {
                throw \Filevora\fail('STORAGE_UNAVAILABLE');
            }
            $headerText = '';
            $contentLength = null;
            $written = 0;
            $lastReported = 0;
            $tooLarge = false;
            $ctx = hash_init('sha256');
            $ch = curl_init($current);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => $connect,
                CURLOPT_TIMEOUT => $timeout,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_USERAGENT => 'Filevora',
                CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$headerText, &$contentLength): int {
                    $headerText .= $line;
                    if (preg_match('/^content-length:\s*(\d+)/i', $line, $lenMatch)) {
                        $len = (int) $lenMatch[1];
                        $contentLength = $len > 0 ? $len : null;
                    }

                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use ($fh, $max, &$written, &$lastReported, &$contentLength, &$tooLarge, $ctx, $onProgress): int {
                    $written += strlen($chunk);
                    if ($written > $max) {
                        $tooLarge = true;

                        return 0;
                    }
                    hash_update($ctx, $chunk);
                    fwrite($fh, $chunk);
                    if ($onProgress !== null && ($written - $lastReported >= 65536 || ($contentLength !== null && $written >= $contentLength))) {
                        $lastReported = $written;
                        $onProgress($written, $contentLength);
                    }

                    return strlen($chunk);
                },
            ]);
            if (isset($checked['ips'][0])) {
                curl_setopt($ch, CURLOPT_RESOLVE, [$checked['host'] . ':' . $checked['port'] . ':' . $checked['ips'][0]]);
            }
            $ok = curl_exec($ch);
            $errno = curl_errno($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            fclose($fh);
            if ($tooLarge) {
                @unlink($dest);
                throw \Filevora\fail('FILE_TOO_LARGE');
            }
            if ($ok === false) {
                @unlink($dest);
                if ($errno === CURLE_OPERATION_TIMEDOUT) {
                    throw \Filevora\fail('REMOTE_URL_TIMEOUT');
                }

                throw \Filevora\fail('REMOTE_URL_BLOCKED');
            }
            if ($status >= 300 && $status < 400) {
                if ($hop === $redirects || !preg_match('/^location:\s*(\S+)/im', $headerText, $match)) {
                    @unlink($dest);

                    throw \Filevora\fail('REMOTE_URL_REDIRECT');
                }
                $next = trim($match[1]);
                if (str_starts_with($next, '/')) {
                    $parts = parse_url($current);
                    $next = $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') . $next;
                }
                $current = $next;
                continue;
            }
            if ($status !== 200) {
                @unlink($dest);

                throw \Filevora\fail('REMOTE_URL_BLOCKED');
            }
            $name = basename((string) (parse_url($url, PHP_URL_PATH) ?? ''));
            if ($name === '' || $name === '/' || $name === '.') {
                $name = 'remote';
            }
            $head = (string) file_get_contents($dest, false, null, 0, 64);

            return [
                'bytes' => $written,
                'sha256' => hash_final($ctx),
                'mime' => \Filevora\Mime::sniff($head),
                'filename' => $name,
            ];
        }
        @unlink($dest);

        throw \Filevora\fail('REMOTE_URL_REDIRECT');
    }

    /** @return list<string> */
    private static function resolve(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }
        $ips = [];
        if (function_exists('dns_get_record')) {
            $records = @dns_get_record($host, DNS_A + DNS_AAAA);
            if (is_array($records)) {
                foreach ($records as $record) {
                    if (!empty($record['ip'])) {
                        $ips[] = $record['ip'];
                    }
                    if (!empty($record['ipv6'])) {
                        $ips[] = $record['ipv6'];
                    }
                }
            }
        }
        if ($ips === []) {
            $v4 = @gethostbynamel($host);
            if (is_array($v4)) {
                $ips = $v4;
            }
        }

        return array_values(array_unique($ips));
    }

    private static function isMetadataHost(string $host): bool
    {
        return in_array($host, ['metadata.google.internal', 'metadata.google.com', 'metadata.goog', 'instance-data'], true);
    }

    public static function blocked(string $ip, bool $allowPrivate): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            if ($long === false) {
                return true;
            }
            $match = static function (string $cidr) use ($long): bool {
                [$net, $bits] = explode('/', $cidr);
                $bits = (int) $bits;
                $network = ip2long($net);
                if ($network === false) {
                    return false;
                }
                $mask = $bits === 0 ? 0 : (-1 << (32 - $bits));

                return ($long & $mask) === ($network & $mask);
            };
            $hard = ['169.254.169.254/32', '169.254.170.2/32', '100.100.100.200/32', '224.0.0.0/4', '240.0.0.0/4'];
            foreach ($hard as $cidr) {
                if ($match($cidr)) {
                    return true;
                }
            }
            if ($ip === '255.255.255.255') {
                return true;
            }
            $soft = ['0.0.0.0/8', '127.0.0.0/8', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '169.254.0.0/16'];
            foreach ($soft as $cidr) {
                if ($match($cidr)) {
                    return !$allowPrivate;
                }
            }

            return false;
        }
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return true;
        }
        $hex = bin2hex($packed);
        if ($hex === '00000000000000000000000000000000' || $hex === '00000000000000000000000000000001') {
            return !$allowPrivate;
        }
        if (str_starts_with($hex, 'fe8') || str_starts_with($hex, 'fe9') || str_starts_with($hex, 'fea') || str_starts_with($hex, 'feb')) {
            return !$allowPrivate;
        }
        $first = hexdec(substr($hex, 0, 2));
        if (($first & 0xfe) === 0xfc) {
            return !$allowPrivate;
        }
        if ($first === 0xff) {
            return true;
        }
        if (str_starts_with($hex, '00000000000000000000ffff')) {
            $v4 = inet_ntop(substr($packed, 12));

            return $v4 !== false && self::blocked($v4, $allowPrivate);
        }

        return false;
    }
}
