<?php

namespace App\Domain\Rooms\Outbound\Limits\Initiated;

use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\Limits\OutboundLimit;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Questions\Limit\LimitQuestion;
use App\Domain\Rooms\RoomMessage;

/**
 * Pevná hranice: parťák témuž zákazníkovi (místnosti) sám zahájí nejvýš 3 zprávy za den
 * (K10). Den je kalendářní den v čase firmy, půlnoc–půlnoc (rozhodnutí zakladatele
 * 3. 11. 2026, bod 4). Počítají se jen odeslané zprávy a den podle odeslání (rozhodnutí
 * zakladatele 3. 11. 2026 k review #186: „Jen odeslané, den podle odeslání“); vrácené ani
 * stažené ne. Počítá jen původy, které se do stropu počítají ({@see MessageOrigins::limited()}).
 *
 * Hlídá ji dispečer při převzetí ({@see ClaimMessage}), pod zámkem místnosti, takže dvě
 * souběžná převzetí se spočítají za sebou a čtvrtá zpráva neodejde ani v souběhu. Moje
 * rozhodnutí (implementace): za odeslanou se bere i zpráva, která se právě odesílá nebo
 * o které se neví, jestli došla (`dispatching`, `unknown`), ať strop nepřekročí ani nejistota.
 */
final readonly class InitiatedLimit implements OutboundLimit
{
    public const int PER_DAY = 3;

    /** Důvod stažení zprávy nad stropem (`status_reason`). */
    public const string NAME = 'initiated_limit';

    public function __construct(private MessageOrigins $origins) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function question(): string
    {
        return LimitQuestion::NAME;
    }

    /** Odešlo by `$message` dnes (`$localDate`, den firmy) zákazníkovi nad strop? Volá se pod zámkem místnosti. */
    public function reached(RoomMessage $message, string $localDate): bool
    {
        if ($message->initiated_by === null || ! $this->origins->of($message->initiated_by)->countsTowardLimit()) {
            return false;
        }

        return $this->sentOn($message->room_id, $localDate, $message->id) >= self::PER_DAY;
    }

    /**
     * Kolik zahajovaných zpráv místnosti `$roomId` odešlo v den firmy `$localDate` (bez zprávy
     * `$exceptId`): totéž číslo, které hlídá {@see reached()}, i pro složku myslícího tahu (#225).
     */
    public function sentOn(string $roomId, string $localDate, ?string $exceptId = null): int
    {
        return RoomMessage::query()
            ->where('room_id', $roomId)
            ->where('direction', MessageDirection::Outbound)
            ->whereIn('initiated_by', $this->origins->limited())
            ->whereIn('status', array_map(fn (OutboundStatus $status) => $status->value, OutboundStatus::left()))
            ->where('local_date', $localDate)
            ->when($exceptId !== null, fn ($messages) => $messages->whereKeyNot($exceptId))
            ->count();
    }
}
