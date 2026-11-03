<?php

namespace App\Domain\Rooms\Outbound\Questions;

use App\Domain\Actions\Result;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Na co se odchozí zprávy ptají řemeslníka (návrh v místnosti zprávy, #31). Modul ve vlastní
 * podsložce `Questions`, registrovaný pod {@see RoomsServiceProvider::QUESTIONS}. Jméno modulu
 * nese událost stažení (`ask`), otázku zakládá konzument {@see AskTradesman}, ve stejném logu
 * jako stažení, takže se po pádu workeru neztratí. Klíč návrhu je odvozený ze zprávy, opakované
 * zpracování druhý návrh nezaloží.
 */
interface WithdrawalQuestion extends Named
{
    /**
     * @param  int  $attempt  pokus zprávy v okamžiku, kdy otázka vznikla
     * @param  string|null  $reason  kód důvodu (proč zprávu dispečer stáhl), `null` = neví se, jestli došla
     *                               Vrátí výsledek založení návrhu, nebo `null`, když se modul už ptá (otevřená otázka).
     * @param  string|null  $localDate  den firmy, za který převzetí počítalo strop (z události stažení); `null` mimo převzetí (dohledání)
     */
    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result;
}
