<?php

namespace App\Domain\Assistant\Context\Dossier;

use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Calendar\CalendarNotConfigured;
use App\Domain\Calendar\CompanyCalendar;
use App\Domain\Company\Company;
use App\Domain\Company\Membership;
use App\Domain\Rooms\Outbound\Limits\Initiated\InitiatedLimit;
use App\Domain\Rooms\Outbound\QuietHours;
use App\Domain\Rooms\Outbound\Settings\InitiationWindow;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;

/**
 * Čas ve složce (CONTEXT: Složka, Tiché hodiny, Úsporný režim): kolik je u firmy hodin, kdy
 * řemeslník pracuje, kdy smí Bára zákazníkovi sama napsat, kolik takových zpráv mu dnes odešlo
 * a jestli firma neběží v úsporném režimu (`company_mode`). Jen fakta; hranice hlídá kód při odeslání, ne model.
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class DossierClock
{
    /** Dny týdne podle ISO (1 = pondělí), jak je píše člověk. */
    private const array WEEKDAYS = [1 => 'po', 2 => 'út', 3 => 'st', 4 => 'čt', 5 => 'pá', 6 => 'so', 7 => 'ne'];

    public function __construct(private CompanyCalendar $calendar, private InitiatedLimit $limit) {}

    /**
     * @param  string|null  $roomId  místnost zákazníka; bez ní (firma) se zahajované zprávy nepočítají
     * @return array<string, mixed>
     */
    public function of(?string $roomId, CarbonImmutable $now): array
    {
        $company = Company::current();
        $timezone = $company->timezone;

        return [
            'now' => IsoTimeRange::instantIn($now, $timezone),
            ...TurnClock::day($now->setTimezone($timezone->name)),
            'working_hours' => $this->workingHours($company, $now),
            'quiet_hours' => [
                'you_may_write_first' => self::week(InitiationWindow::of($company)),
                // Zeď, kterou žádné nastavení nepřebije: mimo ni Bára sama nepíše nikdy ({@see QuietHours::wall()}).
                'never_write_first_outside' => self::week(QuietHours::wall($company)),
            ],
            ...($roomId === null ? [] : ['written_first_today' => [
                // Den stropu na hodinách databáze, jako ho počítá převzetí (#756 A5).
                'sent' => $this->limit->sentOn($roomId, (string) $timezone->localDate(app(RoomTimeline::class)->clock())),
                'of' => InitiatedLimit::PER_DAY,
            ]]),
            // Stav firmy vůči předplatnému; `reduced` je úsporný režim.
            'company_mode' => $company->mode->value,
        ];
    }

    /**
     * Pracovní doba vlastníka firmy z kalendáře; `null`, když kalendář nastavený není.
     * TODO(#596): člověk přiřazený k místnosti nebo zakázce místo vlastníka.
     *
     * @return list<string>|null
     */
    private function workingHours(Company $company, CarbonImmutable $now): ?array
    {
        $owner = Membership::eldestOwner($company->id);
        $known = $owner === null ? null : $this->calendar->known($owner, new TimeRange($now, $now->addMinute()));

        return $known === null || $known instanceof CalendarNotConfigured ? null : self::week($known->snapshot->workingHours);
    }

    /**
     * Týden jako „po 08:00–18:00“, den bez úseku chybí; svátky vynechává okno samo.
     *
     * @return list<string>
     */
    private static function week(WorkingHours $hours): array
    {
        $days = [];
        foreach ($hours->toArray() as $day => $ranges) {
            foreach ($ranges as [$from, $to]) {
                $days[] = (self::WEEKDAYS[$day] ?? (string) $day)." {$from}–{$to}";
            }
        }

        return $days;
    }
}
