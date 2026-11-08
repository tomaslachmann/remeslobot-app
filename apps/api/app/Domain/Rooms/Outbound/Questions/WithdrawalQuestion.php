<?php

namespace App\Domain\Rooms\Outbound\Questions;

use App\Domain\Actions\Result;
use App\Domain\Rooms\Outbound\Events\AsksTradesman;
use App\Domain\Rooms\Outbound\Questions\Notes\ClosingNote;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomsServiceProvider;
use App\Support\Registry\Named;

/**
 * Na co se odchozí zprávy ptají řemeslníka (návrh v místnosti zprávy, #31). Modul ve vlastní
 * podsložce `Questions`, registrovaný pod {@see RoomsServiceProvider::QUESTIONS}. Jméno modulu
 * (`ask`) nese událost zprávy, která se ptá ({@see AsksTradesman}): stažení (`room.message_status_changed`)
 * nebo zdržení (`room.message_held`). Otázku zakládá konzument {@see AskTradesman} ve stejném
 * logu jako událost, takže se po pádu workeru neztratí. Klíč návrhu je odvozený ze zprávy,
 * opakované zpracování druhý návrh nezaloží.
 */
interface WithdrawalQuestion extends Named
{
    /**
     * @param  int  $attempt  pokus zprávy v okamžiku, kdy otázka vznikla
     * @param  string|null  $reason  kód důvodu (proč zprávu dispečer stáhl), `null` = neví se, jestli došla, nebo zpráva jen čeká (zdržení)
     * @param  string|null  $localDate  den firmy, za který převzetí počítalo strop (z události stažení); `null` jinde (dohledání, zdržení)
     * @return Result|null výsledek založení návrhu, nebo `null`, když se modul už zeptal (otázka otevřená nebo zodpovězená) nebo se ptát nemá
     */
    public function ask(RoomMessage $message, int $attempt, ?string $reason, ?string $localDate): ?Result;

    /** Začátek klíče otázek modulu ke zprávě: podle něj je najde vrácení přiřazení (#692). */
    public function keyPrefix(string $messageId): string;

    /** Co řemeslníkovi říct, když jeho otázku k této zprávě zavřelo vrácení přiřazení. */
    public function closingNote(RoomMessage $message): ClosingNote;
}
