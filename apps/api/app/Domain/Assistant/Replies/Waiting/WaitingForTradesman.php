<?php

namespace App\Domain\Assistant\Replies\Waiting;

use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Types\CustomerLeftWaitingType;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use Illuminate\Database\Eloquent\Builder;

/**
 * Čeká zákazník po šabloně tahu pořád na řemeslníka, který se neozval (#1182; zakladatel 20. 11. 2026: „Ticho je OK“)?
 * Pak mu tah šablonu, která se neopakuje (šablona předání), znovu nepošle a „ozve se vám sám“ po kartě, ke které nic
 * nedostal, už ví. Rozhoduje stav a původ odchozích zpráv ({@see RoomResponses}) a stav karet, text se nečte (ADR 0041).
 * Čte ve firmě z kontextu volajícího.
 */
final readonly class WaitingForTradesman
{
    public function __construct(private RoomResponses $responses, private MessageTemplates $templates) {}

    /**
     * Zákazník v místnosti `$roomId` má šablonu `$template` nebo jiný slib, že se řemeslník ozve (šablonu, která se
     * neopakuje, {@see MessageTemplate::repeatsWhileAwaitingAnswer()}), po jeho poslední zprávě mu nepřišla odpověď
     * ({@see RoomResponses::awaitsAnswerAfter()}) a řemeslník se neozval: karta mimo tah `$turnId` pořád čeká
     * ({@see self::cardWaits()}). Slib v kterékoli podobě zákazník podruhé nedostane (review #1261 S2).
     */
    public function withholds(string $roomId, string $template, ?string $turnId): bool
    {
        $promises = array_unique([$template, ...$this->promises()]);
        $awaits = array_filter($promises, fn (string $promise): bool => $this->responses->awaitsAnswerAfter($roomId, $promise)) !== [];

        return $awaits && $this->cardWaits($roomId, $turnId);
    }

    /**
     * Čeká v místnosti `$roomId` (i sloučené) karta, na kterou se řemeslník ještě neozval ({@see RoomSubject::openIn()})?
     * Karta z tahu `$turnId` se nepočítá, to je nová věc, o které zákazník ještě nic nemá; počítá se jen nástupce dřívější
     * karty (nahrazení, #221). Počítá se jen druh, po jehož vyřízení zákazník čeká na odpověď řemeslníka
     * ({@see CustomerLeftWaitingType}); oznámení je jen informace, odpověď na něj řemeslník nedluží. O tom rozhoduje
     * modul druhu, ne jméno. Vyřízená, stažená nebo prošlá karta znamená, že se řemeslník ozval nebo věc zavřel.
     * S `$turnId = null` se počítá každá taková karta, i z běžícího tahu (myšlení, které se zeptalo dřív, #227).
     */
    public function cardWaits(string $roomId, ?string $turnId): bool
    {
        return RoomSubject::openIn($roomId)->whereIn('type', $this->awaitedTypes())
            ->when($turnId !== null, fn (Builder $cards) => $cards->where(fn (Builder $card) => $card->whereNull('turn_id')->orWhere('turn_id', '!=', $turnId)->orWhereNotNull('supersedes_id')))
            ->exists();
    }

    /** @return list<string> jména šablon, které slibují, že se ozve řemeslník (neopakují se, dokud odpověď nepřijde) */
    private function promises(): array
    {
        $promises = array_filter($this->templates->all(), fn (MessageTemplate $template): bool => ! $template->repeatsWhileAwaitingAnswer());

        return array_values(array_map(fn (MessageTemplate $template): string => $template->name(), $promises));
    }

    /** @return list<string> jména druhů, na jejichž vyřízení zákazník čeká ({@see CustomerLeftWaitingType}) */
    private function awaitedTypes(): array
    {
        // Z kontejneru až tady: druhy návrhů vedou přes své moduly zpět k režimu zákazník, v konstruktoru by vznikl cyklus.
        $awaited = array_filter(app(ProposalTypes::class)->all(), fn (ProposalType $type) => $type instanceof CustomerLeftWaitingType);

        return array_values(array_map(fn (ProposalType $type) => $type->name(), $awaited));
    }
}
