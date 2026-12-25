<?php

namespace App\Domain\Assistant\References;

use App\Domain\Actions\InvocationPeriod;
use App\Domain\Appointments\Appointment;
use App\Domain\Company\Membership;
use App\Domain\Documents\Document;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\Proposals\PersonErasure\References\CardReference;
use App\Domain\Proposals\PersonErasure\References\CardReferences;
use App\Domain\Proposals\PersonErasure\References\OutlivesTenure;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Které tahy Báry s člověkem pracovaly (#1569): jediná definice pro kroky výmazu, které mažou, co tah zapsal (rozhovor,
 * texty kroků v deníku). Říkají to fakta z dat, text se nečte (ADR 0041):
 * - tah stojí nad jeho subjektem (jeho místnost, zakázka, termín; {@see SubjectsOfPersons}, stejná definice jako u návrhů),
 * - některé jeho volání nástroje neslo ID člověka, jeho subjektu nebo jiné jeho věci ({@see CardReference}: nabídka, doklad,
 *   platba, dokument) ve vstupu, ve výsledku nebo v bloku ({@see TurnReferences}); u zakázky, její nabídky, termínu a dokladu
 *   jen volání z doby, kdy byla jeho, ať ji potom dostal jiný zákazník, nebo k němu od jiného přešla
 *   ({@see JobTenures::strictlyOfPersons()}). Věc, která je o něm i po převodu zakázky, řekne sama dokdy ({@see OutlivesTenure}).
 */
final readonly class PersonTurns
{
    public function __construct(
        private ProposalSubjects $subjects,
        private CardReferences $things,
        private JobTenures $tenures,
        private TurnReferences $references,
    ) {}

    /**
     * Tahy firmy z kontextu, které pracovaly s lidmi `$personIds`.
     *
     * @param  non-empty-list<string>  $personIds
     * @return list<string>
     */
    public function of(array $personIds): array
    {
        $owned = [];
        foreach ($this->subjects->all() as $subject) {
            if ($subject instanceof SubjectsOfPersons) {
                $owned[$subject->name()] = $subject->idsOfPersons($personIds);
            }
        }
        $over = DB::table('assistant_turns')->where('company_id', CompanyContext::active())->where(function (Builder $theirs) use ($owned): void {
            $theirs->whereRaw('false');
            foreach ($owned as $type => $ids) {
                $theirs->orWhere(fn (Builder $subject) => $subject->where('subject_type', $type)->whereIn('subject_id', $ids));
            }
        });
        $things = array_merge(...array_map(fn (CardReference $reference): array => $reference->idsOfPersons($personIds), $this->things->all()));
        // Mazání je nevratné, proto zakázka i její věci (nabídka, termín, doklad) jen za dobu, kdy byla jeho: i ta současná
        // až od chvíle, kdy k němu přešla. Zakázka, která nepřecházela, období nemá.
        $timed = [];
        foreach ($this->tenures->strictlyOfPersons($personIds) as $tenure) {
            $timed[] = [$this->withThings($tenure->jobIds), $tenure->period];
            array_push($timed, ...$this->outliving($tenure));
        }
        $always = array_diff([...$personIds, ...array_merge(...array_values($owned)), ...$things], ...array_column($timed, 0));
        /** @var list<string> $found */
        $found = [...$over->pluck('id')->all(), ...$this->references->turns(array_values($always))];
        foreach ($timed as [$ids, $period]) {
            $found = [...$found, ...$this->references->turns($ids, $period)];
        }

        return array_values(array_unique($found));
    }

    /**
     * Karty, které krok návrhů vyprázdnil, a tahy, které je založily, podle člena firmy, který kartu vidí: kartu z rozhovoru
     * vidí jen jeho vlastník (RLS), proto se čtou v kontextu každého člena. Karta firmy je u všech.
     *
     * @return array<string, array<string, string|null>> ID uživatele => (ID karty => ID tahu)
     */
    public static function erasedCards(): array
    {
        /** @var list<string> $userIds */
        $userIds = Membership::query()->orderBy('user_id')->pluck('user_id')->all();
        $cards = [];
        foreach ($userIds as $userId) {
            /** @var array<string, string|null> $raisedIn */
            $raisedIn = UserContext::run($userId, fn (): array => Proposal::query()->whereNotNull('erased_at')->orderBy('id')->pluck('turn_id', 'id')->all());
            $cards[$userId] = $raisedIn;
        }

        return $cards;
    }

    /**
     * Zakázky `$jobIds` a věci, které s nimi přecházejí na jiného zákazníka: nabídky a dokumenty ({@see ReferencesOfJobs},
     * stejně jako u návrhů), termíny a doklady zakázky.
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    private function withThings(array $jobIds): array
    {
        $things = array_map(fn (CardReference $reference): array => $reference instanceof ReferencesOfJobs ? $reference->idsOfJobs($jobIds) : [], $this->things->all());
        /** @var list<string> $appointments */
        $appointments = Appointment::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();
        /** @var list<string> $documents */
        $documents = Document::query()->whereIn('job_id', $jobIds)->orderBy('id')->pluck('id')->all();

        return array_merge($jobIds, $appointments, $documents, ...$things);
    }

    /** @return list<array{list<string>, InvocationPeriod}> */
    private function outliving(JobTenure $tenure): array
    {
        return array_merge(...array_map(fn (CardReference $reference): array => $reference instanceof OutlivesTenure ? $reference->outliving($tenure) : [], $this->things->all()));
    }
}
