<?php

namespace App\Domain\Company\SpendingCaps\Thresholds\Soft;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\SpendingCaps\SpendThreshold;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\Config;

/**
 * Měkký strop útraty (`ai.spending_caps.soft_crowns`, 100 Kč): od něj kód šetří (degradace #1119).
 * Systém nic nepřepíná, firmě jen oznámí, že Bára šetří.
 */
final readonly class SoftCapThreshold implements SpendThreshold
{
    public const string NAME = 'soft_cap';

    public function name(): string
    {
        return self::NAME;
    }

    public function hellers(): int
    {
        return Config::integer('ai.spending_caps.soft_crowns') * 100;
    }

    public function reached(string $companyId, LocalDate $month, int $hellers): bool
    {
        return true;
    }

    public function notice(AssistantPersona $persona): string
    {
        return 'Moje práce tenhle měsíc stála už '.SpokenAmount::of($this->hellers()).', tak šetřím: diktát zpracuju až po domluvení a práci na pozadí omezím, zákazníkům ale odpovídám dál jako obvykle.';
    }
}
