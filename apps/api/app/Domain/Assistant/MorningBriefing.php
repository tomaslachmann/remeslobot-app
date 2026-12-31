<?php

namespace App\Domain\Assistant;

use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/** Ranní porada pro ostatní domény: kdy Bára začíná den, když má něco udělat sama od sebe. Volá se ve firmě z kontextu. */
interface MorningBriefing
{
    /**
     * Od kdy smí Bára v `$now` přijít s tím, co udělala sama od sebe: od ranní porady (i v den, kdy porada není) do 22:00,
     * a když ji má řemeslník dohodnutou pozdě, aspoň dvě hodiny po ní. V té době vrátí poradu, která už byla, jinak
     * nejbližší příští.
     */
    public function opensAt(CarbonImmutable $now): CarbonImmutable;

    /** Čas ranní porady prvního pracovního dne od `$date` včetně; bez pracovního dne do roka (prázdný týden) dne `$date`. */
    public function firstFrom(LocalDate $date): CarbonImmutable;
}
