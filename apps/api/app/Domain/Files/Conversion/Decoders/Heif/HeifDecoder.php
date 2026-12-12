<?php

namespace App\Domain\Files\Conversion\Decoders\Heif;

use App\Domain\Files\Conversion\ImageConverter;
use App\Domain\Files\Conversion\ImageDecoder;
use GdImage;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * HEIC z iPhonu přes `heif-dec` z libheif (#1961, v obrazu API). Nástroj dekóduje hlavní obrázek už otočený podle
 * snímku do dočasného JPEG v nejvyšší kvalitě, ten pak přečte gd. Dekódování běží v samostatném procesu, takže
 * paměť dekodéru HEVC netíží worker.
 */
final class HeifDecoder implements ImageDecoder
{
    private const string BINARY = 'heif-dec';

    private const int TIMEOUT = 60;

    /** Kód shellu pro nenalezený program: chybí nástroj v obrazu, ne poškozený soubor. */
    private const int NOT_FOUND = 127;

    public function name(): string
    {
        return 'heif';
    }

    public function mimes(): array
    {
        return ['image/heic'];
    }

    public function decode(string $path, int $maxSide): ?GdImage
    {
        $directory = sys_get_temp_dir().'/heif-'.bin2hex(random_bytes(8));
        if (! mkdir($directory, 0700)) {
            throw new RuntimeException('Dočasnou složku převodu HEIC nejde založit.');
        }
        try {
            $process = new Process([self::BINARY, '--quiet', '--quality', '95', $path, $directory.'/image.jpg'], $directory, timeout: self::TIMEOUT);
            try {
                $process->run();
            } catch (ProcessTimedOutException) {
                throw new RuntimeException('Převod HEIC nedoběhl do '.self::TIMEOUT.' s.');
            }
            if ($process->getExitCode() === self::NOT_FOUND) {
                throw new RuntimeException('Nástroj '.self::BINARY.' v prostředí chybí.');
            }
            // Soubor s víc hlavními obrázky (série) nástroj zapíše jako image-1.jpg, image-2.jpg…: vezme se první.
            $output = is_file($directory.'/image.jpg') ? $directory.'/image.jpg' : (glob($directory.'/image-*.jpg') ?: [''])[0];
            $size = $process->isSuccessful() && is_file($output) ? @getimagesize($output) : false;
            if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
                return null;
            }
            $image = @imagecreatefromjpeg($output);

            return $image instanceof GdImage ? ImageConverter::fitted($image, $maxSide) : null;
        } finally {
            array_map('unlink', glob($directory.'/*') ?: []);
            rmdir($directory);
        }
    }
}
