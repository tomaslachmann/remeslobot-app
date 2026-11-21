<?php

namespace App\Domain\Assistant\Context\Dossier\OpenItems\Company;

use App\Domain\Appointments\Appointment;
use App\Domain\Appointments\Calendar\PastVisits;
use App\Domain\Assistant\Context\Dossier\OpenItems\OpenItemSource;
use App\Domain\Company\Company;
use App\Domain\Jobs\Job;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\Job\JobSubject;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\ProposalWording;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * Otázky, na které řemeslník po dnešních skončených návštěvách ještě neodpověděl (#76, večerní uzávěrka): k návštěvám,
 * které dnes skončily ({@see PastVisits::finishedBetween()}), čekající otázky u jejich zákazníka položené po konci
 * návštěvy ({@see PendingProposals::ofMerged()}), se zněním.
 *
 * Bez téhle části by je porada neviděla: otázka „jak to dopadlo“ je karta nad místností zákazníka (nebo zakázkou,
 * když místnost nemá), kdežto čekající karty složky firmy jsou jen z rozhovoru vlastníka. A krok `proposed`, který
 * otázka zapíše, by v řádku zakázky vypadal jako pohyb po návštěvě. Kód jen páruje kartu s návštěvou podle místa
 * a času; o čem otázka je, čte Bára z jejího znění. Jen složka firmy (`company_wide`).
 *
 * TODO(#192): eval případ večerní uzávěrky (nezodpovězená návštěva patří mezi věci k potvrzení, součet dne, prázdný
 *   stav) chybí, protože eval druh `dossier` umí podnět jen nad místností zákazníka, ne nad firmou.
 */
final readonly class UnansweredVisitQuestions implements OpenItemSource
{
    public const string NAME = 'visit_questions_unanswered';

    public function __construct(private PastVisits $visits, private PendingProposals $pending, private ProposalWording $wording, private CompanyJobRows $rows) {}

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
        $today = $timezone->localDate($now);
        $visits = array_values($this->visits->finishedBetween($timezone->days($today, $today)->start, $now)->limit($limit)->get()->all());
        $rows = $this->rows->of(array_values(Job::query()->whereIn('id', array_unique(array_map(fn (Appointment $visit) => $visit->job_id, $visits)))->get()->all()), $now);
        $questions = [];

        foreach ($visits as $visit) {
            $row = $rows[$visit->job_id] ?? [];
            $room = $row['room_id'] ?? null;
            $subject = is_string($room) ? new SubjectRef(RoomSubject::NAME, $room) : new SubjectRef(JobSubject::NAME, $visit->job_id);
            $ends = array_map(fn (TimeRange $part) => $part->end, $visit->parts());
            if ($ends === []) {
                continue;
            }
            $endedAt = max($ends);

            foreach ($this->pending->ofMerged($subject, QuestionType::NAME) as $question) {
                if ($question->created_at !== null && $question->created_at >= $endedAt) {
                    // Dvě návštěvy u téhož zákazníka: otázka patří k té poslední před ní.
                    $questions[$question->id] = $this->item($question, $question->created_at, $visit, $row);
                }
            }
        }

        return array_slice(array_values($questions), 0, $limit);
    }

    /**
     * @param  array<string, mixed>  $row  řádek zakázky ({@see CompanyJobRows})
     * @return array<string, mixed>
     */
    private function item(Proposal $question, DateTimeInterface $askedAt, Appointment $visit, array $row): array
    {
        $text = $this->wording->of($question);

        return [
            'id' => $question->id,
            'asked_at' => IsoTimeRange::instantIn($askedAt, Company::current()->timezone),
            ...($text === null ? [] : ['text' => $text]),
            'appointment_id' => $visit->id,
            'job_id' => $visit->job_id,
            ...(isset($row['customer_name']) ? ['customer_name' => $row['customer_name']] : []),
        ];
    }
}
