<?php

namespace App\Domain\Exports\Parts;

use App\Domain\Actions\Actor;
use App\Domain\Exports\Archive\ExportArchive;
use App\Domain\Exports\ExportsServiceProvider;
use App\Support\Registry\Named;

/**
 * Část exportu (doklady; další doplní #1621 záznamy a #1622 zprávy a soubory). Modul v podsložce `Parts/<Část>`
 * registrovaný pod {@see ExportsServiceProvider::PARTS}; jádro části jen postupně zavolá, podle druhu se nevětví.
 */
interface ExportPart extends Named
{
    /** Český název části do výčtu chybějícího („Doklady“). */
    public function title(): string;

    /**
     * Zapíše data firmy aktéra do archivu. Volá se bez transakce i bez kontextu firmy: část si data čte po malých
     * kusech ve vlastním `CompanyContext::run` a soubory přes modul Files, takže transakce nevisí po celou dobu skládání.
     *
     * Jednotlivou věc, která chybí nebo ji nejde přečíst, část zapíše přes {@see ExportArchive::missing()} a pokračuje.
     * Jiná výjimka znamená, že selhala celá část: úloha to zkusí znovu a po posledním pokusu ji uvede jako chybějící.
     * Prázdná část není chyba.
     *
     * Do archivu smí jen data firmy pro řemeslníka: žádné přístupové údaje, otisky ani vnitřní záznamy Báry.
     */
    public function write(Actor $system, ExportArchive $archive): void;
}
