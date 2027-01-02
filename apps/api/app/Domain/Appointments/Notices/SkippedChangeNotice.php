<?php

namespace App\Domain\Appointments\Notices;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Appointments\Actions\AcceptOfferedTime;
use App\Domain\Appointments\Consumers\UnconfirmedAppointments;
use App\Domain\Events\CoversSkippedCue;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;

/**
 * Řemeslník se o změně termínu dozví i bez myšlení (review #1344 S1, #27 bod 4: „o každé změně push řemeslníkovi“):
 * když podnět změny stráž zahodí nebo sloučí do porady, dostane oznámení s větou z {@see ChangeNotices}. Klíč je z ID
 * události, takže opakování nic nezdvojí. V běžném provozu oznámení dělá myšlení (`notify_tradesman`) a tahle pojistka
 * se nevolá; událost, která zprávou pro řemeslníka není, nic nezaloží. Které změny už řemeslník takhle dostal, pozná
 * složka myšlení ({@see self::notified()}), aby mu je Bára po návratu z úsporného režimu neřekla podruhé (review #1344 L2).
 */
final readonly class SkippedChangeNotice implements CoversSkippedCue
{
    public function __construct(private ChangeNotices $notices, private ConsumerActions $actions) {}

    public function cover(StoredEvent $event): void
    {
        $text = $this->notices->textOf($event);
        if ($text === null) {
            return;
        }
        $key = self::key($event);
        $this->actions->run(Actor::system($event->companyId), new RaiseProposal(NoticeType::NAME, AppointmentSubject::NAME, $event->aggregateId, ['text' => $text], $key, about: About::areaOf(AcceptOfferedTime::class)), $key);
    }

    /**
     * ID událostí z `$events`, o kterých řemeslník už dostal oznámení od kódu. Čte ve firmě volajícího.
     *
     * @param  list<StoredEvent>  $events
     * @return array<string, true>
     */
    public function notified(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $sent = Proposal::query()->whereIn('idempotency_key', array_map(self::key(...), $events))->pluck('idempotency_key')->all();
        $notified = [];
        foreach ($events as $event) {
            if (in_array(self::key($event), $sent, true)) {
                $notified[$event->id] = true;
            }
        }

        return $notified;
    }

    /** Klíč oznámení o změně z události `$event`; oznámení, které kód zakládá sám, ho nese taky ({@see UnconfirmedAppointments}). */
    public static function key(StoredEvent $event): string
    {
        return "appointment:{$event->aggregateId}:notice:{$event->id}";
    }
}
