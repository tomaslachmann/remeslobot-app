<?php

namespace Tests\Support\Pdf;

use chillerlan\QRCode\QRCode;
use chillerlan\QRCode\QRCodeException;
use Illuminate\Support\Facades\File;
use Tests\Support\BoundedProcess;

/**
 * Nástroje poppler-utils z obrazu nad PDF v dočasné složce (#1448, #1450): `pdfinfo`, `pdftotext`, `pdfdetach`,
 * `pdffonts`, `pdftoppm`. Nástroj, který zapisuje soubor, ho zapíše jako `saved…` a vrátí se jeho obsah.
 */
final class Poppler
{
    public static function run(string $pdf, string $tool, string ...$arguments): string
    {
        $dir = sys_get_temp_dir().'/poppler-'.bin2hex(random_bytes(8));
        File::ensureDirectoryExists($dir);
        try {
            File::put($dir.'/document.pdf', $pdf);
            $process = new BoundedProcess([$tool, ...$arguments, 'document.pdf', ...self::output($tool)], $dir);
            $output = $process->mustRun()->getOutput();
            $saved = glob($dir.'/saved*') ?: [];

            return $saved === [] ? $output : File::get($saved[0]);
        } finally {
            File::deleteDirectory($dir);
        }
    }

    /** Text PDF, nebo jen strany `$from` až `$to`. */
    public static function text(string $pdf, ?int $from = null, ?int $to = null): string
    {
        $range = $from === null ? [] : ['-f', (string) $from, '-l', (string) ($to ?? $from)];

        return self::run($pdf, 'pdftotext', ...$range);
    }

    public static function pages(string $pdf): int
    {
        return preg_match('/^Pages:\s+(\d+)$/m', self::run($pdf, 'pdfinfo'), $found) === 1 ? (int) $found[1] : 0;
    }

    /** Strana `$page` jako šedý obrázek PGM v rozlišení `$dpi`. */
    public static function grayscale(string $pdf, int $page, int $dpi = 200): string
    {
        return self::run($pdf, 'pdftoppm', '-gray', '-r', (string) $dpi, '-f', (string) $page, '-l', (string) $page, '-singlefile');
    }

    /** Obsah QR kódu na straně `$page`, nebo `null`, když tam žádný není. */
    public static function qr(string $pdf, int $page): ?string
    {
        try {
            return (string) (new QRCode)->readFromSource(new PgmLuminanceSource(self::grayscale($pdf, $page, 150)));
        } catch (QRCodeException) {
            return null;
        }
    }

    /**
     * Slova strany `$page` s polohou v bodech od levého horního rohu (`pdftotext -bbox`).
     *
     * @return list<array{text: string, xMin: float, yMin: float, xMax: float, yMax: float}>
     */
    public static function words(string $pdf, int $page): array
    {
        $html = self::run($pdf, 'pdftotext', '-bbox', '-f', (string) $page, '-l', (string) $page);
        preg_match_all('/<word xMin="([\d.]+)" yMin="([\d.]+)" xMax="([\d.]+)" yMax="([\d.]+)">(.*?)<\/word>/u', $html, $found, PREG_SET_ORDER);

        return array_map(fn (array $word) => [
            'text' => html_entity_decode($word[5], ENT_QUOTES | ENT_HTML5),
            'xMin' => (float) $word[1], 'yMin' => (float) $word[2], 'xMax' => (float) $word[3], 'yMax' => (float) $word[4],
        ], $found);
    }

    /** Text bez rozdílu mezer a zalomení řádků (i nezlomitelných a nulové šířky z nouzového zalomení), aby šlo hledat zalomený text. */
    public static function flat(string $text): string
    {
        return trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', str_replace("\u{200B}", '', $text)));
    }

    /** @return list<string> */
    private static function output(string $tool): array
    {
        return match ($tool) {
            'pdftotext' => ['-'],
            'pdftoppm' => ['saved'],
            default => [],
        };
    }
}
