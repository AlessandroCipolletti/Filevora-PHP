<?php

declare(strict_types=1);

namespace Filevora\Presets;

use Filevora\Mime;

/** Built-in preset catalog and custom preset checks. */
final class Presets
{
    /** @var list<string> */
    public const BUILT_IN_NAMES = [
        'media-library', 'web-optimized', 'thumbnail', 'avatar', 'og-image', 'hero', 'social-square',
        'video-480p', 'video-720p', 'video-1080p', 'video-preview', 'poster', 'thumbnails', 'sprites',
        'pdf-pages', 'pdf-text', 'pdf-cover',
        'audio-mp3', 'audio-aac', 'audio-loudnorm', 'audio-waveform', 'audio-describe',
        'office-pdf',
    ];

    /** @var list<string> */
    public const LISTED_IN_ERROR = [
        'media-library', 'web-optimized', 'thumbnail', 'avatar', 'og-image', 'hero', 'social-square',
        'video-480p', 'video-720p', 'video-1080p', 'video-preview', 'poster', 'thumbnails', 'sprites',
    ];

    /**
     * @param array<string, mixed> $custom
     * @return array<string, mixed>
     */
    public static function get(string $name, array $custom = []): array
    {
        if (isset($custom[$name]) && is_array($custom[$name])) {
            return $custom[$name];
        }
        $built = self::builtIn();

        return $built[$name] ?? [];
    }

    public static function known(string $name, array $custom = []): bool
    {
        return isset(self::builtIn()[$name]) || isset($custom[$name]);
    }

    /** @param array<string, mixed> $custom */
    public static function assertConfigured(string $name, array $custom = []): void
    {
        if (self::known($name, $custom)) {
            return;
        }
        throw \Filevora\fail('INVALID_CONFIG', [
            'message' => 'Preset "' . $name . '" is not built in or custom. Valid presets: ' . implode(', ', self::LISTED_IN_ERROR) . '.',
        ]);
    }

    public static function shouldQueue(string $preset, string $mime, array $custom = []): bool
    {
        $def = self::get($preset, $custom);
        if ($def === []) {
            return false;
        }
        if ($preset === 'web-optimized' || $preset === 'media-library') {
            return str_starts_with($mime, 'image/') || str_starts_with($mime, 'video/') || str_starts_with($mime, 'audio/');
        }
        $family = Mime::family($mime);
        $families = $def['families'] ?? [];

        return in_array($family, $families, true);
    }

    /** @return list<array{name:string,families:list<string>,delivery:string}> */
    public static function summaries(array $custom = []): array
    {
        $out = [];
        foreach (self::builtIn() as $name => $def) {
            $out[] = [
                'name' => $name,
                'families' => $def['families'],
                'delivery' => $def['delivery'],
            ];
        }
        foreach ($custom as $name => $def) {
            if (!is_array($def)) {
                continue;
            }
            $out[] = [
                'name' => (string) $name,
                'families' => array_values($def['families'] ?? [$def['family'] ?? 'image']),
                'delivery' => (string) ($def['delivery'] ?? 'transform'),
            ];
        }

        return $out;
    }

    /**
     * Validate FILEVORA_PRESETS / options.presets and return the normalized map.
     *
     * @param array<string, mixed> $presets
     * @return array<string, mixed>
     */
    public static function normalizeCustom(array $presets): array
    {
        $out = [];
        foreach ($presets as $name => $preset) {
            $name = (string) $name;
            if (!preg_match('/^[a-z][a-z0-9-]{0,40}$/', $name)) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'Custom presets are invalid: Use a lowercase preset name. (' . $name . ').',
                ]);
            }
            if (in_array($name, self::BUILT_IN_NAMES, true)) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'Custom preset "' . $name . '" uses a built-in name.',
                ]);
            }
            if (!is_array($preset)) {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Custom presets are invalid: expected an object (presets).']);
            }
            $family = (string) ($preset['family'] ?? '');
            if (!in_array($family, ['image', 'video', 'pdf', 'audio'], true)) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'Custom presets are invalid: Invalid enum value. Expected image | video | pdf | audio. (' . $name . ').',
                ]);
            }
            $ops = $preset['operations'] ?? [];
            if (!is_array($ops) || count($ops) < 1 || count($ops) > 8) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'Custom presets are invalid: operations length 1–8. (' . $name . ').',
                ]);
            }
            $frame = 0;
            $otherVideo = 0;
            $pages = 0;
            $remove = 0;
            $normalizedOps = [];
            foreach ($ops as $op) {
                if (!is_array($op) || !isset($op['op']) || !is_string($op['op'])) {
                    throw \Filevora\fail('INVALID_CONFIG', ['message' => 'Custom presets are invalid: each operation needs an op. (' . $name . ').']);
                }
                $prefix = explode('.', $op['op'])[0];
                if ($prefix !== $family) {
                    throw \Filevora\fail('INVALID_CONFIG', [
                        'message' => $op['op'] . ' does not belong in a ' . $family . ' preset.',
                    ]);
                }
                if (in_array($op['op'], ['video.poster', 'video.thumbnails', 'video.sprite'], true)) {
                    $frame++;
                } elseif ($family === 'video') {
                    $otherVideo++;
                }
                if ($op['op'] === 'pdf.pages') {
                    $pages++;
                }
                if ($op['op'] === 'pdf.removePages') {
                    $remove++;
                }
                $normalizedOps[] = $op;
            }
            if ($frame > 0 && $otherVideo > 0) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'Custom preset "' . $name . '" mixes frame stills with a video edit. Use one or the other.',
                ]);
            }
            if ($pages > 0 && $remove > 0) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'Custom preset "' . $name . '" mixes page images with page removal. Use one or the other.',
                ]);
            }
            $version = (string) ($preset['version'] ?? $name);
            if (!preg_match('/^[a-z0-9][a-z0-9_-]{0,40}$/', $version)) {
                throw \Filevora\fail('INVALID_CONFIG', [
                    'message' => 'Custom presets are invalid: Use a version name of letters, numbers, "_" or "-". (' . $name . ').',
                ]);
            }
            if ($version === 'original') {
                throw \Filevora\fail('INVALID_CONFIG', ['message' => 'A preset version cannot be named original.']);
            }
            $tool = $frame > 0 || $pages > 0 || self::opsAreTools($normalizedOps);
            $out[$name] = [
                'family' => $family,
                'families' => [$family],
                'version' => $version,
                'operations' => $normalizedOps,
                'delivery' => $tool ? 'versions' : 'transform',
            ];
        }

        return $out;
    }

    /** @param list<array<string, mixed>> $ops */
    private static function opsAreTools(array $ops): bool
    {
        foreach ($ops as $op) {
            if (!in_array($op['op'], ['pdf.text', 'office.toPdf', 'audio.transcode', 'audio.loudnorm', 'audio.waveform', 'audio.describe', 'video.poster', 'video.thumbnails', 'video.sprite', 'pdf.pages'], true)) {
                return false;
            }
        }

        return $ops !== [];
    }

    /** @return array<string, array<string, mixed>> */
    public static function builtIn(): array
    {
        return [
            'media-library' => ['families' => ['image', 'video', 'audio'], 'delivery' => 'legacy'],
            'web-optimized' => ['families' => ['image', 'video', 'audio'], 'delivery' => 'legacy'],
            'thumbnail' => self::image('thumbnail', [['op' => 'image.resize', 'fit' => 'contain', 'useThumbnailWidth' => true]]),
            'avatar' => self::image('avatar', [['op' => 'image.resize', 'width' => 512, 'height' => 512, 'fit' => 'cover']]),
            'og-image' => self::image('og', [['op' => 'image.resize', 'width' => 1200, 'height' => 630, 'fit' => 'cover']]),
            'hero' => self::image('hero', [['op' => 'image.resize', 'width' => 1920, 'fit' => 'contain']]),
            'social-square' => self::image('square', [['op' => 'image.resize', 'width' => 1080, 'height' => 1080, 'fit' => 'cover']]),
            'video-480p' => self::video('480p', [['op' => 'video.resize', 'height' => 480]]),
            'video-720p' => self::video('720p', [['op' => 'video.resize', 'height' => 720]]),
            'video-1080p' => self::video('1080p', [['op' => 'video.resize', 'height' => 1080]]),
            'video-preview' => self::video('preview', [
                ['op' => 'video.trim', 'startMs' => 0, 'endMs' => 5000],
                ['op' => 'video.resize', 'height' => 480],
            ]),
            'poster' => ['families' => ['video'], 'delivery' => 'versions', 'versions' => [
                ['name' => 'poster', 'ops' => [['op' => 'video.poster', 'atMs' => 0, 'width' => 1280]]],
            ]],
            'thumbnails' => ['families' => ['video'], 'delivery' => 'versions', 'versions' => [
                ['name' => 'thumb', 'ops' => [['op' => 'video.thumbnails', 'count' => 4, 'width' => 160]]],
            ]],
            'sprites' => ['families' => ['video'], 'delivery' => 'versions', 'versions' => [
                ['name' => 'sprite', 'ops' => [['op' => 'video.sprite', 'columns' => 4, 'rows' => 2, 'cellWidth' => 80]]],
            ]],
            'pdf-pages' => ['families' => ['pdf'], 'delivery' => 'versions', 'versions' => [
                ['name' => 'page', 'ops' => [['op' => 'pdf.pages', 'format' => 'png', 'dpi' => 72, 'width' => 640]]],
            ]],
            'pdf-text' => ['families' => ['pdf'], 'delivery' => 'versions', 'versions' => [
                ['name' => 'text', 'ops' => [['op' => 'pdf.text']]],
            ]],
            'pdf-cover' => ['families' => ['pdf'], 'delivery' => 'versions', 'versions' => [
                ['name' => 'page', 'ops' => [['op' => 'pdf.pages', 'pages' => [1], 'format' => 'webp', 'dpi' => 72, 'width' => 800]]],
            ]],
            'audio-mp3' => self::audio('mp3', [['op' => 'audio.transcode', 'format' => 'mp3', 'bitrateKbps' => 128]]),
            'audio-aac' => self::audio('aac', [['op' => 'audio.transcode', 'format' => 'aac', 'bitrateKbps' => 128]]),
            'audio-loudnorm' => self::audio('normalized', [['op' => 'audio.loudnorm', 'format' => 'aac', 'bitrateKbps' => 128]]),
            'audio-waveform' => self::audio('waveform', [['op' => 'audio.waveform', 'width' => 640, 'height' => 120, 'peaks' => 100]]),
            'audio-describe' => self::audio('describe', [['op' => 'audio.describe']]),
            'office-pdf' => ['families' => ['office'], 'delivery' => 'versions', 'versions' => [
                ['name' => 'pdf', 'ops' => [['op' => 'office.toPdf']]],
            ]],
        ];
    }

    /** @param list<array<string, mixed>> $ops */
    private static function image(string $version, array $ops): array
    {
        return ['families' => ['image'], 'delivery' => 'transform', 'versions' => [['name' => $version, 'ops' => $ops]]];
    }

    /** @param list<array<string, mixed>> $ops */
    private static function video(string $version, array $ops): array
    {
        return ['families' => ['video'], 'delivery' => 'transform', 'versions' => [['name' => $version, 'ops' => $ops]]];
    }

    /** @param list<array<string, mixed>> $ops */
    private static function audio(string $version, array $ops): array
    {
        return ['families' => ['audio'], 'delivery' => 'versions', 'versions' => [['name' => $version, 'ops' => $ops]]];
    }
}
