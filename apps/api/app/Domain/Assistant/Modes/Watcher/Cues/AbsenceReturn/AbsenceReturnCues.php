<?php

namespace App\Domain\Assistant\Modes\Watcher\Cues\AbsenceReturn;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Assistant\Modes\Watcher\Cues\Actions\RecordCue;
use App\Domain\Assistant\Modes\Watcher\Cues\Briefings\Briefings;
use App\Domain\Assistant\Modes\Watcher\Cues\CueKind;
use App\Domain\Calendar\Events\AbsenceRecorded;
use App\Domain\Calendar\Stored\Absence\MemberAbsence;
use App\Domain\Events\Consumer;
use App\Domain\Events\CueSubject;
use App\Domain\Events\StartFrom;
use App\Domain\Events\StoredEvent;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;

/**
 * Den návratu z nepřítomnosti je časovaný podnět (#1610, story #80): při zápisu nepřítomnosti se nad firmou založí odložený
 * podnět `timer` na ráno dne návratu v pásmu firmy (čas ranní porady, dohoda `briefing_time`, bez ní 7:00), ze kterého Bára
 * řemeslníkovi shrne, co se mezitím dělo. Co shrnout a jestli vůbec, rozhodne ona nad složkou, kód jen budí.
 *
 * Jeden podnět na nepřítomnost: `source_ref` je `absence:{id}:return` (UNIQUE), druhé zpracování téže události nic nezaloží.
 * Ukončenou nepřítomnost nebo takovou, na kterou navazuje další, zahodí stráž ({@see Guards\AbsenceReturn\AbsenceReturnGuard}).
 * Prodloužení je zrušení a nový zápis, takže nový podnět vznikne na nový den návratu.
 */
final readonly class AbsenceReturnCues implements Consumer
{
    private const string PREFIX = 'absence:';

    private const string SUFFIX = ':return';

    public function __construct(private Actions $actions, private Briefings $briefings) {}

    public function name(): string
    {
        return 'assistant.absence_return_cues';
    }

    public function startsAt(): StartFrom
    {
        return StartFrom::Now;
    }

    public function handle(StoredEvent $event): void
    {
        if (! $event->is(AbsenceRecorded::class)) {
            return;
        }
        $absence = MemberAbsence::query()->whereKey($event->aggregateId)->first();
        if ($absence === null) {
            return;
        }
        $day = LocalDate::fromString($absence->return_date);

        $this->actions->run(Actor::system($event->companyId), new RecordCue(
            CueSubject::COMPANY,
            $event->companyId,
            CueKind::Timer,
            self::sourceRef($absence->id),
            $this->briefings->at($day, 'morning', CarbonImmutable::now())->toIso8601ZuluString('microsecond'),
            (string) $day,
        ));
    }

    public static function sourceRef(string $absenceId): string
    {
        return self::PREFIX.$absenceId.self::SUFFIX;
    }

    /** ID nepřítomnosti, ze které podnět vznikl; `null`, když `$sourceRef` není podnět dne návratu. */
    public static function absenceId(string $sourceRef): ?string
    {
        return str_starts_with($sourceRef, self::PREFIX) && str_ends_with($sourceRef, self::SUFFIX)
            ? substr($sourceRef, strlen(self::PREFIX), -strlen(self::SUFFIX))
            : null;
    }
}
