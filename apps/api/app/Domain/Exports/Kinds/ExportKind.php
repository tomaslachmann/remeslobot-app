<?php

namespace App\Domain\Exports\Kinds;

use App\Domain\Actions\Rejection;
use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\ExportsServiceProvider;
use App\Domain\Exports\Parts\ExportPart;
use App\Support\Registry\Named;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Druh exportu: z jakých částí se archiv složí a co se o něm řekne. Modul v podsložce `Kinds/<Druh>` registrovaný pod
 * {@see ExportsServiceProvider::KINDS}; fronta, úložiště a oznámení jsou společné a podle druhu se nevětví.
 */
interface ExportKind extends Named
{
    /** Kód odmítnutí: v měsíci není co exportovat ({@see self::admit()}). */
    public const string EMPTY_MONTH = 'empty_month';

    /**
     * Jde export za `$month` založit? Vrátí první den měsíce, za který bude, nebo `null` u druhu bez období. Volá se
     * v kontextu firmy.
     *
     * @throws Rejection když export za ten měsíc nemá smysl
     */
    public function admit(?LocalDate $month): ?LocalDate;

    /**
     * Části archivu v pořadí, v jakém se zapisují.
     *
     * @return list<ExportPart>
     */
    public function parts(CompanyExport $export): array;

    /** Jméno souboru v archivu, který vyjmenuje, co se do něj nedostalo (malými písmeny). */
    public function missingFile(): string;

    /** Do kdy jde archiv hotový v `$ready` stáhnout; pak ho `exports:clean` smaže. */
    public function validUntil(CarbonImmutable $ready): CarbonImmutable;

    /** Změnilo se od začátku přípravy to, co archiv `$export` nese, takže nesmí odejít jako platný? Volá se ve firmě exportu. */
    public function changed(CompanyExport $export): bool;

    /**
     * Starší měsíce, které mají co poslat a nikdo je ještě nedostal; prázdné u druhu bez období. Volá se ve firmě exportu.
     *
     * @return list<string> první dny měsíců od nejstaršího, `Y-m-d`
     */
    public function unsentBefore(CompanyExport $export): array;

    /** Oznámení o hotovém exportu, i s tím, že se do něj něco nedostalo ({@see CompanyExport::$missing}). */
    public function readyText(CompanyExport $export): string;

    /** Oznámení, že se export připravit nepodařilo. */
    public function failedText(CompanyExport $export): string;
}
