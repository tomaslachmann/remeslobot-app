<?php

namespace App\Domain\Company\SpendingCaps\Thresholds\NearHard;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\SpendingCaps\SpendThreshold;
use App\Domain\Company\SpendingCaps\Thresholds\Hard\HardCapThreshold;
use App\Domain\Documents\Totals\SpokenAmount;
use App\Support\Time\LocalDate;

/**
 * 80 % tvrdého stropu útraty (návrh §1.6: „firmě v rozhovoru jednou větou při 80 %“): systém nic
 * nepřepíná, firmě jen oznámí, co ji čeká na tvrdém stropu ({@see HardCapThreshold}).
 */
final readonly class NearHardCapThreshold implements SpendThreshold
{
    public const string NAME = 'near_hard_cap';

    private const int PERCENT = 80;

    public function __construct(private HardCapThreshold $hard) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function hellers(): int
    {
        return intdiv($this->hard->hellers() * self::PERCENT, 100);
    }

    public function reached(string $companyId, LocalDate $month, int $hellers): bool
    {
        return true;
    }

    public function notice(AssistantPersona $persona): string
    {
        $you = $persona->tradesmanAddress->pick('ti', 'vám');
        $hard = SpokenAmount::of($this->hard->hellers());

        return 'Moje práce tenhle měsíc stála už '.SpokenAmount::of($this->hellers())." z {$hard}; až dojdu na {$hard}, budu do konce měsíce zákazníkům jen potvrzovat příjem zpráv a předávat {$you} je.";
    }
}
