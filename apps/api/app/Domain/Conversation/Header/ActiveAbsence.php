<?php

namespace App\Domain\Conversation\Header;

use App\Domain\Calendar\Entries\Absence\AbsenceEntries;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Support\Tenancy\UserContext;

/**
 * Nepřítomnost, která dnes (v pásmu firmy) trvá u člena, který čte rozhovor: údaje pro hlavičku (#1607).
 * Čte přes {@see AbsenceEntries} (jedna definice „zabírá den“), proto ukončená nepřítomnost ani ta, co začíná
 * zítra, nevrátí nic. Cizí nepřítomnost sem nepatří: čte se jen členství uživatele z kontextu.
 */
final readonly class ActiveAbsence
{
    public function __construct(private AbsenceEntries $absences) {}

    /** @return array{id: string, first_day: string, return_date: string}|null */
    public function current(): ?array
    {
        $membership = Membership::activeFor(UserContext::active());
        if ($membership === null) {
            return null;
        }
        $timezone = Company::current()->timezone;
        $today = $timezone->localDate(now());
        $absence = $this->absences->overlapping($membership->id, $today, $today)->first();

        return $absence === null ? null : ['id' => $absence->id, 'first_day' => $absence->first_day, 'return_date' => $absence->return_date];
    }
}
