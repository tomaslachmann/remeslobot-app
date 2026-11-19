<?php

namespace App\Domain\SpendingCap\Thresholds\NearHard;

use App\Domain\Assistant\Skips\ReducedMode\ReducedModeSkip;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\SpendingCap\Thresholds\Hard\HardCapThreshold;
use App\Domain\SpendingCap\Thresholds\SpendThreshold;
use App\Support\Time\LocalDate;

/**
 * 80 % tvrdého stropu útraty (návrh §1.6: „firmě v rozhovoru jednou větou při 80 %“): systém nic
 * nepřepíná, firmě jen oznámí, co ji čeká na tvrdém stropu ({@see HardCapThreshold}): tah zákazníka jen
 * s potvrzením příjmu a předáním řemeslníkovi ({@see ReducedModeSkip}, #1121). Větu o myšlení („dívám se
 * teď na novinky jednou za půl hodiny“) schválil zakladatel 18. 11. 2026 (#1138); je v rodě parťáka.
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

    public function reached(string $companyId, LocalDate $month, int $hellers): void {}

    public function notice(AssistantPersona $persona): string
    {
        $you = $persona->tradesmanAddress->pick('ti', 'vám');

        $saved = $persona->gender->pick('ušetřila', 'ušetřil');

        return $this->hard->monthlyShare($this->hellers()).", a až dojde celý, budu do konce měsíce zákazníkům jen potvrzovat příjem zpráv a předávat {$you} je. Abych {$saved}, dívám se teď na novinky jednou za půl hodiny.";
    }
}
