<?php

namespace App\Domain\Appointments\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\LockedAggregate;
use App\Domain\Appointments\Actions\CancelForTradesman;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Internal\AppointmentStates;
use App\Domain\Appointments\Lifecycle\Command;
use App\Domain\Appointments\Lifecycle\Lifecycle;
use App\Domain\Appointments\Side;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;

/**
 * Krok výmazu člověka pro termíny jeho zakázek (#296, zakladatel 22. 12. 2026: „Říct předem a uzavřít (Doporučeno)“):
 * budoucí domluvený termín se zruší a termín, který čeká na kteroukoli stranu, se uvolní, i když jeho čas už uplynul
 * (nikdo ho nepotvrdí a jeho časovač by se jinak ještě ozval). Domluvený termín, který už začal nebo proběhl
 * ({@see CancelForTradesman::started()}), zůstane: práce se stala. Termíny zakázek, kde je člověk jen kontaktní osobou,
 * se nemění.
 *
 * Výmaz je krok strany řemeslníka, i když ho spustí systém, proto automat dostane jeho stranu, ne stranu aktéra. Zákazník
 * se o zrušení nedozví a řemeslník taky ne: nad vymazaným se Bára nezamýšlí a změnu jeho termínu neoznamuje.
 *
 * Termíny se zamykají od nejnovějšího: přesun před původním, jako potvrzení přesunu ({@see AppointmentStates}). Po zámku
 * se čtou znovu, dokud nějaký přibývá: přesun, který během čekání na zámek původního vznikl, první čtení nevidělo.
 */
final readonly class AppointmentsErasureStep implements ErasureStep
{
    /** Příkaz automatu, kterým strana řemeslníka ukončí termín v daném stavu. */
    private const array COMMANDS = [
        AppointmentState::Agreed->value => Command::Cancel,
        AppointmentState::AwaitingCustomer->value => Command::Release,
        AppointmentState::AwaitingTradesman->value => Command::Decline,
    ];

    public function name(): string
    {
        return 'appointments';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $kept = [];
        while (($ids = self::live($personIds, $kept)) !== []) {
            foreach ($ids as $id) {
                $appointment = LockedAggregate::find(Appointment::class, $id);
                $command = self::COMMANDS[$appointment->state->value] ?? null;
                if ($command === Command::Cancel && CancelForTradesman::started($appointment)) {
                    $kept[] = $id;
                } elseif ($command !== null) {
                    AppointmentStates::apply($context, $appointment, Lifecycle::transition($command, $appointment->state, Side::Tradesman));
                }
            }
        }
    }

    /**
     * @param  list<string>  $personIds
     * @param  list<string>  $kept  začaté termíny, které zůstanou
     * @return list<string>
     */
    private static function live(array $personIds, array $kept): array
    {
        /** @var list<string> $ids */
        $ids = Appointment::query()
            ->whereIn('job_id', Job::query()->whereIn('customer_person_id', $personIds)->select('id'))
            ->whereIn('state', array_keys(self::COMMANDS))
            ->whereNotIn('id', $kept)
            ->orderByDesc('id')->pluck('id')->all();

        return $ids;
    }
}
