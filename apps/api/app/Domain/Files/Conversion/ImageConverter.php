<?php

namespace App\Domain\Files\Conversion;

use GdImage;
use LogicException;
use RuntimeException;

/**
 * Převod nahraného obrázku na jeden formát, který umí vložit i render PDF (#1961): JPEG s delší stranou nejvýš
 * {@see self::MAX_SIDE} px v kvalitě {@see self::QUALITY}. Průhlednost dostane bílé pozadí, metadata (EXIF, poloha)
 * se nepřenesou. Vstupní formáty jsou moduly registru {@see ImageDecoders}.
 */
final readonly class ImageConverter
{
    /** Delší strana výsledku: na A4 v PDF i na displeji telefonu ostrá, přitom fotka z iPhonu klesne pod 1 MB. */
    public const int MAX_SIDE = 2560;

    public const int QUALITY = 82;

    /** Typ obsahu výsledku. */
    public const string MIME = 'image/jpeg';

    public function __construct(private ImageDecoders $decoders) {}

    /** Je obsah tohoto typu převoditelný obrázek? */
    public function converts(string $mime): bool
    {
        return $this->decoders->for($mime) !== null;
    }

    /**
     * Bajty JPEG, nebo `null`, když typ převoditelný není nebo obsah nejde přečíst. Výpadek prostředí dekodéru
     * (`RuntimeException`) propadne volajícímu k opakování.
     */
    public function toJpeg(string $mime, string $path): ?string
    {
        $image = $this->decoders->for($mime)?->decode($path, self::MAX_SIDE);
        if ($image === null) {
            return null;
        }
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false || ! imagejpeg($image, $stream, self::QUALITY) || ! rewind($stream)) {
            throw new RuntimeException('JPEG nejde zapsat.');
        }
        try {
            $bytes = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return is_string($bytes) && $bytes !== '' ? $bytes : throw new RuntimeException('JPEG nejde zapsat.');
    }

    /**
     * Obrázek zmenšený na delší stranu nejvýš `$maxSide` (menší se nezvětší) na bílém plátně; dekodéry ho volají hned
     * po načtení, aby další úpravy (otočení) běžely nad menším obrázkem.
     */
    public static function fitted(GdImage $image, int $maxSide): GdImage
    {
        $width = imagesx($image);
        $height = imagesy($image);
        $scale = min(1.0, $maxSide / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        $white = imagecolorallocate($canvas, 255, 255, 255);
        if ($white === false) {
            throw new LogicException('Obrázek nejde zmenšit.');
        }
        imagefilledrectangle($canvas, 0, 0, $targetWidth - 1, $targetHeight - 1, $white);
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $canvas;
    }
}
