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
 *
 * Soubor nahrává i zákazník, takže je nedůvěryhodný: rozměry obrázků přečte napřed `heif-info` z hlavičky (bez
 * dekódování) a obrázek nad {@see ImageDecoder::MAX_PIXELS} odmítne; oba nástroje navíc běží s omezenou pamětí
 * (`prlimit`), takže ani hlavička, která o rozměrech lže, nevyčerpá paměť stroje.
 */
final class HeifDecoder implements ImageDecoder
{
    private const string BINARY = 'heif-dec';

    private const string INFO = 'heif-info';

    /** Adresní prostor procesu libheif: fotka 48 Mpx se dekóduje pod 1 GB, větší spotřeba je past na paměť. */
    private const int MEMORY_BYTES = 2 * 1024 * 1024 * 1024;

    /** Kód shellu (a `prlimit`) pro nenalezený program: chybí nástroj v obrazu, ne poškozený soubor. */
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
            if (! self::fits(self::run([self::INFO, $path], $directory))) {
                return null;
            }
            $process = self::run([self::BINARY, '--quiet', '--quality', '95', $path, $directory.'/image.jpg'], $directory);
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

    /**
     * Nástroj libheif s omezenou pamětí. Argumenty jsou pole (žádný shell), cesty z kódu.
     *
     * @param  list<string>  $command
     */
    private static function run(array $command, string $directory): Process
    {
        $process = new Process(['prlimit', '--as='.self::MEMORY_BYTES, '--', ...$command], $directory, timeout: self::PROCESS_TIMEOUT);
        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            throw new RuntimeException('Převod HEIC nedoběhl do '.self::PROCESS_TIMEOUT.' s.');
        }
        if ($process->getExitCode() === self::NOT_FOUND) {
            throw new RuntimeException('Nástroj '.$command[0].' nebo prlimit v prostředí chybí.');
        }

        return $process;
    }

    /**
     * Mají všechny obrázky souboru podle hlavičky nejvýš {@see self::MAX_PIXELS}? Výstup `heif-info` je strojový
     * řádek „image: 4032x3024 (id=1), primary“ pro každý hlavní obrázek; soubor bez něj je poškozený.
     */
    private static function fits(Process $info): bool
    {
        if (! $info->isSuccessful() || preg_match_all('/^image: (\d+)x(\d+)/m', $info->getOutput(), $images, PREG_SET_ORDER) === 0) {
            return false;
        }
        foreach ($images as [, $width, $height]) {
            if ((int) $width * (int) $height > self::MAX_PIXELS) {
                return false;
            }
        }

        return true;
    }
}
