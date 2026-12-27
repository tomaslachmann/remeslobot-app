<?php

namespace App\Domain\Proposals\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\PersonErasure\References\CardReference;
use App\Domain\Proposals\PersonErasure\References\CardReferences;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use Illuminate\Database\Eloquent\Builder;

/**
 * Krok výmazu člověka pro návrhy (#296 díl C, texty karet z #1570, ADR 0040): karta nese jméno, kontakt nebo slova
 * člověka ve větě, ve vstupu odloženého příkazu i v odpovědi řemeslníka a tytéž údaje drží vstupy příkazů, které ji
 * založily a zodpověděly.
 *
 * Návrh patří člověku, když stojí nad jeho subjektem (místnost, zakázka, termín, záznam Zápisníku; řekne modul subjektu,
 * {@see SubjectsOfPersons}), nebo když jeho obsah nese ID člověka, některého z těch subjektů či jiné jeho věci (nabídka,
 * doklad, platba; {@see CardReference}): tak krok najde i kartu v rozhovoru řemeslníka (sloučení lidí, platba faktury,
 * poslání nabídky). Podle druhu ani subjektu se nevětví. Kartu, která člověka jen jmenuje ve větě a ID nenese, nenajde:
 * text kód nečte (ADR 0041).
 *
 * U zakázky, která mezitím přešla na jiného zákazníka, mu patří i karty nad ní a karty, které nesou její ID nebo ID věci,
 * která přešla s ní ({@see ReferencesOfJobs}), ale jen ty založené, dokud byla jeho ({@see JobTenures}, zakladatel
 * 23. 12. 2026: „Ano, v samostatném dílu (Doporučeno)“). Pozdější karty patří novému zákazníkovi. Výjimka je koncept
 * nabídky nebo faktury, který výmaz smazal, protože jeho položky jsou z doby vymazaného: s ním zmizí všechny jeho karty,
 * i z doby předchozího a dalšího zákazníka (#1569, #1570).
 *
 * Nalezené návrhy stáhne, vyprázdní i se vstupy příkazů a označí `erased_at` {@see CardContentErasure}; exekutor označený
 * návrh neprovede a vyřídí jako neprovedený ({@see ProposalExecutor}). Slova rediguje i u odmítnutého založení nad
 * subjektem člověka nebo stejného, jako karta, která už čekala.
 *
 * TODO(#1570): neprovedený příkaz ke kartě, který přijde až po výmazu nebo souběžně s ním, svá slova v záznamu nechá.
 * Příkazy ke kartám zákazníka nejmenují, takže ho {@see InvocationInput::afterRefusal()} nepozná; karta to ví (`erased_at`).
 *
 * Zámky: návrhy `FOR UPDATE` v pořadí podle ID, po zámku člověka a po zámcích, které si kroky berou předem
 * ({@see LocksBeforeErasure}: paměti, dohody, záznamy Zápisníku), i po krocích, které zamykají zakázky, nabídky, termíny
 * a náklady (pořadí registrace hlídá `ErasureStepOrderTest`). Kdo drží paměť nebo dohodu a pak sahá na návrh (zapomenutí poznámky,
 * schválené ukončení dohody), jde tedy stejným směrem. Návrh se subjektem nezamyká, takže karta založená souběžně
 * s výmazem kroku unikne.
 */
final readonly class ProposalsErasureStep implements ErasureStep
{
    public function __construct(private ProposalSubjects $subjects, private CardReferences $references, private CardContentErasure $cards, private JobTenures $tenures) {}

    public function name(): string
    {
        return 'proposals';
    }

    public function erase(ActionContext $context, Person $person, array $personIds): void
    {
        $owned = [];
        foreach ($this->subjects->all() as $subject) {
            if ($subject instanceof SubjectsOfPersons) {
                $owned[$subject->name()] = $subject->idsOfPersons($personIds);
            }
        }
        $referenced = array_map(fn (CardReference $reference): array => $reference->idsOfPersons($personIds), $this->references->all());
        $mentioned = array_merge($personIds, ...array_values($owned), ...$referenced);
        $former = array_map(fn (JobTenure $tenure): JobTenure => new JobTenure($this->withThings($tenure->jobIds), $tenure->period), $this->tenures->formerOfPersons($personIds));
        $proposals = Proposal::query()->whereNull('erased_at')
            ->where(function (Builder $theirs) use ($owned, $mentioned, $former): void {
                $theirs->whereRaw(...CardContentErasure::mentioning($mentioned));
                foreach ($owned as $type => $ids) {
                    $theirs->orWhere(fn (Builder $over) => $over->where('subject_type', $type)->whereIn('subject_id', $ids));
                }
                foreach ($former as $tenure) {
                    $theirs->orWhere(fn (Builder $during) => $during->whereRaw(...$tenure->period->condition())
                        ->where(fn (Builder $over) => $over->whereRaw(...CardContentErasure::mentioning($tenure->jobIds))->orWhereIn('subject_id', $tenure->jobIds)));
                }
            })
            ->orderBy('id')->lockForUpdate()->get();

        $this->cards->erase($context, $proposals);
        CardContentErasure::redactInputs($context, array_values($proposals->modelKeys()), array_merge(...array_values($owned)));
        foreach ($former as $tenure) {
            CardContentErasure::redactInputs($context, [], $tenure->jobIds, $tenure->period);
        }
    }

    /**
     * Zakázky a věci, které s nimi přecházejí na jiného zákazníka a karty na ně odkazují.
     *
     * @param  list<string>  $jobIds
     * @return list<string>
     */
    private function withThings(array $jobIds): array
    {
        $things = array_map(fn (CardReference $reference): array => $reference instanceof ReferencesOfJobs ? $reference->idsOfJobs($jobIds) : [], $this->references->all());

        return array_merge($jobIds, ...$things);
    }
}
