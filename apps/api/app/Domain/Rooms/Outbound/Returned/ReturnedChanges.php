<?php

namespace App\Domain\Rooms\Outbound\Returned;

use App\Domain\Actions\LockedAggregate;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Rooms\MessageDirection;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\Rechecks;
use App\Domain\Rooms\Outbound\Responses\RoomResponses;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Steps\Steps;

/**
 * Vrácená změna (CONTEXT; ADR 0050): schválená zpráva zákazníkovi se zastavila, protože se věc mezitím změnila, a ta
 * změna se pak vrátila (zakladatel 25. 12. 2026: „Ano, jedno pravidlo v jádru zpráv (Doporučeno)“). Bára se jednou
 * zeptá, jestli zprávu poslat; sama nepošle. Která událost změnu vrací, které zprávy k věci patří a co se s nimi stane,
 * říká modul {@see ReturnedMatter}; podle druhu věci ani podle druhu přeověření se tu nevětví.
 *
 * Pravidlo se spouští jen tady, nad událostí, kterou se změna vrátila, ať ji vrátil kdokoli a kudykoli (karta, hlas,
 * zákazník, lhůta). Co z něj plyne, dělá Bára sama, ne za toho, kdo změnu vrátil: smí jen to, co jí dovolují dohody.
 * Zpráva se před rozhodnutím zamkne: dvě vrácení téže věci zpracovaná naráz se seřadí a druhé už vidí, co udělalo
 * první.
 *
 * Není to zpráva, která možná odešla (`retries_unknown`: zákazník ji třeba má), odpověď na dotaz, na který mu mezitím
 * odpověděl někdo jinak ({@see RoomResponses::answeredBeside()}), ani zpráva člověku, který řekl „nepište mi“.
 */
final readonly class ReturnedChanges implements Consumer
{
    public function __construct(private ReturnedMatters $matters, private Rechecks $rechecks, private RoomResponses $responses, private Steps $steps) {}

    public function name(): string
    {
        return 'rooms.returned_changes';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        foreach ($this->matters->all() as $matter) {
            $matterId = $matter->returnedBy($event);
            $message = $matterId === null ? null : $this->unsent($matter, $matterId, locked: true);
            if ($matterId !== null && $message !== null) {
                $matter->settle($message, new ReturnedChange($matterId, $event->id, $this->steps->proposalBehind($event->causationId)));
            }
        }
    }

    /** {@see ReturnedMatter::note()} o zprávě, která kvůli vrácené změně věci `$matterId` pořád neodešla; jinak nic. */
    public function note(string $matter, string $matterId): string
    {
        $module = $this->matters->get($matter);
        $message = $this->unsent($module, $matterId, locked: false);

        return $message === null ? '' : $module->note($message);
    }

    /**
     * Zpráva o věci, kterou stáhlo přeověření obsahu, dnes by prošla a zákazník ji nemá. Se zámkem (`$locked`) se
     * každá kandidátka posoudí až zamčená do konce transakce, jak to chce {@see Rechecks::holdsAgain()}.
     */
    private function unsent(ReturnedMatter $matter, string $matterId, bool $locked): ?RoomMessage
    {
        $stopped = RoomMessage::query()->where('direction', MessageDirection::Outbound)->where('status', OutboundStatus::Withdrawn)->where('retries_unknown', false);

        foreach ($matter->messages($stopped, $matterId)->orderByDesc('created_at')->orderByDesc('id')->get() as $candidate) {
            $message = $locked ? LockedAggregate::find(RoomMessage::class, $candidate->id) : $candidate;
            if (! $message->retries_unknown && $this->rechecks->holdsAgain($message) && RequeueMessage::resendable($message, $message->status_reason)
                && ! RoomCustomer::refused($message->room_id) && ! $this->answered($matter, $message)) {
                return $message;
            }
        }

        return null;
    }

    /**
     * Dostal zákazník na dotaz, na který zpráva odpovídala, mezitím odpověď jinak? Jestli zpráva na dotaz odpovídá, ví
     * modul věci ({@see ReturnedMatter::answers()}): původ to neříká, `tradesman` nese odpověď řemeslníka i „Posílám
     * nabídku“ (review #2447 B1).
     */
    private function answered(ReturnedMatter $matter, RoomMessage $message): bool
    {
        return $message->reply_to_id !== null && $message->created_at !== null && $matter->answers($message)
            && $this->responses->answeredBeside($message->room_id, $message->reply_to_id, $message->created_at);
    }
}
