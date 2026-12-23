<?php

namespace App\Domain\Rooms\Screening;

use App\Domain\Rooms\IncomingMessage;

/**
 * Filtr odesílatelů, který vyřazenou zprávu nemusí zahodit: smí ji odložit mimo místnosti a zeptat se řemeslníka (#238).
 * Volá ho jen příjem zprávy, ne hovor: u hovoru není co odložit. Filtr bez značky zprávu zahodí beze stopy.
 */
interface HoldsMessage
{
    /** Volá se v transakci kontrol příjmu (`CompanyContext::run()`), hned po vyřazení odesílatele tímto filtrem. */
    public function hold(IncomingMessage $message): void;
}
