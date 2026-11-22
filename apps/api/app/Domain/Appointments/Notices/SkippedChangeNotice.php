<?php

namespace App\Domain\Appointments\Notices;

use App\Domain\Actions\Actor;
use App\Domain\Actions\ConsumerActions;
use App\Domain\Events\CoversSkippedCue;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Subjects\Appointment\AppointmentSubject;
use App\Domain\Proposals\Types\Notice\NoticeType;

/**
 * Řemeslník se o změně termínu dozví i bez myšlení (review #1344 S1, #27 bod 4: „o každé změně push řemeslníkovi“):
 * když podnět změny stráž zahodí nebo sloučí do porady, dostane oznámení s větou z {@see ChangeNotices}. Klíč je z ID
 * události, takže opakování nic nezdvojí. V běžném provozu oznámení dělá myšlení (`notify_tradesman`) a tahle pojistka
 * se nevolá; událost, která zprávou pro řemeslníka není, nic nezaloží.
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
        $key = "appointment:{$event->aggregateId}:notice:{$event->id}";
        $this->actions->run(Actor::system($event->companyId), new RaiseProposal(NoticeType::NAME, AppointmentSubject::NAME, $event->aggregateId, ['text' => $text], $key), $key);
    }
}
