<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Calendar\Entries\BusyTime\BusyTimeEntries;
use App\Domain\Calendar\Events\BusyTimeRecorded;
use App\Domain\Calendar\Internal\CalendarRecords;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zapíše čas, který řemeslník řekl větou jako obsazený (#313) nebo si ho v detailu volného okna nechal pro sebe
 * („Nech mi volno“, #610), do `busy_times` jeho členství. Čas přijde jako strukturované hodnoty; akce hlídá jen meze: obsazení musí skončit v budoucnu,
 * nejvýš {@see self::MAX_DAYS} dní dlouhé a nejvýš {@see CalendarRecords::MAX_AHEAD_DAYS} dní dopředu. Důvod se
 * neukládá a zákazník ho nikdy neuvidí: kalendář zná jen čas.
 *
 * Nic nepřesouvá ani neruší: domluvené termíny v tom čase zůstanou. U věty je řemeslníkovi řekne tah; detail okna
 * zapisuje přes `LeaveWindowFree`, která okno s termínem odmítne.
 * Zapisuje člen, a to jen sám sobě, i přes parťáka; zákazník ne. Zápis nic neposílá ven.
 */
final readonly class RecordBusyTime implements Action, CustomerNever, FreeForUser
{
    public const int MAX_DAYS = 31;

    public function __construct(public string $workerUserId, public TimeRange $during) {}

    /**
     * @throws Rejection `own_busy_time_only`, `busy_time_in_past`, `busy_time_too_long`, `busy_time_too_far`
     */
    public function handle(ActionContext $context): array
    {
        CalendarRecords::assertOwnEntry($context, $this->workerUserId, 'own_busy_time_only', 'Obsazený čas si zapisuje člen jen sám sobě.');
        self::assertBounds($this->during, CarbonImmutable::now());
        $member = CalendarRecords::activeMember($this->workerUserId);

        $id = (string) Str::uuid7();
        DB::insert(
            "insert into busy_times (id, company_id, membership_id, source, during, created_at, updated_at) values (?, ?, ?, ?, tstzrange(?, ?, '[)'), now(), now())",
            [$id, $context->companyId(), $member->id, BusyTimeEntries::SAID, $this->during->start->toIso8601String(), $this->during->end->toIso8601String()],
        );
        $context->record(BusyTimeRecorded::class, $id, ['membership_id' => $member->id, ...IsoTimeRange::toFieldsIn($this->during, CalendarRecords::company()->timezone)]);

        return ['busy_time_id' => $id, 'starts_unix' => $this->during->start->getTimestamp(), 'ends_unix' => $this->during->end->getTimestamp()];
    }

    /** @throws Rejection */
    private static function assertBounds(TimeRange $during, CarbonImmutable $now): void
    {
        if ($during->end <= $now) {
            throw new Rejection('busy_time_in_past', 'Obsazený čas už skončil, zapisuje se jen to, co ještě nenastalo.');
        }
        if ($during->start > $now->addDays(CalendarRecords::MAX_AHEAD_DAYS)) {
            throw new Rejection('busy_time_too_far', 'Obsazený čas je nejvýš '.CalendarRecords::MAX_AHEAD_DAYS.' dní dopředu.');
        }
        if ($during->start->addDays(self::MAX_DAYS) < $during->end) {
            throw new Rejection('busy_time_too_long', 'Obsazený čas je nejvýš '.self::MAX_DAYS.' dní dlouhý. Delší nepřítomnost je jiná věc než obsazeno.');
        }
    }
}
