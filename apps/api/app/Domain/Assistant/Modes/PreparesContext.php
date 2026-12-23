<?php

namespace App\Domain\Assistant\Modes;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Subjects\TurnInputs;
use Closure;

/**
 * Režim, jehož kontext potřebuje i něco ze sítě (volné časy s cestou řemeslníka, #143). Kontext tahu se skládá
 * v transakci firmy a ta na síť čekat nesmí, proto si to režim zjistí před ní.
 */
interface PreparesContext extends TurnMode
{
    /**
     * Volá se mimo transakci, jednou před složením kontextu.
     *
     * @return Closure(): ModeContext složí {@see TurnMode::context()} z toho, co už je zjištěné, ve firmě
     *                                z `CompanyContext::run()` volajícího a bez sítě
     */
    public function prepareContext(AssistantTurn $turn, TurnInputs $inputs): Closure;
}
