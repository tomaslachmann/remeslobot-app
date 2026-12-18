<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Calendar;

use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\Observations\AppointmentChanges\AppointmentChanges;
use App\Domain\Assistant\Context\Dossier\OpenItems\Company\CompanyJobRows;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Assistant\Subjects\HistoryEnvelope;
use App\Domain\Calendar\Entries\Absence\AbsenceEntries;
use App\Domain\Company\Company;
use App\Domain\Jobs\JobLookup;
use App\Domain\Rooms\RoomTimeline;
use Carbon\CarbonImmutable;

/**
 * Co se stalo za nepřítomnost (#1610): v den návratu (`returns_today`) složka firmy ponese změny termínů a zprávy
 * zákazníků u otevřených zakázek od prvního dne nepřítomnosti. Složka firmy je jinak nemá (změny termínů a zprávy
 * jsou ve složce zakázky a místnosti), a tak by shrnutí v den návratu o zrušeném termínu nic nevědělo. Neprojde nic
 * nového: bere existující zdroje ({@see AppointmentChanges}, {@see RoomTimeline}) nad zakázkami firmy. Co z toho je
 * důležité, kód neposuzuje, vybírá Bára. Jen složka firmy (`company_wide`); mimo den návratu nic.
 */
final readonly class AbsenceHappenings implements OpenItemSource
{
    public const string NAME = 'during_absence';

    /** Nejvýš tolik zakázek a u každé tolik změn termínů i zpráv. */
    private const int JOBS = 10;

    private const int PER_JOB = 5;

    public function __construct(
        private AbsenceEntries $absences,
        private JobLookup $jobs,
        private CompanyJobRows $rows,
        private AppointmentChanges $changes,
        private RoomTimeline $timeline,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function of(array $focus, CarbonImmutable $now, int $limit): array
    {
        if (! isset($focus['company_wide'])) {
            return [];
        }
        $timezone = Company::current()->timezone;
        $returned = array_values(array_filter($this->absences->around($timezone->localDate($now)), fn (array $absence) => $absence['returns_today']));
        if ($returned === []) {
            return [];
        }
        $since = CarbonImmutable::parse(min(array_column($returned, 'first_day')), $timezone->name)->utc();
        $found = [];
        $rooms = [];
        foreach ($this->rows->of($this->jobs->open(self::JOBS), $now) as $jobId => $job) {
            $about = ['job_id' => $jobId, 'customer_name' => $job['customer_name'] ?? null];
            foreach ($this->changes->of([...$focus, 'job_id' => $jobId], $since, $timezone, self::PER_JOB) as $change) {
                $found[] = ['kind' => 'appointment_change', ...$about, ...$change];
            }
            // Zprávy místnosti zákazníka (ne kapitoly zakázky: příchozí zpráva zakázku mít nemusí), každá místnost jednou.
            // `job_id` u zprávy je proto jen první zakázka zákazníka, i když se zpráva může týkat jiné jeho zakázky.
            $room = $job['room_id'] ?? null;
            foreach (is_string($room) && ! in_array($room, $rooms, true) ? $this->timeline->since($room, null, $since, self::PER_JOB) : [] as $message) {
                $found[] = ['kind' => 'message', ...$about, ...HistoryEnvelope::of($message, $timezone), ...Dossier::shortened('body', $message->body)];
            }
            $rooms[] = is_string($room) ? $room : '';
        }
        usort($found, fn (array $a, array $b) => strcmp(self::at($a), self::at($b)));

        return array_slice($found, -$limit);
    }

    /** @param  array<string, mixed>  $row */
    private static function at(array $row): string
    {
        $at = $row['at'] ?? $row['received_at'] ?? '';

        return is_string($at) ? $at : '';
    }
}
