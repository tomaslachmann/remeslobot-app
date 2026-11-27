<?php

namespace App\Domain\Calendar\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\CustomerNever\CustomerNever;
use App\Domain\Actions\Risk\FreeForUser\FreeForUser;
use App\Domain\Calendar\Absence;
use App\Domain\Calendar\Events\AbsenceRecorded;
use App\Domain\Calendar\Internal\CalendarRecords;
use App\Domain\Calendar\Stored\Absence\MemberAbsence;
use App\Domain\Company\Company;
use App\Support\Time\LocalDate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Zapíše nepřítomnost z věty řemeslníka (#314, „Do pátku jsem pryč“): celé dny od `$firstDay` do dne před
 * `$returnDate` v pásmu firmy ({@see Absence}). Dny určil model a poslal je strukturovaně; akce hlídá jen meze:
 * návrat po začátku, nepřítomnost ještě neskončila, začíná nejvýš {@see CalendarRecords::MAX_AHEAD_DAYS} dní dopředu
 * a trvá nejvýš {@see self::MAX_DAYS} dní. Důvod se neukládá. Překrývající se nepřítomnosti se neslučují: parťák
 * nabízí od nejpozdějšího návratu. Nic nepřesouvá ani neruší, domluvené termíny řekne řemeslníkovi tah.
 * Zapisuje člen jen sám sobě, zákazník ne; zápis nic neposílá ven.
 */
final readonly class RecordAbsence implements Action, CustomerNever, FreeForUser
{
    public const int MAX_DAYS = 366;

    public function __construct(public string $workerUserId, public LocalDate $firstDay, public LocalDate $returnDate) {}

    /**
     * @throws Rejection `own_absence_only`, `absence_return_before_start`, `absence_in_past`, `absence_too_far`, `absence_too_long`
     */
    public function handle(ActionContext $context): array
    {
        CalendarRecords::assertOwnEntry($context, $this->workerUserId, 'own_absence_only', 'Nepřítomnost si zapisuje člen jen sám sobě.');
        self::assertBounds($this->firstDay, $this->returnDate, Company::current()->today());
        $member = CalendarRecords::activeMember($this->workerUserId);

        $id = (string) Str::uuid7();
        DB::insert(
            "insert into absences (id, company_id, membership_id, state, version, during, created_at, updated_at) values (?, ?, ?, ?, 1, daterange(?::date, ?::date, '[)'), now(), now())",
            [$id, $context->companyId(), $member->id, MemberAbsence::ACTIVE, (string) $this->firstDay, (string) $this->returnDate],
        );
        $context->record(AbsenceRecorded::class, $id, ['membership_id' => $member->id]);

        // Čas, který nepřítomnost zabírá (půlnoc prvního dne až půlnoc dne návratu v pásmu firmy), jako u zrušení ({@see CancelCalendarEntry}).
        $during = Company::current()->timezone->days($this->firstDay, $this->returnDate->previous());

        return ['absence_id' => $id, 'starts_unix' => $during->start->getTimestamp(), 'ends_unix' => $during->end->getTimestamp()];
    }

    /** @throws Rejection */
    private static function assertBounds(LocalDate $first, LocalDate $return, LocalDate $today): void
    {
        if ($first->compare($return) >= 0) {
            throw new Rejection('absence_return_before_start', 'Den návratu musí být po prvním dni nepřítomnosti.');
        }
        if ($return->compare($today) <= 0) {
            throw new Rejection('absence_in_past', 'Nepřítomnost už skončila, zapisuje se jen ta, která trvá nebo teprve přijde.');
        }
        if ($first->compare($today->plusDays(CalendarRecords::MAX_AHEAD_DAYS)) > 0) {
            throw new Rejection('absence_too_far', 'Nepřítomnost začíná nejvýš '.CalendarRecords::MAX_AHEAD_DAYS.' dní dopředu.');
        }
        if ($return->compare($first->plusDays(self::MAX_DAYS)) > 0) {
            throw new Rejection('absence_too_long', 'Nepřítomnost trvá nejvýš '.self::MAX_DAYS.' dní.');
        }
    }
}
