<?php

namespace App\Domain\Ai\Internal\Spending\Rates\Sources;

use App\Domain\Ai\Internal\Spending\Rates\FetchUsdRateCommand;
use App\Domain\Ai\Internal\Spending\Rates\UsdRate;
use App\Support\Time\LocalDate;

/**
 * Odkud se bere denní kurz USD (#1117). Produkčně lístek ČNB, v testech fake; aplikace mimo
 * stažení kurzu se ke zdroji nedostane, čte jen uložené kurzy.
 */
interface UsdRateSource
{
    /**
     * Kurz vyhlášený pro `$day`; na víkend a svátek zdroj vrátí poslední vyhlášený před ním
     * (s jeho vlastním dnem platnosti). Když zdroj neodpoví nebo vrátí lístek bez kurzu USD,
     * vyhodí výjimku; volající ji nahlásí alarmem ({@see FetchUsdRateCommand}).
     */
    public function published(LocalDate $day): UsdRate;
}
