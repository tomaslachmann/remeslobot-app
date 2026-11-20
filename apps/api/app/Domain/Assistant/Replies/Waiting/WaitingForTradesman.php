<?php

namespace App\Domain\Assistant\Replies\Waiting;

use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use Illuminate\Database\Eloquent\Builder;

/**
 * Čeká zákazník po šabloně tahu pořád na řemeslníka, který se neozval (#1182; zakladatel 20. 11. 2026: „Ticho je OK“)?
 * Pak mu tah šablonu, která se neopakuje (šablona předání), znovu nepošle a „ozve se vám sám“ po kartě, ke které nic
 * nedostal, už ví. Rozhoduje stav a původ odchozích zpráv ({@see RoomResponses}) a stav karet, text se nečte (ADR 0041).
 * Čte ve firmě z kontextu volajícího.
 */
final readonly class WaitingForTradesman
{
    public function __construct(private RoomResponses $responses) {}

    /**
     * Zákazník v místnosti `$roomId` má šablonu `$template`, po její poslední zprávě mu nepřišla odpověď
     * ({@see RoomResponses::awaitsAnswerAfter()}) a řemeslník se neozval: karta mimo tah `$turnId` pořád čeká
     * ({@see self::cardWaits()}).
     */
    public function withholds(string $roomId, string $template, string $turnId): bool
    {
        return $this->responses->awaitsAnswerAfter($roomId, $template) && $this->cardWaits($roomId, $turnId);
    }

    /**
     * Čeká v místnosti `$roomId` (i sloučené) karta, na kterou se řemeslník ještě neozval ({@see RoomSubject::openIn()})?
     * Karta z tahu `$turnId` se nepočítá, to je nová věc, o které zákazník ještě nic nemá; počítá se jen nástupce dřívější
     * karty (nahrazení, #221). Oznámení se nepočítá: je jen informace, odpověď řemeslník nedluží. Vyřízená, stažená nebo
     * prošlá karta znamená, že se řemeslník ozval nebo věc zavřel.
     */
    private function cardWaits(string $roomId, string $turnId): bool
    {
        return RoomSubject::openIn($roomId)->where('type', '!=', NoticeType::NAME)
            ->where(fn (Builder $card) => $card->whereNull('turn_id')->orWhere('turn_id', '!=', $turnId)->orWhereNotNull('supersedes_id'))
            ->exists();
    }
}
