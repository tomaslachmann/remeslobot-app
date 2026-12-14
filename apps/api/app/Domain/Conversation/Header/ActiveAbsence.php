<?php

namespace App\Domain\Conversation\Header;

use App\Domain\Calendar\Absence;
use App\Domain\Calendar\Entries\Absence\AbsenceEntries;
use App\Domain\Company\Membership;
use App\Domain\Conversation\Conversation;
use App\Support\Tenancy\UserContext;
use App\Support\Time\LocalDate;

/**
 * Nepřítomnost, která dnes (`$today` z {@see Conversation::page()}) trvá u člena, který čte
 * rozhovor: údaje pro hlavičku (#1607). Čte přes {@see AbsenceEntries}, proto ukončená ani zítřejší nevrátí nic. Den
 * návratu je konec řetězu překrývajících se a navazujících nepřítomností ({@see Absence::returnFrom()}), stejně jako
 * v kalendáři; `id` a `first_day` patří první nepřítomnosti řetězu, která dnes trvá. Cizí nepřítomnost sem nepatří.
 */
final readonly class ActiveAbsence
{
    public function __construct(private AbsenceEntries $absences) {}

    /** @return array{id: string, first_day: string, return_date: string}|null */
    public function current(LocalDate $today): ?array
    {
        $membership = Membership::activeFor(UserContext::active());
        if ($membership === null) {
            return null;
        }
        $stored = $this->absences->notEndedBy($membership->id, $today);
        $return = Absence::returnFrom(array_values($stored->map(fn ($row) => $row->absence())->all()), $today);
        $first = $stored->first(fn ($row) => $row->absence()->includes($today));

        return $return === null || $first === null ? null : ['id' => $first->id, 'first_day' => $first->first_day, 'return_date' => (string) $return];
    }
}
