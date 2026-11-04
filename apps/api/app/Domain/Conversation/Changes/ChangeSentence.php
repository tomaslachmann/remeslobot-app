<?php

namespace App\Domain\Conversation\Changes;

use App\Support\Time\LocalDate;

/**
 * Jedna věta parťáka o tom, co se změnilo od Minule (#220, vize 5.1): „Od včera se stalo 9 věcí,
 * 3 čekají na tebe.“ Dnes ji skládá kód z čísel; větu z tahu `tradesman` nad seznamem změn
 * přinese #219 jako další implementaci tohoto rozhraní.
 */
interface ChangeSentence
{
    /** Věta pro řemeslníka; `$today` je dnešek firmy. */
    public function say(ChangesSince $changes, LocalDate $today): string;
}
