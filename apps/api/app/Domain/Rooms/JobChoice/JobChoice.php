<?php

namespace App\Domain\Rooms\JobChoice;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\Consumer;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\ContactJob\ContactJobQuestion;
use App\Domain\Proposals\Events\ProposalSettled;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Actions\ReleaseAwaitingMessages;
use App\Domain\Rooms\Events\MessageReceived;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;

/**
 * Zprávy, u kterých směrování neví, které zakázky se týkají (#137, `room_messages.awaits_job_choice`): Bára se zeptá
 * řemeslníka a do odpovědi na ně tah neběží. Otázka je vždy na první čekající zprávu
 * (klíč akce), další zprávy téhož člověka na ni počkají s ní.
 *
 * Každá čekající zpráva má kartu, nebo se tu pustí k vyřízení ve své místnosti ({@see ReleaseAwaitingMessages}), aby žádná
 * nezapadla: když se mezitím není na co ptát, karta nevznikla, stáhla se (výmaz zákazníka), nebo se odpověď neprovedla. Po
 * provedené odpovědi čeká jen zpráva, která přišla až po ní: na tu se Bára zeptá znovu.
 */
final readonly class JobChoice implements Consumer
{
    public function __construct(private Actions $actions, private InboundRoutes $routes, private ContactJobQuestion $question) {}

    public function name(): string
    {
        return 'rooms.job_choice';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        $received = $event->is(MessageReceived::class) ? RoomMessage::query()->find($event->aggregateId) : null;
        if ($received?->awaits_job_choice === true) {
            $this->ask($event, $received->room_id);
        }
        $roomId = $event->is(ProposalSettled::class) ? $this->question->roomOf($event->aggregateId) : null;
        if ($roomId !== null) {
            ($event->payload['outcome'] ?? null) === SettlementOutcome::Answered->value ? $this->ask($event, $roomId) : $this->release($event, $roomId);
        }
    }

    /** Zeptá se na první čekající zprávu; na tu, na kterou se už ptala, vrátí `Actions::run` první výsledek a nic nezaloží. */
    private function ask(StoredEvent $event, string $roomId): void
    {
        $first = $this->firstAwaiting($roomId);
        if ($first === null) {
            return;
        }
        $jobs = $this->routes->jobsToAsk((string) $first->author_person_id);
        $raised = $jobs === [] ? null : $this->actions->run(Actor::system($event->companyId), $this->question->card($first, $jobs), "contact_job:{$event->id}");
        if ($raised === null || (! $raised->ok() && RaiseProposal::pendingId($raised) === null)) {
            $this->release($event, $first->room_id);
        }
    }

    private function release(StoredEvent $event, string $roomId): void
    {
        if ($this->firstAwaiting($roomId) !== null) {
            $this->actions->run(Actor::system($event->companyId), new ReleaseAwaitingMessages($roomId), "job_choice:{$event->id}:release");
        }
    }

    /** Nejstarší zpráva, která v místnosti (i po jejím sloučení) čeká na výběr zakázky. */
    private function firstAwaiting(string $roomId): ?RoomMessage
    {
        $room = RoomRedirect::find($roomId);

        return $room === null ? null : RoomMessage::query()->where('room_id', $room->id)->where('awaits_job_choice', true)->orderBy('created_at')->orderBy('id')->first();
    }
}
