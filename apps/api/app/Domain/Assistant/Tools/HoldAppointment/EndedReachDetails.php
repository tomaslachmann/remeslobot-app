<?php

namespace App\Domain\Assistant\Tools\HoldAppointment;

use App\Domain\Actions\Result;
use App\Domain\Appointments\Appointment;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Company\Company;
use App\Support\Tenancy\CompanyContext;

/**
 * Čas termínu, který zákazník v tahu ukončil, pro kontrolu odpovědi: den a hodina, o kterých Bára smí říct, že termín
 * už neplatí (stažená žádost `withdraw_held_time`, #1210; zrušený domluvený termín `cancel_agreed_time`, #1605). Z kódu,
 * ne z volání: termín z výsledku volání, jeho `parts` v pásmu firmy. Protějšek {@see HeldReachDetails}.
 */
final class EndedReachDetails
{
    /** @return array{parts?: list<array{starts_at: string, ends_at: string}>} */
    public static function of(AssistantTurn $turn, Result $result): array
    {
        $id = $result->data['appointment_id'] ?? null;
        $facts = is_string($id) ? CompanyContext::run($turn->companyId, fn () => Appointment::query()->find($id)?->facts(Company::current()->timezone)) : null;

        return $facts === null ? [] : ['parts' => $facts['parts']];
    }
}
