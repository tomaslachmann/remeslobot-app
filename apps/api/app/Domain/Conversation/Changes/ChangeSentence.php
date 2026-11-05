<?php

namespace App\Domain\Conversation\Changes;

use App\Support\Time\LocalDate;

/**
 * Jedna věta parťáka o tom, co se změnilo (#220, vize 5.1), nad počty a seznamem změn
 * ({@see ChangesSince}). Skládá ji tah `tradesman` (#461); věta z kódu z počtů je jeho záloha.
 * Jádro rozhovoru se podle implementace nevětví. Věta není záznam rozhovoru, a tedy ani věc.
 */
interface ChangeSentence
{
    /** Věta pro řemeslníka; `$today` je dnešek firmy. */
    public function say(ChangesSince $changes, LocalDate $today): string;
}
