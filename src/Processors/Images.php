<?php

declare(strict_types=1);

namespace Filevora\Processors;

/** Image derivatives through Imagick when it is installed, otherwise GD. */
final class Images
{
    /**
     * @param list<array<string, mixed>> $ops
     * @return array{bytes:string,width:int,height:int,mime:string}
     */
    public static function render(
        string $bytes,
        array $ops,
        int $thumbnailWidth,
        int $maxPixels,
        string $format = 'webp',
        int $quality = 80,
        bool $withoutEnlargement = true,
    ): array {
        $bytes = self::heicBytesToPng($bytes);
        if (class_exists(\Imagick::class)) {
            return self::imagick($bytes, $ops, $thumbnailWidth, $maxPixels, $format, $quality, $withoutEnlargement);
        }
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'Image processing needs GD with WebP or the imagick extension.']);
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'GD could not decode this image.']);
        }
        $image = self::orient($image, $bytes);
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width * $height > $maxPixels) {
            throw \Filevora\fail('INVALID_RECIPE', ['message' => 'The image exceeds imageMaxPixels.']);
        }
        foreach ($ops as $op) {
            $kind = (string) ($op['op'] ?? '');
            if ($kind === 'image.crop') {
                $image = self::crop($image, (int) $op['x'], (int) $op['y'], (int) $op['width'], (int) $op['height']);
            } elseif ($kind === 'image.resize') {
                $targetW = !empty($op['useThumbnailWidth']) ? $thumbnailWidth : (int) ($op['width'] ?? 0);
                $targetH = isset($op['height']) ? (int) $op['height'] : 0;
                $fit = (string) ($op['fit'] ?? 'contain');
                $enlarge = $fit === 'cover' || $fit === 'fill' ? false : $withoutEnlargement;
                $image = self::resize($image, $targetW, $targetH, $fit, $enlarge);
            }
        }
        $width = imagesx($image);
        $height = imagesy($image);
        ob_start();
        $ok = match ($format) {
            'jpeg', 'jpg' => imagejpeg($image, null, $quality),
            'png' => imagepng($image),
            default => imagewebp($image, null, $quality),
        };
        $out = ob_get_clean();
        if (!$ok || !is_string($out) || $out === '') {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'GD could not encode this image.']);
        }
        $mime = match ($format) {
            'jpeg', 'jpg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'image/webp',
        };

        return ['bytes' => $out, 'width' => $width, 'height' => $height, 'mime' => $mime];
    }

    /** @return array{0:int,1:int}|null */
    public static function dimensions(string $bytes): ?array
    {
        if (function_exists('getimagesizefromstring')) {
            $info = @getimagesizefromstring($bytes);
            if (is_array($info)) {
                return [(int) $info[0], (int) $info[1]];
            }
        }

        return null;
    }

    /**
     * HEIC/HEIF becomes a PNG file before the image ladder. Other files are unchanged.
     *
     * @return array{path:string,cleanup:callable():void}
     */
    public static function pngFromHeic(string $input): array
    {
        $bytes = @file_get_contents($input);
        if (!is_string($bytes) || !self::looksLikeHeic($bytes)) {
            return ['path' => $input, 'cleanup' => static function (): void {
            }];
        }
        $png = self::heicBytesToPng($bytes);
        $dir = sys_get_temp_dir() . '/filevora-heic-' . bin2hex(random_bytes(4));
        if (!mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'HEIC/HEIF conversion needs Imagick built with HEIF support.']);
        }
        $path = $dir . '/source.png';
        file_put_contents($path, $png);

        return [
            'path' => $path,
            'cleanup' => static function () use ($path, $dir): void {
                @unlink($path);
                @rmdir($dir);
            },
        ];
    }

    public static function looksLikeHeic(string $bytes): bool
    {
        if (strlen($bytes) < 12 || substr($bytes, 4, 4) !== 'ftyp') {
            return false;
        }
        $brand = substr($bytes, 8, 4);

        return in_array($brand, ['heic', 'heix', 'hevc', 'hevx', 'mif1', 'msf1', 'heim', 'heis'], true);
    }

    private static function heicBytesToPng(string $bytes): string
    {
        if (!self::looksLikeHeic($bytes)) {
            return $bytes;
        }
        if (!class_exists(\Imagick::class)) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'HEIC/HEIF conversion needs Imagick built with HEIF support.']);
        }
        try {
            $image = new \Imagick();
            $image->readImageBlob($bytes);
            $image->setImageFormat('png');
            $png = $image->getImagesBlob();
            $image->destroy();
            if ($png === '') {
                throw \Filevora\fail('PROCESSOR_UNAVAILABLE', ['message' => 'HEIC/HEIF conversion needs Imagick built with HEIF support.']);
            }

            return $png;
        } catch (\Filevora\Errors\FileSdkError $error) {
            throw $error;
        } catch (\Throwable) {
            throw \Filevora\fail('PROCESSOR_UNAVAILABLE', [
                'message' => 'HEIC/HEIF conversion needs Imagick built with HEIF support.',
            ]);
        }
    }

    private static function orient(\GdImage $image, string $bytes): \GdImage
    {
        if (!function_exists('exif_read_data') || !str_starts_with($bytes, "\xFF\xD8")) {
            return $image;
        }
        $tmp = tempnam(sys_get_temp_dir(), 'fvx');
        if ($tmp === false) {
            return $image;
        }
        file_put_contents($tmp, $bytes);
        $exif = @exif_read_data($tmp);
        @unlink($tmp);
        $orientation = (int) ($exif['Orientation'] ?? 1);
        $rotated = match ($orientation) {
            3 => imagerotate($image, 180, 0),
            6 => imagerotate($image, -90, 0),
            8 => imagerotate($image, 90, 0),
            default => $image,
        };
        if ($rotated !== $image && $rotated !== false) {
            return $rotated;
        }

        return $image;
    }

    private static function crop(\GdImage $image, int $x, int $y, int $width, int $height): \GdImage
    {
        $next = imagecrop($image, ['x' => $x, 'y' => $y, 'width' => $width, 'height' => $height]);
        if ($next === false) {
            throw \Filevora\fail('TRANSFORM_REJECTED', ['message' => 'image.crop is outside the image.']);
        }

        return $next;
    }

    private static function resize(\GdImage $image, int $targetW, int $targetH, string $fit, bool $withoutEnlargement): \GdImage
    {
        $srcW = imagesx($image);
        $srcH = imagesy($image);
        if ($targetW <= 0 && $targetH <= 0) {
            return $image;
        }
        if ($targetH <= 0) {
            $scale = $targetW / $srcW;
            if ($withoutEnlargement) {
                $scale = min($scale, 1);
            }
            $targetW = max(1, (int) round($srcW * $scale));
            $targetH = max(1, (int) round($srcH * $scale));
            $fit = 'fill';
        } elseif ($targetW <= 0) {
            $scale = $targetH / $srcH;
            if ($withoutEnlargement) {
                $scale = min($scale, 1);
            }
            $targetW = max(1, (int) round($srcW * $scale));
            $targetH = max(1, (int) round($srcH * $scale));
            $fit = 'fill';
        }
        if ($fit === 'contain') {
            $scale = min($targetW / $srcW, $targetH / $srcH);
            if ($withoutEnlargement) {
                $scale = min($scale, 1);
            }
            $dstW = max(1, (int) round($srcW * $scale));
            $dstH = max(1, (int) round($srcH * $scale));

            return self::copy($image, $dstW, $dstH);
        }
        if ($fit === 'cover') {
            $scale = max($targetW / $srcW, $targetH / $srcH);
            $scaledW = max(1, (int) round($srcW * $scale));
            $scaledH = max(1, (int) round($srcH * $scale));
            $scaled = self::copy($image, $scaledW, $scaledH);
            $x = (int) max(0, floor(($scaledW - $targetW) / 2));
            $y = (int) max(0, floor(($scaledH - $targetH) / 2));
            $cropped = self::crop($scaled, $x, $y, min($targetW, $scaledW), min($targetH, $scaledH));

            return $cropped;
        }

        return self::copy($image, $targetW, $targetH);
    }

    private static function copy(\GdImage $image, int $width, int $height): \GdImage
    {
        $next = imagecreatetruecolor($width, $height);
        imagealphablending($next, false);
        imagesavealpha($next, true);
        imagecopyresampled($next, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $next;
    }

    /** @param list<array<string, mixed>> $ops @return array{bytes:string,width:int,height:int,mime:string} */
    private static function imagick(string $bytes, array $ops, int $thumbnailWidth, int $maxPixels, string $format, int $quality, bool $withoutEnlargement): array
    {
        $image = new \Imagick();
        $image->readImageBlob($bytes);
        if ($image->getImageWidth() * $image->getImageHeight() > $maxPixels) {
            $image->destroy();
            throw \Filevora\fail('INVALID_RECIPE', ['message' => 'The image exceeds imageMaxPixels.']);
        }
        $image->autoOrient();
        foreach ($ops as $op) {
            if (($op['op'] ?? '') === 'image.crop') {
                $image->cropImage((int) $op['width'], (int) $op['height'], (int) $op['x'], (int) $op['y']);
                $image->setImagePage(0, 0, 0, 0);
            } elseif (($op['op'] ?? '') === 'image.resize') {
                $targetW = !empty($op['useThumbnailWidth']) ? $thumbnailWidth : (int) ($op['width'] ?? 0);
                $targetH = (int) ($op['height'] ?? 0);
                $fit = (string) ($op['fit'] ?? 'contain');
                $srcW = $image->getImageWidth();
                $srcH = $image->getImageHeight();
                if ($targetH <= 0 && $targetW > 0) {
                    $scale = $targetW / $srcW;
                    if ($withoutEnlargement && $fit !== 'cover' && $fit !== 'fill') {
                        $scale = min($scale, 1);
                    }
                    $targetW = max(1, (int) round($srcW * $scale));
                    $targetH = max(1, (int) round($srcH * $scale));
                }
                $bestFit = $fit === 'contain';
                $image->resizeImage(max(1, $targetW), max(1, $targetH), \Imagick::FILTER_LANCZOS, 1, $bestFit);
                if ($fit === 'cover') {
                    $image->cropThumbnailImage(max(1, $targetW), max(1, $targetH));
                }
            }
        }
        $image->setImageFormat($format === 'jpg' ? 'jpeg' : $format);
        $image->setImageCompressionQuality($quality);
        $out = $image->getImagesBlob();
        $width = $image->getImageWidth();
        $height = $image->getImageHeight();
        $image->destroy();
        $mime = match ($format) {
            'jpeg', 'jpg' => 'image/jpeg',
            'png' => 'image/png',
            default => 'image/webp',
        };

        return ['bytes' => $out, 'width' => $width, 'height' => $height, 'mime' => $mime];
    }
}
