<?php

namespace App\Domain\Files\Conversion;

use App\Support\Registry\Named;
use GdImage;

/**
 * Dekodér vstupních formátů obrázku pro převod na JPEG (#1961): jeden modul na knihovnu, která formát umí přečíst.
 * Převod ({@see ImageConverter}) najde dekodér podle typu obsahu z modulu Files, nevětví se podle formátu.
 */
interface ImageDecoder extends Named
{
    /**
     * Největší obrázek, který dekodér pustí do paměti PHP (pixely; 4 bajty na pixel v gd). Pokryje 48MP fotku
     * z telefonu; větší obrázek je spíš past na paměť workeru než fotka a převod ho odmítne.
     */
    public const int MAX_PIXELS = 50_000_000;

    /**
     * Nejdelší běh jednoho procesu dekodéru (s): dekodér smí spustit nejvýš dva (hlavička a dekódování), job převodu
     * má strop nad nimi, aby výpadek nahlásil dekodér, ne worker.
     */
    public const int PROCESS_TIMEOUT = 60;

    /** @return list<string> typy obsahu (MIME z modulu Files), které dekodér čte */
    public function mimes(): array;

    /**
     * Obrázek ze souboru zmenšený na delší stranu nejvýš `$maxSide` ({@see ImageConverter::fitted()}) a otočený
     * podle orientace snímku, nebo `null`, když obsah nejde přečíst (poškozený, nad {@see self::MAX_PIXELS}).
     * Výpadek prostředí (chybí nástroj, vypršel čas) je `RuntimeException`: převod se zopakuje.
     */
    public function decode(string $path, int $maxSide): ?GdImage;
}
