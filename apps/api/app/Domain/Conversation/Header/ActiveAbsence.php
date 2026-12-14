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
        $entry = $this->absences->entries($membership->id, $timezone->days($today, $today), $timezone)[0] ?? null;

        return $entry === null ? null : ['id' => $entry['id'], 'first_day' => $entry['first_day'], 'return_date' => $entry['return_date']];
    }
}
