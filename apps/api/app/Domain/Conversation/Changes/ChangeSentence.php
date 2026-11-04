<?php

namespace App\Domain\Conversation\Changes;

use App\Support\Time\LocalDate;

/**
 * Jedna věta parťáka o tom, co se změnilo (#220, vize 5.1). Dnes ji skládá kód z čísel
 * ({@see ChangesSince} nese jen počty); větu z tahu `tradesman` nad seznamem změn přinese #219.
 */
interface ChangeSentence
{
    /** Věta pro řemeslníka; `$today` je dnešek firmy. */
    public function say(ChangesSince $changes, LocalDate $today): string;
}
