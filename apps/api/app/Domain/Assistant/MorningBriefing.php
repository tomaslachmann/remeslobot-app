<?php

namespace App\Domain\Assistant;

use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/** Ranní porada pro ostatní domény: kdy Bára začíná den, když má něco udělat sama od sebe. Volá se ve firmě z kontextu. */
interface MorningBriefing
{
    /** Čas ranní porady dne `$date`, i když ten den porada není: dřív Bára sama od sebe nic zmeškaného nedohání. */
    public function on(LocalDate $date): CarbonImmutable;

    /** Čas ranní porady prvního pracovního dne od `$date` včetně; bez pracovního dne do roka (prázdný týden) dne `$date`. */
    public function firstFrom(LocalDate $date): CarbonImmutable;
}
