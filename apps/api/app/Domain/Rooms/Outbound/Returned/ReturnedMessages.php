<?php

namespace App\Domain\Rooms\Outbound\Returned;

use App\Domain\Actions\Actor;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Origins\MessageOrigin;
use App\Domain\Rooms\Outbound\Origins\MessageOrigins;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;

/**
 * Schválená zpráva zákazníkovi se zastavila, protože se věc mezitím změnila, a ta změna se pak vrátila (zakladatel
 * 25. 12. 2026: „Ano, jedno pravidlo v jádru zpráv (Doporučeno)“). Volá ho, kdo změnu vrátil. Které zprávy k věci patří
 * a co se s nimi stane, říká modul {@see ReturnedMatter}; podle druhu věci ani podle druhu přeověření se tu nevětví.
 *
 * Není to zpráva, která možná odešla (`retries_unknown`: zákazník ji třeba má), odpověď na dotaz, na který mu mezitím
 * odpověděl někdo jinak ({@see RoomResponses::answeredBeside()}), ani zpráva člověku, který řekl „nepište mi“.
 * Čte ve firmě z kontextu volajícího.
 */
final readonly class ReturnedMessages
{
    public function __construct(private ReturnedMatters $matters, private Rechecks $rechecks, private RoomResponses $responses, private MessageOrigins $origins) {}

    /** Změna věci `$matterId` druhu `$matter` se vrátila; parametry viz {@see ReturnedMatter::settle()}. */
    public function settle(string $matter, string $matterId, Actor $actor, string $key, ?string $followsId = null): void
    {
        $module = $this->matters->get($matter);
        $message = $this->unsent($module, $matterId);
        if ($message !== null) {
            $module->settle($message, $matterId, $actor, $key, $followsId);
        }
    }

    /** {@see ReturnedMatter::note()} o zprávě, která kvůli vrácené změně pořád neodešla; jinak nic. */
    public function note(string $matter, string $matterId): string
    {
        $module = $this->matters->get($matter);
        $message = $this->unsent($module, $matterId);

        return $message === null ? '' : $module->note($message);
    }

    /** Zpráva o věci, kterou stáhlo přeověření obsahu, dnes by prošla a zákazník ji nemá. */
    private function unsent(ReturnedMatter $module, string $matterId): ?RoomMessage
    {
        $stopped = RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('status', OutboundStatus::Withdrawn)->where('retries_unknown', false);

        return $module->messages($stopped, $matterId)->orderByDesc('created_at')->orderByDesc('id')->get()
            ->first(fn (RoomMessage $message): bool => $this->rechecks->holdsAgain($message)
                && RequeueMessage::resendable($message, $message->status_reason)
                && ! RoomCustomer::refused($message->room_id)
                && ! $this->answered($message));
    }

    /**
     * Dostal zákazník na dotaz, na který zpráva odpovídala, mezitím odpověď jinak? Zpráva, kterou Bára zahajuje sama
     * (potvrzení termínu), na dotaz neodpovídá ({@see MessageOrigin::answersCustomer()}), i když `reply_to_id` nese:
     * je v něm poslední zpráva zákazníka, podle které se vybral kanál.
     */
    private function answered(RoomMessage $message): bool
    {
        return $message->reply_to_id !== null && $message->created_at !== null && $message->initiated_by !== null
            && $this->origins->of($message->initiated_by)->answersCustomer()
            && $this->responses->answeredBeside($message->room_id, $message->reply_to_id, $message->created_at);
    }
}
