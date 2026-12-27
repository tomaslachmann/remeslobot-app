<?php

namespace App\Domain\Exports\Messages;

use App\Domain\Exports\CompanyExport;
use App\Domain\Exports\Kinds\ExportKinds;
use App\Support\Time\LocalDate;
use Illuminate\Support\Arr;

/**
 * Připomínka u balíku pro účetní: za které starší měsíce účetní ještě nic nedostala (#2473; zakladatel 26. 12. 2026: „Bára ho
 * připomene (Doporučeno)“). Věta pro řemeslníka v oznámení o hotovém balíku, na kartě poslání i ve výsledku nástroje.
 * Takový měsíc se do novějšího balíku nepřidá; na pokyn se pošle, nebo napřed znovu připraví. Jmenuje nejvýš
 * {@see self::LIMIT} nejnovější z nich (zakladatel 27. 12. 2026: „Jen poslední tři (Recommended)“).
 */
final class UnsentMonths
{
    private const string TEXT = 'Podklady za %s jsem účetní ještě neposlala. Když mi řekneš, nachystám je k odeslání.';

    private const int LIMIT = 3;

    /** Věta o měsících starších než balík `$export`, které mají co poslat; `null`, když žádný není. Volá se ve firmě exportu. */
    public static function before(CompanyExport $export): ?string
    {
        $months = array_slice(app(ExportKinds::class)->get($export->kind)->unsentBefore($export), -self::LIMIT);

        return $months === [] ? null : sprintf(self::TEXT, Arr::join(array_map(fn (string $unsent): string => PackClaim::spoken(LocalDate::fromString($unsent)), $months), ', ', ' a '));
    }
}
