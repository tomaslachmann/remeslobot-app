<?php

namespace App\Domain\Files\Conversion\Decoders\Gd;

use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Conversion\ImageDecoder;
use GdImage;

/**
 * JPEG, PNG a WebP přes rozšíření gd (#1961). Fotka z telefonu bývá uložená naležato s příznakem orientace v EXIF;
 * gd ho nečte, proto ho dekodér přečte z bloku EXIF sám (binární struktura TIFF, ne text) a obrázek otočí.
 */
final class GdDecoder implements ImageDecoder
{
    /** Orientace EXIF 2–8: otočení (stupně proti směru hodinových ručiček, jak ho bere `imagerotate`) a zrcadlení. */
    private const array ORIENTATIONS = [
        2 => [0, IMG_FLIP_HORIZONTAL], 3 => [180, null], 4 => [0, IMG_FLIP_VERTICAL],
        5 => [-90, IMG_FLIP_HORIZONTAL], 6 => [-90, null], 7 => [90, IMG_FLIP_HORIZONTAL], 8 => [90, null],
    ];

    private const int ORIENTATION_TAG = 0x0112;

    public function name(): string
    {
        return 'gd';
    }

    public function mimes(): array
    {
        return ['image/jpeg', 'image/png', 'image/webp'];
    }

    public function decode(string $path, int $maxSide): ?GdImage
    {
        $bytes = @file_get_contents($path);
        $size = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        if (! is_string($bytes) || $size === false || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof GdImage) {
            return null;
        }
        $fitted = ImageConverter::fitted($image, $maxSide);
        [$angle, $flip] = self::ORIENTATIONS[self::orientation($bytes)] ?? [0, null];
        $oriented = $angle !== 0 ? imagerotate($fitted, $angle, 0) : $fitted;
        if (! $oriented instanceof GdImage) {
            return null;
        }
        if ($flip !== null) {
            imageflip($oriented, $flip);
        }

        return $oriented;
    }

    /** Orientace z bloku EXIF (APP1) souboru JPEG; jiný soubor nebo blok bez orientace je 1 (beze změny). */
    private static function orientation(string $bytes): int
    {
        if (! str_starts_with($bytes, "\xFF\xD8")) {
            return 1;
        }
        $length = strlen($bytes);
        for ($position = 2; $position + 4 <= $length && $bytes[$position] === "\xFF";) {
            $marker = ord($bytes[$position + 1]);
            $segment = self::read($bytes, $position + 2, 'n');
            if ($marker === 0xDA || $segment === null) {
                return 1;
            }
            if ($marker === 0xE1 && substr($bytes, $position + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation($bytes, $position + 10);
            }
            $position += 2 + $segment;
        }

        return 1;
    }

    private static function tiffOrientation(string $bytes, int $tiff): int
    {
        $order = substr($bytes, $tiff, 2);
        [$short, $long] = $order === 'II' ? ['v', 'V'] : ($order === 'MM' ? ['n', 'N'] : [null, null]);
        $directory = $long !== null ? self::read($bytes, $tiff + 4, $long) : null;
        $entries = $short !== null && $directory !== null ? self::read($bytes, $tiff + $directory, $short) : null;
        for ($index = 0; $short !== null && $directory !== null && $index < ($entries ?? 0); $index++) {
            $entry = $tiff + $directory + 2 + $index * 12;
            if (self::read($bytes, $entry, $short) === self::ORIENTATION_TAG) {
                return self::read($bytes, $entry + 8, $short) ?? 1;
            }
        }

        return 1;
    }

    /** Celé číslo bez znaménka (formát `unpack`) na pozici, nebo `null` mimo data. */
    private static function read(string $bytes, int $offset, string $format): ?int
    {
        $width = in_array($format, ['n', 'v'], true) ? 2 : 4;
        if ($offset < 0 || $offset + $width > strlen($bytes)) {
            return null;
        }
        $value = unpack($format, $bytes, $offset);

        return is_array($value) && is_int($value[1] ?? null) ? $value[1] : null;
    }
}
