<?php

namespace App\Domain\Rooms\Outbound\TemplateAreas\AccountantPack;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Rooms\Outbound\TemplateAreas\TemplateArea;

/**
 * Úzká oblast: poslání měsíčních podkladů účetní (#1626). Vlastní oblast, protože zprávy (`messages`) má nová firma
 * povolené a podklady by odešly bez ptaní; zakladatel 25. 11. 2026 (#72) „Pokaždé se zeptá (Doporučeno)“. Výchozí dohodu
 * proto nemá a Bára se zeptá, dokud řemeslník neřekne jinak. Podpis povolení nechce: nemění částku ani doklad.
 */
final readonly class AccountantPackArea implements ConfirmUntilGranted, TemplateArea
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

    public function markers(): array
    {
        return [InAccountantPackArea::class];
    }
}
