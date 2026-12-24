<?php

namespace App\Domain\Proposals\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Events\EventLog;
use App\Domain\Jobs\PersonErasure\JobTenure;
use App\Domain\Jobs\PersonErasure\JobTenures;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Erasure\LocksBeforeErasure;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\AnswerCardBySentence;
use App\Domain\Proposals\Actions\AnswerInConversation;
use App\Domain\Proposals\Actions\AnswerProposal;
use App\Domain\Proposals\Actions\AnswerSignedProposal;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\ReplaceEditedCard;
use App\Domain\Proposals\Actions\RequestSignature;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Internal\PayloadHash;
use App\Domain\Proposals\PersonErasure\References\CardReference;
use App\Domain\Proposals\PersonErasure\References\CardReferences;
use App\Domain\Proposals\PersonErasure\References\ReferencesOfJobs;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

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
 * nabídky, který výmaz smazal, protože jeho položky jsou z doby vymazaného: s ním zmizí všechny jeho karty,
 * i z doby předchozího a dalšího zákazníka (#1569).
 *
 * Co s návrhem udělá:
 * - otevřený stáhne ({@see Decisions::withdrawErased()}), takže na něj už nejde odpovědět a nic se podle něj neprovede;
 * - obsah, odpověď i důvod stažení vyprázdní ({@see ErasedContent}), smaže klíč skupiny (otisk věty) a žádost o podpis
 *   (slova řemeslníka) a označí návrh `erased_at`;
 * - otisk obsahu přepočítá, jen ne u karty s podpisem: podpis zařízení je nad původním otiskem a rozhodnutím, a aby šel
 *   dál ověřit, obojí zůstane (rozhodnutí orchestrátora 23. 12. 2026);
 * - schválený, který exekutor ještě neprovedl, podle značky neprovede a vyřídí jako neprovedený
 *   ({@see ProposalExecutor}): vyprázdněný obsah už neříká co;
 * - vyprázdní vstup příkazu, který návrh založil, a otisk v jeho výsledku ({@see InvocationInput::clearRecord()});
 * - ve vstupech příkazů, které návrh nahradily, stáhly, zodpověděly nebo k němu chtěly podpis, nahradí pole se slovy
 *   hodnotou `null` ({@see InvocationInput::redact()}, #1570), i u pokusů, které neprošly a událost po nich není. Totéž
 *   u odmítnutého založení nad subjektem člověka nebo stejného, jako karta, která už čekala. Rozhodnutí a otisk podepsané karty drží návrh sám, vstup
 *   `AnswerSignedProposal` je proto nepotřebuje.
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
    /** Obsah nese některé z ID jako hodnotu, v jakékoli hloubce. */
    private const string MENTIONS = "exists (select 1 from jsonb_path_query(proposals.payload, '$.**') as leaf where jsonb_typeof(leaf) = 'string' and lower(leaf #>> '{}') = any (?::text[]))";

    /** Příkazy, které nesou slova k návrhu `proposalId`: odpovědi, žádost o podpis a důvod stažení. */
    private const array SPEAKERS = [AnswerProposal::class, AnswerSignedProposal::class, AnswerInConversation::class, AnswerCardBySentence::class, RequestSignature::class, WithdrawProposal::class];

    /** Příkazy, které návrh `predecessorId` nahradily jiným a nesou jeho celý obsah. */
    private const array REPLACERS = [SupersedeProposal::class, ReplaceEditedCard::class];

    public function __construct(private ProposalSubjects $subjects, private CardReferences $references, private ErasedContent $content, private EventLog $events, private JobTenures $tenures) {}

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
                $theirs->whereRaw(self::MENTIONS, [self::uuids($mentioned)]);
                foreach ($owned as $type => $ids) {
                    $theirs->orWhere(fn (Builder $over) => $over->where('subject_type', $type)->whereIn('subject_id', $ids));
                }
                foreach ($former as $tenure) {
                    $theirs->orWhere(fn (Builder $during) => $during->whereRaw(...$tenure->period->condition())
                        ->where(fn (Builder $over) => $over->whereRaw(self::MENTIONS, [self::uuids($tenure->jobIds)])->orWhereIn('subject_id', $tenure->jobIds)));
                }
            })
            ->orderBy('id')->lockForUpdate()->get();

        $raised = $this->events->latestOf(ProposalRaised::class, array_values($proposals->modelKeys()));
        foreach ($proposals as $proposal) {
            if (in_array($proposal->status, ProposalStatus::open(), true)) {
                Decisions::withdrawErased($context, $proposal);
            }
            $payload = $this->content->payload($proposal);
            // Podpis zařízení je nad původním otiskem: s novým by už ověřit nešel.
            $hash = $proposal->signature === null ? PayloadHash::of($payload) : $proposal->payload_hash;
            Proposal::query()->whereKey($proposal->id)->update([
                'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR),
                'payload_hash' => $hash,
                'answer' => self::json($this->content->answer($proposal)),
                'withdrawal' => self::json($this->content->withdrawal($proposal)),
                'signature_request' => null,
                'group_key' => null,
                'erased_at' => now(),
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);
            // Návrh z nahrazení nebo obnovení založil jiný příkaz: nahrazení rediguje {@see self::redactInputs()}, obnovení obsah ve vstupu nemá.
            if (isset($raised[$proposal->id])) {
                InvocationInput::clearRecord($context, $raised[$proposal->id]->causationId, RaiseProposal::class, ['payload_hash' => $hash]);
            }
        }
        self::redactInputs($context, array_values($proposals->modelKeys()), array_merge(...array_values($owned)));
        foreach ($former as $tenure) {
            self::redactInputs($context, [], $tenure->jobIds, $tenure->period);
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

    /**
     * Slova ve vstupech příkazů k návrhům `$proposalIds` a k návrhům, které nevznikly: nad subjekty `$subjectIds`, nebo
     * protože stejný z `$proposalIds` už čekal ({@see RaiseProposal::ALREADY_PENDING}; karta v rozhovoru řemeslníka).
     * `$during` omezí vstupy na období, kdy subjekty člověku patřily.
     *
     * @param  list<string>  $proposalIds
     * @param  list<string>  $subjectIds
     */
    private static function redactInputs(ActionContext $context, array $proposalIds, array $subjectIds, InvocationPeriod $during = new InvocationPeriod): void
    {
        InvocationInput::redact($context, RaiseProposal::class, ['subjectId' => $subjectIds], ['pending_proposal_id' => $proposalIds], during: $during);
        foreach (self::REPLACERS as $command) {
            InvocationInput::redact($context, $command, ['predecessorId' => $proposalIds, 'replacement.subjectId' => $subjectIds], ['proposal_id' => $proposalIds], ['payload_hash'], during: $during);
        }
        foreach (self::SPEAKERS as $command) {
            InvocationInput::redact($context, $command, ['proposalId' => $proposalIds], during: $during);
        }
    }

    /** @param  list<string>  $ids */
    private static function uuids(array $ids): string
    {
        return '{'.implode(',', array_map(strtolower(...), $ids)).'}';
    }

    /** @param  array<string, mixed>|null  $content */
    private static function json(?array $content): ?string
    {
        return $content === null ? null : json_encode((object) $content, JSON_THROW_ON_ERROR);
    }
}
