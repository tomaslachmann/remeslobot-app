<?php

namespace App\Domain\Appointments\Notices;

use App\Domain\Appointments\Events\ChangeNotice;
use App\Domain\Appointments\Parties\Parties;
use App\Domain\Appointments\Parties\Party;
use App\Domain\Events\EventTypes;
use App\Domain\Events\StoredEvent;
use App\Domain\Jobs\JobCustomer;

/**
 * Která změna termínu je zpráva pro řemeslníka a jakou větou ji říct (#708, #231): jen událost typu {@see ChangeNotice}
 * od aktéra, o jehož změnách se řemeslník dozvídá ({@see Party::notifiesTradesman()}). Věty mluví o kroku zákazníka nebo
 * systému, takže krok řemeslníka nebo parťáka větu nedostane (review #1329 S1). Větu ukáže složka myšlení
 * (`appointment_changes`) a řemeslníkovi ji řekne myšlení (`notify_tradesman`, #231); konzument oznámení už není. Jen za
 * podnět, který stráž zahodí nebo sloučí do porady, ji pošle kód ({@see SkippedChangeNotice}). Změna termínu vymazaného zákazníka zprávou není (#296): termín ukončil výmaz, ne on.
 * Čte ve firmě volajícího.
 */
final readonly class ChangeNotices
{
    public function __construct(
        private EventTypes $types,
        private Parties $parties,
        private NoticedAppointments $noticed,
    ) {}

    /** Věta pro řemeslníka o události `$event`, nebo `null`, když zprávou pro něj není. */
    public function textOf(StoredEvent $event): ?string
    {
        return $this->textsOf([$event])[$event->id] ?? null;
    }

    /**
     * Věty pro řemeslníka podle ID události, jen u událostí, které zprávou pro něj jsou. Termín se kvůli větě
     * „kdo a na kdy“ čte jednou, i když má víc událostí.
     *
     * @param  list<StoredEvent>  $events
     * @return array<string, string>
     */
    public function textsOf(array $events): array
    {
        $noticed = [];
        $erased = [];
        $texts = [];
        foreach ($events as $event) {
            $type = $this->types->named($event->type);
            if (! $type instanceof ChangeNotice || $this->parties->named($event->actorKind)?->notifiesTradesman() !== true) {
                continue;
            }
            $jobId = $event->payload['job_id'] ?? null;
            $erased[$event->aggregateId] ??= is_string($jobId) && JobCustomer::erased($jobId);
            if ($erased[$event->aggregateId]) {
                continue;
            }
            if (! array_key_exists($event->aggregateId, $noticed)) {
                $noticed[$event->aggregateId] = $this->noticed->of($event->aggregateId);
            }
            $text = $type->noticeText($event->payload, $noticed[$event->aggregateId]);
            if ($text !== null) {
                $texts[$event->id] = $text;
            }
        }

        return $texts;
    }
}
