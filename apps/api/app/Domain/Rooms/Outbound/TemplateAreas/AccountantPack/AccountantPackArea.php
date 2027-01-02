<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\AccountantPack;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\DescribesInitiatedNotify;
use App\Domain\Rooms\Outbound\TemplateAreas\NotForCustomers;
use App\Domain\Rules\Kinds\AreaWords;
use App\Domain\Rules\Kinds\Spoken;

/**
 * Úzká oblast: poslání měsíčních podkladů účetní (#1626). Vlastní oblast, protože zprávy (`messages`) má nová firma
 * povolené a podklady by odešly bez ptaní; zakladatel 25. 11. 2026 (#72) „Pokaždé se zeptá (Doporučeno)“. Výchozí dohodu
 * proto nemá a Bára se zeptá, dokud řemeslník neřekne jinak. Podpis povolení nechce: nemění částku ani doklad.
 */
final readonly class AccountantPackArea implements ConfirmUntilGranted, DescribesInitiatedNotify, NotForCustomers
{
    public const string NAME = 'accountant_pack';

    public function name(): string
    {
        return self::NAME;
    }

    /** TODO(#746): text bez evalu. */
    public function about(): string
    {
        return 'o podkladech pro účetní';
    }

    /** Podklady jdou účetní, ne zákazníkům. Znění schválil zakladatel 28. 12. 2026 („Schvaluji (Recommended)“, review #2562 B1). */
    public function notifyInitiatedAbout(): string
    {
        return 'o zprávách s podklady, které účetní píšeš';
    }

    public function markers(): array
    {
        return [InAccountantPackArea::class];
    }

    public function words(): AreaWords
    {
        return new AreaWords(
            'u podkladů pro účetní',
            'u zpráv s podklady pro účetní',
            'zprávy s podklady pro účetní',
            new Spoken('podklady účetní posílal{a} {sama}', 'podklady účetní posílám {sama}'),
            new Spoken('účetní o podkladech {sama} nepsal{a}', 'účetní o podkladech {sama} nepíšu'),
            new Spoken('účetní o podkladech mohl{a} psát', 'účetní o podkladech psát můžu'),
        );
    }
}
