<?php

declare(strict_types=1);

namespace Filevora\Tests\Unit;

use Filevora\Safety\Exif;
use Filevora\Tests\TestCase;
use PHPUnit\Framework\Attributes\Group;

final class ExifTest extends TestCase
{
    #[Group('cap:exif-strip')]
    public function testGpsModeZeroesTheGpsIfdAndAllDropsTheBlock(): void
    {
        $jpeg = self::jpegWithGps();

        $none = Exif::strip($jpeg, 'none');
        $gps = Exif::strip($jpeg, 'gps');
        $all = Exif::strip($jpeg, 'all');

        $this->assertSame($jpeg, $none);
        $this->assertStringContainsString('Exif', $gps);
        $this->assertStringNotContainsString('GPS!', $gps);
        $this->assertStringNotContainsString('Exif', $all);
        $this->assertStringStartsWith("\xFF\xD8", $all);
        $this->assertSame('plain', Exif::strip('plain', 'all'));
    }

    #[Group('cap:exif-strip')]
    public function testPngExifChunkIsRemovedInAllMode(): void
    {
        $png = self::pngWithExif();
        $stripped = Exif::strip($png, 'all');

        $this->assertStringStartsWith("\x89PNG", $stripped);
        $this->assertStringNotContainsString('eXIf', $stripped);
        $this->assertStringContainsString('IEND', $stripped);
    }

    private static function jpegWithGps(): string
    {
        $tiff = "II*\0";
        $tiff .= pack('V', 8);
        $tiff .= pack('v', 1);
        $tiff .= pack('v', 0x8825) . pack('v', 4) . pack('V', 1) . pack('V', 26);
        $tiff .= pack('V', 0);
        $tiff .= 'GPS!' . str_repeat("\0", 8);
        $payload = "Exif\0\0" . $tiff;
        $app1 = "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;

        return "\xFF\xD8" . $app1 . "\xFF\xD9";
    }

    private static function pngWithExif(): string
    {
        $exif = "II*\0" . pack('V', 8) . pack('v', 0) . pack('V', 0);
        $chunk = self::chunk('eXIf', $exif);
        $iend = self::chunk('IEND', '');

        return "\x89PNG\r\n\x1A\n" . $chunk . $iend;
    }

    private static function chunk(string $type, string $data): string
    {
        $crc = 0xFFFFFFFF;
        $body = $type . $data;
        $length = strlen($body);
        for ($i = 0; $i < $length; $i++) {
            $crc ^= ord($body[$i]);
            for ($bit = 0; $bit < 8; $bit++) {
                $crc = ($crc & 1) ? (($crc >> 1) ^ 0xEDB88320) : ($crc >> 1);
            }
        }
        $crc = ($crc ^ 0xFFFFFFFF) & 0xFFFFFFFF;

        return pack('N', strlen($data)) . $body . pack('N', $crc);
    }
}
