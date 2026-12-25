<?php

namespace App\Domain\Proposals\Commands\SendQuote\Original;

use App\Domain\Proposals\Commands\SendQuote\QuoteSentMessage;
use App\Domain\Quotes\QuoteRevision;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Zpráva s původní nabídkou, kterou zákazník nedostal, protože ji řemeslník mezitím upravoval, a po zahození úpravy zase
 * platí: „Posílám nabídku“ ({@see QuoteSentMessage::key()}), nebo odpověď, která říká její cenu (tvrzení s `quote_id`).
 * Že ji stáhlo přeověření obsahu a obsah dnes platí, ví {@see Rechecks::holdsAgain()}; podle druhu přeověření se tu nevětví.
 *
 * Není to zpráva, která možná odešla (`retries_unknown`: zákazník ji třeba má), odpověď na dotaz, na který mu mezitím
 * odpověděl někdo jinak ({@see RoomResponses::answeredBeside()}), ani zpráva člověku, který řekl „nepište mi“.
 */
final readonly class UnsentOriginal
{
    public function __construct(private Rechecks $rechecks, private RoomResponses $responses) {}

    /** Zpráva o odeslané verzi `$original`; „Posílám nabídku“ má přednost, jinak nejnovější. Čte ve firmě z kontextu volajícího. */
    public function of(QuoteRevision $original): ?RoomMessage
    {
        $key = QuoteSentMessage::key($original->id);
        $messages = RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('status', OutboundStatus::Withdrawn)->where('retries_unknown', false)
            ->where(fn ($about) => $about->where('idempotency_key', $key)->orWhereJsonContains('claims', [['quote_id' => $original->quote_id]]))
            ->orderByRaw('(idempotency_key is not distinct from ?) desc', [$key])->orderByDesc('created_at')->orderByDesc('id')->get();

        return $messages->first(fn (RoomMessage $message): bool => $this->rechecks->holdsAgain($message)
            && RequeueMessage::resendable($message, $message->status_reason)
            && ! RoomCustomer::refused($message->room_id)
            && ! $this->answered($message));
    }

    /** Dostal zákazník na dotaz, na který zpráva odpovídala, mezitím odpověď jinak? Zpráva bez dotazu odpověď nenahrazuje. */
    private function answered(RoomMessage $message): bool
    {
        return $message->reply_to_id !== null && $message->created_at !== null
            && $this->responses->answeredBeside($message->room_id, $message->reply_to_id, $message->created_at);
    }
}
