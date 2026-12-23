<?php

namespace App\Domain\Files\Reading;

use App\Support\Text\Shortened;
use RuntimeException;

/** Text dokumentu pro model (#2284): jen začátek do {@see self::MAX_CHARS} a údaj, jestli soubor pokračuje. */
final readonly class FileText
{
    /** Nejvíc znaků jednoho souboru, zhruba patnáct stran textu. */
    public const int MAX_CHARS = 30_000;

    private const string TEMPORARY_PREFIX = 'read-file-';

    /** Po kolika sekundách je dočasná kopie zbytek po ukončeném workeru; čtení samo trvá nejvýš půl minuty. */
    private const int LEFTOVER_SECONDS = 3600;

    /** @param  string|null  $text  prázdný = soubor text nemá (sken); `null` = soubor nejde přečíst */
    private function __construct(public string $mime, public ?string $text, public bool $truncated) {}

    /**
     * Přečte obsah `$contents` čtečkou; nástroje čtou ze souboru, proto dočasná kopie, která se hned smaže.
     *
     * @param  resource  $contents
     */
    public static function read(FileReader $reader, string $mime, mixed $contents): self
    {
        self::removeLeftovers();
        $path = tempnam(sys_get_temp_dir(), self::TEMPORARY_PREFIX);
        if ($path === false) {
            throw new RuntimeException('Dočasný soubor pro čtení nejde založit.');
        }
        try {
            if (file_put_contents($path, $contents) === false) {
                throw new RuntimeException('Dočasný soubor pro čtení nejde zapsat.');
            }

            return self::of($mime, $reader->read($path));
        } finally {
            unlink($path);
        }
    }

    /** Smaže cizí soubory, které po sobě nechal worker ukončený uprostřed čtení (časový limit fronty): `finally` u něj neproběhne. */
    private static function removeLeftovers(): void
    {
        foreach (glob(sys_get_temp_dir().'/'.self::TEMPORARY_PREFIX.'*') ?: [] as $path) {
            // Jiný worker mohl tentýž zbytek smazat mezitím.
            if ((@filemtime($path) ?: time()) < time() - self::LEFTOVER_SECONDS) {
                @unlink($path);
            }
        }
    }

    /**
     * Zkrátí na celé řádky, ať v tabulce nezůstane půlka částky; uvnitř řádku jen tehdy, když by jinak zmizela většina
     * textu (krátký nadpis a za ním jeden dlouhý odstavec). Řídicí znaky by nešly uložit (NUL v databázi).
     */
    private static function of(string $mime, ?string $raw): self
    {
        if ($raw === null) {
            return new self($mime, null, false);
        }
        $text = trim((string) preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', "\n", str_replace("\r\n", "\n", mb_scrub($raw, 'UTF-8'))));
        $shown = Shortened::to($text, self::MAX_CHARS);
        if ($shown === $text) {
            return new self($mime, $text, false);
        }
        $lastLine = strrpos($shown, "\n");

        return new self($mime, $lastLine === false || $lastLine < strlen($shown) / 2 ? $shown : substr($shown, 0, $lastLine), true);
    }
}
