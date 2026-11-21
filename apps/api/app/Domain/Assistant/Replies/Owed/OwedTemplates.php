<?php

namespace App\Domain\Assistant\Replies\Owed;

use App\Domain\Appointments\Confirmations\UnheardConfirmations;
use App\Domain\Assistant\Replies\Waiting\WaitingForTradesman;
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

/**
 * Dluží se zákazníkovi šablona (#1182)? Jediné místo pravidla pro šablonu tahu se zákazníkem (`CustomerDelivery`)
 * i pro šablonu, kterou zahajuje myšlení (`ReceiptConfirmationOffer`, #227, review #1261 S2). Rozhoduje stav a původ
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
     *   stažená (třeba stropem s kartou „Poslat i tak?“). Znovu jde jen nedoručená.
     * - Vždy, když je v místnosti termín, o kterém zákazník neví ({@see UnheardConfirmations}): po zprávě parťáka mu ho
     *   řekne pojistka #793.
     * - Jinak ne, když na ni nebo na pozdější svou zprávu už reakci má, a ne slib, že se ozve řemeslník
     *   ({@see MessageTemplate::repeatsWhileAwaitingAnswer()}), dokud se řemeslník neozval
     *   ({@see WaitingForTradesman::withholds()}; zakladatel 20. 11. 2026: „Ticho je OK“). Karta z tahu `$turnId` se
     *   za čekající nepočítá; `null` počítá každou.
     */
    public function owed(string $roomId, string $template, ?InitiatedBy $origin, string $replyTo, ?string $turnId): bool
    {
        if ($this->refused($roomId, $origin)) {
            return false;
        }
        if ($this->attempted($roomId, $template, $replyTo)) {
            return false;
        }

        return $this->unheard->appointments($roomId) !== []
            || (! $this->responses->respondedTo($roomId, $replyTo) && ($this->templates->get($template)->repeatsWhileAwaitingAnswer()
                || ! $this->waiting->withholds($roomId, $template, $turnId)));
    }

    /**
     * Zastaví zákaz kontaktu zprávu s původem `$origin` zákazníkovi v místnosti `$roomId` (#1038)? Rozhoduje hranice
     * odchozích zpráv ({@see CustomerStop::refusal()}); šablona bez původu (`null`) se nezastaví.
     */
    public function refused(string $roomId, ?InitiatedBy $origin): bool
    {
        return $origin !== null && CustomerStop::refusal($roomId, $this->origins->of($origin)) !== null;
    }

    /** Odešla nebo čeká šablona `$template` k téže zprávě zákazníka `$replyTo` (i vrácená a stažená, ne nedoručená)? */
    private function attempted(string $roomId, string $template, string $replyTo): bool
    {
        return RoomMessage::query()->whereIn('room_id', RoomRedirect::merged($roomId))->where('direction', MessageDirection::Outbound)
            ->where('template', $template)->where('reply_to_id', $replyTo)->where('status', '!=', OutboundStatus::Failed)->exists();
    }
}
