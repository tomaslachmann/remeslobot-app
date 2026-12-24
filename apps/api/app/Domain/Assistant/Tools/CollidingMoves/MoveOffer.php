<?php

namespace App\Domain\Assistant\Tools\CollidingMoves;

use App\Domain\Actions\ActorKind;
use App\Domain\Ai\ToolCall;
use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Travel\DayNeighbours;
use App\Domain\Appointments\Travel\ReachableTime;
use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Assistant\Modes\Tradesman\Writing\CustomerBans;
use App\Domain\Assistant\Tools\OfferAppointment\OfferedTimeText;
use App\Domain\Assistant\Tools\RecordAgreedReschedule\RecordAgreedRescheduleTool;
use App\Domain\Assistant\Tools\RescheduleAppointment\MovableAppointment;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Calendar\AppointmentState;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\Commands\Appointment\PreviousTime;
use App\Domain\Proposals\Commands\MoveAppointments\MoveAppointmentsCommand;
use App\Domain\Proposals\Commands\OfferedTimeMessage\OfferedTimeMessageCommand;
use App\Domain\Rooms\Outbound\ReachableRoom;
use App\Support\Tenancy\CompanyContext;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SpokenTime;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Návrh přesunu jednoho termínu, do kterého padl zapsaný čas řemeslníka (#1611): první volný čas po návratu a zpráva
 * zákazníkovi. Jestli termín přesunout jde, říká {@see MovableAppointment} jako u přesunu z jeho věty, volný čas s cestou
 * {@see ReachableTimes}, komu jde psát {@see ReachableRoom} a {@see CustomerBans}; tady se jen skládají.
 *
 * Zprávu skládá kód, ne model: čas vybral kód a zákazník se nemá dozvědět důvod (ticket #1611), takže v ní žádný není.
 *
 * @phpstan-import-type Move from CollidingMoves
 */
final readonly class MoveOffer
{
    private const string UNREACHABLE = 'zákazníkovi teď není kam napsat; až se s ním řemeslník domluví, zapiš to přes '.RecordAgreedRescheduleTool::NAME.'.';

    private const string MORE_DAYS = 'termín je na víc dní, nový čas musí říct řemeslník.';

    private const string OTHER_LENGTH = 'termín má jinou délku, než jaká je v nastavení, a přesunem by se změnila; nový čas musí říct řemeslník.';

    private const string NO_TIME = 'v nejbližších dvou týdnech po návratu není volný čas.';

    /** Zpráva podle stavu termínu; `%s` je den původního termínu s mezerou před sebou, nebo nic. */
    private const array DRAFT = [
        'agreed' => 'Domluvený termín%s potřebujeme přesunout. Nově by to šlo {time:1}. Hodí se vám to?',
        'awaiting_customer' => 'Nabídnutý termín%s potřebujeme změnit. Nově by to šlo {time:1}. Hodí se vám to?',
    ];

    /**
     * Položka karty, začátek nového času a znění zprávy, nebo proč termín na kartu nejde (pro model).
     *
     * @param  Move  $move
     * @param  list<string>  $usedDays  dny, které už dostaly jiné termíny téže karty
     * @param  bool  $withTravel  hledat i podle cesty; bez ní jen podle kalendáře
     * @return array{array<string, mixed>, CarbonImmutable, string}|string
     */
    public function of(ToolCall $call, ToolRun $run, array $move, array $usedDays, bool $withTravel, Timezone $timezone): array|string
    {
        $company = $run->turn->companyId;
        $appointment = MovableAppointment::open(new ToolCall($call->id, $call->name, json_encode(['appointment_id' => $move['appointment_id']], JSON_THROW_ON_ERROR)), $company);
        if (is_string($appointment)) {
            return $appointment;
        }
        [$parts, $personId, $placeId, $own] = CompanyContext::run($company, function () use ($appointment): array {
            $job = Job::query()->findOrFail($appointment->job_id);

            return [$appointment->parts(), $job->customer_person_id, $job->site()?->placeId, DayNeighbours::ownOffers($job->customer_person_id)];
        });
        if (count($parts) !== 1) {
            return self::MORE_DAYS;
        }
        if (! CompanyContext::run($company, fn (): bool => app(ReachableRoom::class)->reaches($personId))) {
            return self::UNREACHABLE;
        }
        $new = self::time($company, $appointment, $withTravel ? $placeId : null, $parts[0], $move['after'], $usedDays, [...$own, ...$appointment->ownTimeIds()], $timezone);
        if ($new === null) {
            return self::NO_TIME;
        }
        // Zaměření má délku z nastavení firmy: delší domluvené by se přesunem potichu zkrátilo.
        if ($new->end->getTimestamp() - $new->start->getTimestamp() !== $parts[0]->end->getTimestamp() - $parts[0]->start->getTimestamp()) {
            return self::OTHER_LENGTH;
        }

        return CompanyContext::run($company, function () use ($run, $appointment, $move, $parts, $personId, $new, $timezone): array|string {
            $room = app(ReachableRoom::class)->open($run->actor(), $personId, "{$run->idempotencyKey}:{$appointment->id}");
            if ($room === null) {
                return self::UNREACHABLE;
            }
            $banned = app(CustomerBans::class)->of($room, $appointment->job_id);
            if ($banned !== null) {
                return $banned['text'];
            }
            $draft = self::draft($appointment, $parts[0]->start, $new->start, $timezone);
            $text = OfferedTimeText::card($draft, $new->start, $timezone, $violation);
            if ($text === null) {
                return (string) $violation;
            }

            return [MoveAppointmentsCommand::item(
                $room,
                $move['customer'],
                $move['job'],
                $move['entry_id'],
                IsoTimeRange::instantIn($move['after'], $timezone),
                // Čas vybral kód z kalendáře: `chosen_by` ho nechá při schválení ověřit znovu.
                PreviousTime::with(['appointment_id' => $appointment->id, 'version' => $appointment->version, 'parts' => [IsoTimeRange::toFieldsIn($new, $timezone)], 'chosen_by' => ActorKind::Assistant->value], $appointment, $timezone),
                OfferedTimeMessageCommand::input($appointment->job_id, IsoTimeRange::instantIn($new->start, $timezone), $draft, $text),
                $move['his_words'],
            ), $new->start, $text];
        });
    }

    /**
     * První volný čas po konci zapsaného času `$after` v dni, který ještě nemá jiný termín karty: napřed týž den po konci,
     * teprve když v něm volno není, další den (zakladatel 23. 12. 2026: „Napřed týž den po konci (Doporučeno)“). Stejně
     * dlouhý jako původní, když délku neurčuje druh termínu. `$now` hledání je začátek dne před koncem, aby se nabízel i den
     * konce; nejdřív ale skutečné teď, takže mez pro zítřek platí dál.
     *
     * @param  list<string>  $usedDays
     * @param  list<string>  $except
     */
    private static function time(string $company, Appointment $appointment, ?string $placeId, TimeRange $was, CarbonImmutable $after, array $usedDays, array $except, Timezone $timezone): ?TimeRange
    {
        $eve = $timezone->localDate($after)->previous();
        $from = max(CarbonImmutable::now(), $timezone->days($eve, $eve)->start);
        $times = app(ReachableTimes::class)->first($company, $appointment->worker_user_id, $appointment->kind, $placeId, $from, (int) $was->start->diffInMinutes($was->end), count($usedDays) + 1, array_values(array_unique($except)), $after);

        return array_find($times, fn (ReachableTime $time): bool => ! in_array((string) $timezone->localDate($time->during->start), $usedDays, true))?->during;
    }

    /** Text zprávy se zástupným místem nového času; den původního termínu jen, když se s novým neplete. */
    private static function draft(Appointment $appointment, CarbonImmutable $was, CarbonImmutable $new, Timezone $timezone): string
    {
        $day = $timezone->localDate($was);
        $said = $day->compare($timezone->localDate($new)) === 0 ? '' : ' '.SpokenTime::date($day);

        // `MovableAppointment::open()` pustí jen domluvený termín a nabídku čekající na zákazníka.
        return sprintf(self::DRAFT[$appointment->state->value] ?? self::DRAFT[AppointmentState::Agreed->value], $said);
    }
}
