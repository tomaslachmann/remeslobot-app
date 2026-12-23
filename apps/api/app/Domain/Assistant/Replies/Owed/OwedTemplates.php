<?php

namespace App\Domain\Assistant\Replies\Owed;

use App\Domain\Appointments\Confirmations\UnheardConfirmations;
use App\Domain\Assistant\Replies\Waiting\WaitingForTradesman;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\CustomerStop;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\Outbound\Templates\MessageTemplate;
use App\Domain\Rooms\Outbound\Templates\MessageTemplates;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use Illuminate\Database\Eloquent\Builder;

/**
 * Dluží se zákazníkovi šablona (#1182)? Jediné místo pravidla pro šablonu tahu se zákazníkem (`CustomerDelivery`)
 * i pro šablonu, kterou zákazníkovi zahajuje myšlení (potvrzení přijetí, #227). Rozhoduje stav a původ
 * zpráv a stav karet, text se nečte (ADR 0041). Čte ve firmě z kontextu volajícího.
 */
final readonly class OwedTemplates
{
    public function __construct(
        private MessageTemplates $templates,
        private MessageOrigins $origins,
        private RoomResponses $responses,
        private UnheardConfirmations $unheard,
        private WaitingForTradesman $waiting,
    ) {}

    /**
     * Potřebuje zákazník v místnosti `$roomId` šablonu `$template` s původem `$origin` jako reakci na svou zprávu `$replyTo`?
     *
     * - Nikdy, když šablonu zastaví zákaz kontaktu ({@see CustomerStop::refusal()}, #1038).
     * - Nikdy, když tahle šablona k téže zprávě už odešla nebo čeká, i vrácená řemeslníkem (jeho rozhodnutí) nebo
     *   stažená s rozhodnutím nebo kartou (třeba stropem s kartou „Poslat i tak?“) ({@see attempted()}). Znovu jde
     *   nedoručená a stažená z tahu, který vrácení přiřazení zneplatnilo.
     * - Vždy, když je v místnosti termín, o kterém zákazník neví ({@see UnheardConfirmations}): po zprávě parťáka mu ho
     *   řekne pojistka #793. Výjimka patří jen k reakci tahu se zákazníkem; šablona z myšlení ji nemá ({@see owedInitiated()}).
     * - Jinak ne, když na ni nebo na pozdější svou zprávu už reakci má, a ne slib, že se ozve řemeslník
     *   ({@see MessageTemplate::repeatsWhileAwaitingAnswer()}), dokud se řemeslník neozval
     *   ({@see WaitingForTradesman::withholds()}; zakladatel 20. 11. 2026: „Ticho je OK“). Karta z tahu `$turnId` se
     *   za čekající nepočítá; `null` počítá každou.
     */
    public function owed(string $roomId, string $template, ?InitiatedBy $origin, string $replyTo, ?string $turnId): bool
    {
        return ! $this->stopped($roomId, $template, $origin, $replyTo)
            && ($this->unheard->appointments($roomId) !== [] || $this->awaited($roomId, $template, $replyTo, $turnId));
    }

    /**
     * Totéž pro šablonu, kterou zákazníkovi zahajuje myšlení (potvrzení přijetí, #227), bez výjimky nepotvrzeného
     * termínu: ta je pro pojistku #793 po reakci tahu se zákazníkem, ne důvod poslat z myšlení slib nebo „děkuji za
     * zprávu“ zákazníkovi, který reakci už má (rozhodnutí orchestrátora 21. 11. 2026, review #1261 S1). Karta se
     * za čekající počítá každá.
     */
    public function owedInitiated(string $roomId, string $template, ?InitiatedBy $origin, string $replyTo): bool
    {
        return ! $this->stopped($roomId, $template, $origin, $replyTo) && $this->awaited($roomId, $template, $replyTo, null);
    }

    /**
     * Zastaví zákaz kontaktu zprávu s původem `$origin` zákazníkovi v místnosti `$roomId` (#1038)? Rozhoduje hranice
     * odchozích zpráv ({@see CustomerStop::refusal()}); šablona bez původu (`null`) se nezastaví.
     */
    public function refused(string $roomId, ?InitiatedBy $origin): bool
    {
        return $origin !== null && CustomerStop::refusal($roomId, $this->origins->of($origin)) !== null;
    }

    /** Zastaví šablonu zákaz kontaktu, nebo k téže zprávě už byl pokus? */
    private function stopped(string $roomId, string $template, ?InitiatedBy $origin, string $replyTo): bool
    {
        return $this->refused($roomId, $origin) || $this->attempted($roomId, $template, $replyTo);
    }

    /** Čeká zákazník na reakci, kterou šablona dá, a nezadrží ji slib čekající na řemeslníka? */
    private function awaited(string $roomId, string $template, string $replyTo, ?string $turnId): bool
    {
        return ! $this->responses->respondedTo($roomId, $replyTo)
            && ($this->templates->get($template)->repeatsWhileAwaitingAnswer() || ! $this->waiting->withholds($roomId, $template, $turnId, $replyTo));
    }

    /**
     * Odešla nebo čeká šablona `$template` k téže zprávě zákazníka `$replyTo`? Pokusem je i vrácená (řemeslník
     * rozhodl) a stažená s rozhodnutím nebo kartou (strop, „mluvím jen já“, zákaz kontaktu, stáří). Pokusem není
     * nedoručená a stažená z tahu, který vrácení přiřazení zneplatnilo ({@see UnassignRoom::REPLY_WITHDRAWN}, #692):
     * nový tah má zákazníkovi na tutéž zprávu odpovědět znovu (rozhodnutí orchestrátora 21. 11. 2026, review #1277 S1).
     * Stažení přeověřením a koncem platnosti se tu nerozlišuje, protože šablonu, kterou pravidlo hlídá, k téže zprávě
     * nestáhne: přeověření `customer_wrote` stahuje jen tehdy, když zákazník napsal znovu, a další šablona pak odpovídá
     * na jinou zprávu (jiné `reply_to_id`); konec platnosti (`past_valid_until`) šablony předání a potvrzení přijetí
     * nemají (review #1277 kolo 3 L2).
     */
    private function attempted(string $roomId, string $template, string $replyTo): bool
    {
        return RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($roomId))->where('direction', MessageDirection::Outbound)
            ->where('template', $template)->where('reply_to_id', $replyTo)->where('status', '!=', OutboundStatus::Failed)
            ->where(fn (Builder $query) => $query->where('status', '!=', OutboundStatus::Withdrawn)->orWhere('status_reason', '!=', UnassignRoom::REPLY_WITHDRAWN)->orWhereNull('status_reason'))
            ->exists();
    }
}
