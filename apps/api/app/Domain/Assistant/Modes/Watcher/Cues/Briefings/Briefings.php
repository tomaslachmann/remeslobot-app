<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\Briefings;

use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\AssistantCue;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Assistant\Modes\Watcher\Cues\CueStatus;
use App\Domain\Calendar\CalendarSettings;
use App\Domain\Company\Company;
use App\Domain\Events\CueSubject;
use App\Domain\Rules\Kinds\BriefingTime\BriefingTimeKind;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTargets;
use App\Support\Time\HolidayCalendar;
use App\Support\Time\LocalDate;
use App\Support\Time\WorkingDays;
use App\Support\Time\WorkingHours;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Najde poradu, do které se dá sloučit: nejbližší ještě nezpracovanou v pracovní den firmy, jedna
 * porada na firmu podle firemního týdne. Vrací akci, která ji najde nebo založí (`source_ref`).
 *
 * Poradu v `due_at` budí plánovač. Do té doby čeká i se sloučenými podněty. Čas porad je dohoda řemeslníka
 * (`briefing_time`, #260), bez ní 7:00 a 18:00 v časovém pásmu firmy.
 */
final readonly class Briefings
{
    /**
     * Jak dlouho po svém čase se porada ještě dožene (rozhodnutí manažera 8. 11. 2026). Krátký výpadek
     * se dožene, ale ranní poradu nikdo nedělá ve 23:30.
     */
    private const int CATCH_UP_HOURS = 2;

    public function __construct(private HolidayCalendar $holidays, private RulesInEffect $rules, private RuleTargets $targets) {}

    public function morning(CarbonImmutable $now): RecordCue
    {
        return $this->next('morning', $now);
    }

    public function evening(CarbonImmutable $now): RecordCue
    {
        return $this->next('evening', $now);
    }

    public function isMorning(AssistantCue $cue): bool
    {
        return self::is('morning', $cue);
    }

    public function isEvening(AssistantCue $cue): bool
    {
        return self::is('evening', $cue);
    }

    /**
     * Porady, na které teď v pracovní den řemeslníka přišel čas, nejdéle {@see self::CATCH_UP_HOURS}
     * hodiny po něm. Porada se sloučenými podněty vzniká dřív ({@see self::next()}) a probudí se vždy.
     *
     * @return list<RecordCue>
     */
    public function forToday(CarbonImmutable $now): array
    {
        $company = Company::current();
        $date = $company->timezone->localDate($now);

        if ($this->hours($company)->on($date, $this->holidays) === []) {
            return [];
        }
        $times = $this->times($now);
        $records = array_map(fn (string $period) => $this->record($company, $date, $period, $times), array_keys(BriefingTimeKind::DEFAULT));

        return array_values(array_filter($records, fn (RecordCue $record) => self::isTimeFor($record, $now)));
    }

    /** Je na poradu s tímhle časem už pozdě? */
    public static function isPastCatchUp(CarbonImmutable $dueAt, CarbonImmutable $now): bool
    {
        return $now > $dueAt->addHours(self::CATCH_UP_HOURS);
    }

    /** Kolik porad má firma za den. */
    public static function perDay(): int
    {
        return count(BriefingTimeKind::DEFAULT);
    }

    /**
     * Nejbližší porada `$period`, do které se dá sloučit, s časem z dohody, která platí teď. Okraj změny času (#260):
     * porada, která už čeká se starým časem, se nepřeplánuje; po posunu na dřívější čas (7:00 na 6:00) v 6:30 nový
     * dnešní čas už minul, takže nové podněty jdou až do zítřejší porady a dnešní čekající dostane jen to, co už má.
     */
    private function next(string $period, CarbonImmutable $now): RecordCue
    {
        $company = Company::current();
        $hours = $this->hours($company);
        $date = $company->timezone->localDate($now);
        $times = $this->times($now);

        // Dní se projde konečně mnoho: každý další už zpracovanou poradu nemá.
        while (true) {
            $record = $this->record($company, $date, $period, $times);
            if (CarbonImmutable::parse($record->dueAt) >= $now && $this->isOpen($hours, $date)
                && ! AssistantCue::query()->where('kind', CueKind::Clock)->where('source_ref', $record->sourceRef)
                    ->where('status', '!=', CueStatus::Pending)->exists()) {
                return $record;
            }

            $date = WorkingDays::next($hours, $date, $this->holidays) ?? $date->next();
        }
    }

    /** Dohoda o čase porad, která platí teď (bez ní výchozí věta druhu s výchozími časy). */
    private function times(CarbonImmutable $now): RuleInEffect
    {
        return $this->rules->of(BriefingTimeKind::NAME, $this->targets->company(), $now) ?? throw new LogicException('Druh briefing_time nemá výchozí větu.');
    }

    /** Čas porady `$period` dne `$date` v pásmu firmy z kontextu, podle dohody platné v `$now`; sdílí ho i podnět po splatnosti (#1519). */
    public function at(LocalDate $date, string $period, CarbonImmutable $now): CarbonImmutable
    {
        return self::occurrence(Company::current(), $date, $period, $this->times($now));
    }

    /** První pracovní den firmy z kontextu od `$date` včetně; bez pracovního dne do roka (prázdný týden) `$date` samo, jako {@see self::isOpen()}. */
    public function workdayFrom(LocalDate $date): LocalDate
    {
        return WorkingDays::shift($this->hours(Company::current()), $date, 0, $this->holidays) ?? $date;
    }

    private static function occurrence(Company $company, LocalDate $date, string $period, RuleInEffect $times): CarbonImmutable
    {
        [$dueAt] = $company->timezone->day($date)->occurrences(BriefingTimeKind::time($times, $period));

        return $dueAt;
    }

    private function record(Company $company, LocalDate $date, string $period, RuleInEffect $times): RecordCue
    {
        return new RecordCue(CueSubject::COMPANY, $company->id, CueKind::Clock, self::sourceRef($period, (string) $date), self::occurrence($company, $date, $period, $times)->toIso8601ZuluString('microsecond'), (string) $date);
    }

    private static function isTimeFor(RecordCue $record, CarbonImmutable $now): bool
    {
        $dueAt = CarbonImmutable::parse($record->dueAt);

        return $dueAt <= $now && ! self::isPastCatchUp($dueAt, $now);
    }

    private function hours(Company $company): WorkingHours
    {
        $week = CalendarSettings::query()->first()?->working_hours;

        return $week === null ? WorkingHours::default($company->timezone) : WorkingHours::fromArray($company->timezone, $week);
    }

    /** Cíl sloučení je pracovní den. Bez pracovního dne do roka (prázdný týden) stačí kalendářní: konzument firmy se kvůli tomu nesmí zastavit (ADR 0038). */
    private function isOpen(WorkingHours $hours, LocalDate $date): bool
    {
        return $hours->on($date, $this->holidays) !== [] || WorkingDays::next($hours, $date, $this->holidays) === null;
    }

    private static function is(string $period, AssistantCue $cue): bool
    {
        return $cue->kind === CueKind::Clock && $cue->source_ref === self::sourceRef($period, $cue->local_date);
    }

    private static function sourceRef(string $period, string $date): string
    {
        return "briefing:{$period}:{$date}";
    }
}
