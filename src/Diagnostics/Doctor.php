<?php

declare(strict_types=1);

namespace Filevora\Diagnostics;

use Filevora\Presets\Presets;
use Filevora\Processors\Media;
use Filevora\Server\FileService;
use Filevora\Support;

final class Doctor
{
    public function __construct(private FileService $files)
    {
    }

    /** @return array{ok:bool,version:string,metadataExportVersion:int,checks:list<array<string,mixed>>} */
    public function report(): array
    {
        $checks = [];
        $php = version_compare(PHP_VERSION, '8.2.0', '>=');
        $checks[] = $this->check('php', true, $php ? 'pass' : 'fail', $php ? 'PHP ' . PHP_VERSION : 'PHP 8.2 or newer is required.', $php ? null : 'DOCTOR_PHP');
        $checks[] = $this->check('config', true, 'pass', 'Configuration resolved.', null);
        $mode = $this->files->config['metadata']['mode'];
        $checks[] = $this->check('mode', true, 'pass', 'Metadata mode is ' . $mode . '.', null);
        $storageOk = $this->storageRoundtrip();
        $checks[] = $this->check('storage', true, $storageOk ? 'pass' : 'fail', $storageOk ? 'Storage read and write succeeded.' : 'Storage round-trip failed.', $storageOk ? null : 'DOCTOR_STORAGE_ROUNDTRIP');
        $meta = $this->metadata();
        $checks[] = $this->check('metadata', true, $meta ? 'pass' : 'fail', $meta ? 'Metadata is reachable.' : 'The database is unreachable.', $meta ? null : 'DOCTOR_DATABASE_UNREACHABLE');
        $checks[] = $this->redis();
        $checks[] = $this->deliveryCache();
        $ffmpeg = (string) $this->files->config['processing']['ffmpegPath'];
        $ffprobe = (string) $this->files->config['processing']['ffprobePath'];
        $ffmpegOk = Media::available($ffmpeg);
        $checks[] = $this->check('ffmpeg', false, $ffmpegOk ? 'pass' : 'fail', $ffmpegOk ? 'ffmpeg is available.' : 'ffmpeg was not found.', $ffmpegOk ? null : 'DOCTOR_FFMPEG_MISSING');
        $probeOk = Media::available($ffprobe);
        $checks[] = $this->check('ffprobe', false, $probeOk ? 'pass' : 'fail', $probeOk ? 'ffprobe is available.' : 'ffprobe was not found.', $probeOk ? null : 'DOCTOR_FFPROBE_MISSING');
        $webp = $ffmpegOk && Media::hasWebpEncoder($ffmpeg);
        $checks[] = $this->check('ffmpeg-webp', false, $webp ? 'pass' : 'warn', $webp ? 'libwebp encoder is listed.' : 'ffmpeg has no libwebp encoder. Posters are encoded with GD or Imagick.', $webp ? null : 'DOCTOR_FFMPEG_WEBP');
        $pdf = Media::available('pdftoppm');
        $checks[] = $this->check('pdftoppm', false, $pdf ? 'pass' : 'warn', $pdf ? 'pdftoppm is available.' : 'pdftoppm is missing. PDF page images will fail.', $pdf ? null : 'DOCTOR_PDFTOPPM_MISSING');
        $office = Media::available('soffice');
        $checks[] = $this->check('libreoffice', false, $office ? 'pass' : 'warn', $office ? 'soffice is available.' : 'LibreOffice is missing. Office conversion will fail.', $office ? null : 'DOCTOR_LIBREOFFICE_MISSING');
        $checks[] = $this->scanner();
        $hook = $this->files->config['webhooks']['url'] ?? null;
        if ($hook) {
            $secret = $this->files->config['webhooks']['secret'] ?? '';
            $checks[] = $this->check('webhook', false, $secret !== '' ? 'pass' : 'fail', $secret !== '' ? 'Webhook URL and secret are set.' : 'FILEVORA_WEBHOOK_SECRET is missing.', $secret !== '' ? null : 'DOCTOR_WEBHOOK_SECRET');
        } else {
            $checks[] = $this->check('webhook', false, 'pass', 'No webhook URL is configured.', null);
        }
        $private = ($this->files->config['defaults']['visibility'] ?? 'private') !== 'public';
        $signed = ($this->files->config['signingSecrets'] ?? []) !== [];
        $checks[] = $this->check('signing', false, (!$private || $signed) ? 'pass' : 'warn', $signed ? 'A signing secret is set.' : 'Private delivery has no FILEVORA_SIGNING_SECRET. Non-production uses the built-in test secret.', (!$private || $signed) ? null : 'DOCTOR_SIGNING_SECRET');
        $names = array_map(static fn ($preset) => $preset['name'], Presets::summaries($this->files->config['presets']));
        $checks[] = $this->check('presets', false, 'pass', 'Default preset ' . $this->files->config['defaults']['preset'] . ', thumbnail width ' . $this->files->config['defaults']['thumbnailWidth'] . '. Presets: ' . implode(', ', $names) . '.', null);
        $described = $this->files->config['metadata']['mode'] === 'stored' && $this->files->config['gemini']['apiKey'] !== '';
        $checks[] = $this->check('descriptions', false, $described ? 'pass' : 'warn', $described ? 'Descriptions use ' . $this->files->config['gemini']['model'] . ' and ' . $this->files->config['gemini']['embeddingModel'] . '.' : 'Descriptions are off until stored mode and FILEVORA_GEMINI_API_KEY are set.', $described ? null : 'DESCRIPTION_NOT_CONFIGURED');
        $ok = true;
        foreach ($checks as $check) {
            if ($check['required'] && $check['status'] !== 'pass') {
                $ok = false;
            }
        }

        return [
            'ok' => $ok,
            'version' => Support::VERSION,
            'metadataExportVersion' => Support::METADATA_EXPORT_VERSION,
            'checks' => $checks,
        ];
    }

    /** @return array<string, mixed> */
    private function check(string $id, bool $required, string $status, string $message, ?string $code): array
    {
        return [
            'id' => $id,
            'status' => $status,
            'required' => $required,
            'message' => $message,
            'code' => $code,
        ];
    }

    /** @return array<string, mixed> */
    private function scanner(): array
    {
        $scanner = $this->files->config['safety']['scanner'] ?? null;
        if (!is_array($scanner) || ($scanner['driver'] ?? '') !== 'clamav') {
            return $this->check('scanner', false, 'pass', 'Malware scanning is not configured.', null);
        }
        $host = (string) ($scanner['host'] ?? '127.0.0.1');
        $port = (int) ($scanner['port'] ?? 3310);
        $socket = @fsockopen($host, $port, $errno, $err, 0.8);
        $open = $socket !== false;
        if ($socket !== false) {
            fclose($socket);
        }

        return $this->check(
            'scanner',
            false,
            $open ? 'pass' : 'fail',
            $open ? 'ClamAV accepts connections at ' . $host . ':' . $port . '.' : 'ClamAV did not accept a connection at ' . $host . ':' . $port . '.',
            $open ? null : 'DOCTOR_SCANNER_UNREACHABLE',
        );
    }

    private function storageRoundtrip(): bool
    {
        try {
            $key = '.filevora/doctor-' . bin2hex(random_bytes(4)) . '.txt';
            $this->files->storage()->putObject($key, 'ok', 'text/plain');
            $body = $this->files->storage()->getObject($key);
            $this->files->storage()->deleteObject($key);

            return $body === 'ok';
        } catch (\Throwable) {
            return false;
        }
    }

    private function metadata(): bool
    {
        if ($this->files->config['metadata']['mode'] === 'lite') {
            return true;
        }
        try {
            $this->files->store()->migrate();

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function redis(): array
    {
        $url = (string) ($this->files->config['queue']['redisUrl'] ?? '');
        if ($url === '') {
            return $this->check('redis', false, 'warn', 'REDIS_URL is unset. The worker uses the local filesystem queue.', 'DOCTOR_REDIS_UNSET');
        }
        $parts = parse_url($url);
        $host = $parts['host'] ?? '127.0.0.1';
        $port = (int) ($parts['port'] ?? 6379);
        $socket = @fsockopen($host, $port, $errno, $err, 2.0);
        if ($socket === false) {
            return $this->check('redis', true, 'fail', 'Redis did not answer.', 'DOCTOR_REDIS_UNREACHABLE');
        }
        fwrite($socket, "*1\r\n$4\r\nPING\r\n");
        $line = fgets($socket);
        fclose($socket);
        $ok = is_string($line) && str_contains($line, 'PONG');

        return $this->check('redis', true, $ok ? 'pass' : 'fail', $ok ? 'Redis answered PONG.' : 'Redis did not answer PONG.', $ok ? null : 'DOCTOR_REDIS_UNREACHABLE');
    }

    /** @return array<string, mixed> */
    private function deliveryCache(): array
    {
        $enabled = (bool) ($this->files->config['delivery']['urlCacheEnabled'] ?? true);
        $redis = (string) ($this->files->config['queue']['redisUrl'] ?? '') !== '';
        $active = $enabled && $redis;

        return $this->check(
            'delivery-url-cache',
            false,
            'pass',
            $active ? 'Delivery URL cache uses Redis under filevora:delivery:.' : 'Delivery URL cache is off.',
            null,
        );
    }
}
