<?php

namespace App\Domain\Proposals\Types\Question\Contents\ContactJob;

use App\Domain\Jobs\Job;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\ContactJob\ContactJobQuestion;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\Types\Question\QuestionType;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Karta „Které zakázky se to týká?“ ({@see ContactJobContent}), jak ji založí příjem zprávy a jak ji kód pozná podle místnosti. */
final readonly class ContactJobCard implements ContactJobQuestion
{
    /** Kdo píše a co; bez textu (jen příloha) {@see self::WROTE}. */
    private const string QUOTED = '%s píše: „%s“';

    private const string WROTE = '%s píše.';

    /** Názvy zakázek jsou v uvozovkách, protože kód je neskloňuje (ADR 0041). */
    private const string QUESTION = 'Je kontaktní osobou u zakázek %s. Které zakázky se to týká?';

    /** Kolik ze zprávy karta ukáže; celá je v místnosti. */
    private const int EXCERPT = 300;

    public function card(RoomMessage $message, array $jobIds): RaiseProposal
    {
        $jobs = self::labelled(Job::query()->whereKey($jobIds)->with('customer.identifiers')->get()
            ->sortBy(fn (Job $job) => array_search($job->id, $jobIds, true))->values());
        $contact = Person::query()->with('identifiers')->findOrFail($message->author_person_id);
        $name = $contact->shownName() ?? 'Kontaktní osoba';
        $words = Str::limit(Str::squish($message->body), self::EXCERPT, '…');
        $question = sprintf(self::QUESTION, Arr::join(array_map(fn (array $job): string => "„{$job['label']}“", $jobs), ', ', ' a '));

        return new RaiseProposal(
            QuestionType::NAME,
            RoomSubject::NAME,
            $message->room_id,
            [
                'kind' => ContactJobContent::NAME,
                'text' => ($words === '' ? sprintf(self::WROTE, $name) : sprintf(self::QUOTED, $name, $words)).' '.$question,
                'question' => sprintf(self::WROTE, $name).' '.$question,
                'message_id' => $message->id,
                'contact_person_id' => $contact->id,
                'jobs' => $jobs,
            ],
            "contact_job:{$message->id}",
            groupKey: RaiseProposal::groupKey(QuestionType::NAME, new SubjectRef(RoomSubject::NAME, $message->room_id), ContactJobContent::NAME),
        );
    }

    public function asked(string $roomId): bool
    {
        return RoomSubject::in($roomId)->where('type', QuestionType::NAME)->where('payload->kind', ContactJobContent::NAME)
            ->where(fn (Builder $query) => $query->whereIn('status', ProposalStatus::open())
                ->orWhere(fn (Builder $answered) => $answered->where('status', ProposalStatus::Answered)->whereNull('outcome')))
            ->exists();
    }

    public function roomOf(string $proposalId): ?string
    {
        return Proposal::query()->whereKey($proposalId)->where('type', QuestionType::NAME)->where('payload->kind', ContactJobContent::NAME)->first()?->subject_id;
    }

    /**
     * Popisky zakázek: název, jak je. Stejný název u víc zakázek rozliší jejich zákazník; dvě stejnojmenné zakázky téhož
     * zákazníka jsou jedno tlačítko, zpráva by šla do téže místnosti.
     *
     * @param  Collection<int, Job>  $jobs
     * @return list<array{job_id: string, customer_id: string, label: string}>
     */
    private static function labelled(Collection $jobs): array
    {
        $jobs = $jobs->unique(fn (Job $job): string => "{$job->customer_person_id}:{$job->title}")->values();
        $titles = array_count_values([...$jobs->map(fn (Job $job): string => $job->title)->all(), ContactJobContent::NONE]);

        return array_values($jobs->map(fn (Job $job): array => [
            'job_id' => $job->id,
            'customer_id' => $job->customer_person_id,
            'label' => $titles[$job->title] === 1 ? $job->title : "{$job->title} ({$job->customer?->cardLabel()})",
        ])->all());
    }
}
