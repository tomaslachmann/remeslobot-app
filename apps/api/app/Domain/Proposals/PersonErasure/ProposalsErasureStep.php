<?php

namespace App\Domain\Proposals\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Events\EventLog;
use App\Domain\People\Erasure\ErasureStep;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Execution\ProposalExecutor;
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Internal\PayloadHash;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectsOfPersons;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Krok výmazu člověka pro návrhy (#296 díl C, texty karet z #1570, ADR 0040): karta nese jméno, kontakt nebo slova
 * člověka ve větě, ve vstupu odloženého příkazu i v odpovědi řemeslníka a tytéž údaje drží vstup příkazu, který ji
 * založil ({@see RaiseProposal}).
 *
 * Návrh patří člověku, když stojí nad jeho subjektem (místnost, zakázka, termín, záznam Zápisníku; řekne modul subjektu,
 * {@see SubjectsOfPersons}), nebo když jeho obsah nese ID člověka či některého z těch subjektů: tak krok najde i kartu
 * v rozhovoru řemeslníka (sloučení lidí, fakturační údaje, přiřazení místnosti). Podle druhu ani subjektu se nevětví.
 * Kartu, která člověka jen jmenuje ve větě a ID nenese, nenajde: text kód nečte (ADR 0041).
 *
 * Co s návrhem udělá:
 * - otevřený stáhne ({@see Decisions::withdrawErased()}), takže na něj už nejde odpovědět a nic se podle něj neprovede;
 * - obsah a odpověď vyprázdní ({@see ErasedContent}), přepočítá otisk obsahu, smaže klíč skupiny (otisk věty) a žádost
 *   o podpis (slova řemeslníka) a označí návrh `erased_at`;
 * - schválený, který exekutor ještě neprovedl, podle značky neprovede a vyřídí jako neprovedený
 *   ({@see ProposalExecutor}): vyprázdněný obsah už neříká co;
 * - vyprázdní vstup příkazu, který návrh založil, a otisk v jeho výsledku ({@see InvocationInput::clearRecord()}).
 *
 * Zámky: návrhy `FOR UPDATE` v pořadí podle ID, až po zámku člověka. Exekutor zamyká ve stejném pořadí (příkaz zamkne
 * člověka, návrh až vyřízení). Návrh se subjektem nezamyká, takže karta založená souběžně s výmazem kroku unikne.
 */
final readonly class ProposalsErasureStep implements ErasureStep
{
    /** Obsah nese některé z ID jako hodnotu, v jakékoli hloubce. */
    private const string MENTIONS = "exists (select 1 from jsonb_path_query(proposals.payload, '$.**') as leaf where jsonb_typeof(leaf) = 'string' and lower(leaf #>> '{}') = any (?::text[]))";

    public function __construct(private ProposalSubjects $subjects, private ErasedContent $content, private EventLog $events) {}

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
        $mentioned = '{'.implode(',', array_map(strtolower(...), [...$personIds, ...array_merge([], ...array_values($owned))])).'}';
        $proposals = Proposal::query()->whereNull('erased_at')
            ->where(function (Builder $theirs) use ($owned, $mentioned): void {
                $theirs->whereRaw(self::MENTIONS, [$mentioned]);
                foreach ($owned as $type => $ids) {
                    $theirs->orWhere(fn (Builder $over) => $over->where('subject_type', $type)->whereIn('subject_id', $ids));
                }
            })
            ->orderBy('id')->lockForUpdate()->get();

        $raised = $this->events->latestOf(ProposalRaised::class, array_values($proposals->map(fn (Proposal $proposal): string => $proposal->id)->all()));
        foreach ($proposals as $proposal) {
            if (in_array($proposal->status, ProposalStatus::open(), true)) {
                Decisions::withdrawErased($context, $proposal);
            }
            $payload = $this->content->of($proposal, $proposal->payload);
            $hash = PayloadHash::of($payload);
            Proposal::query()->whereKey($proposal->id)->update([
                'payload' => json_encode((object) $payload, JSON_THROW_ON_ERROR),
                'payload_hash' => $hash,
                'answer' => $proposal->answer === null ? null : json_encode((object) $this->content->of($proposal, $proposal->answer), JSON_THROW_ON_ERROR),
                'signature_request' => null,
                'group_key' => null,
                'erased_at' => now(),
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
            ]);
            // Návrh z nahrazení nebo obnovení založil jiný příkaz; jeho vstup tahle značka nepokrývá (#1570).
            if (isset($raised[$proposal->id])) {
                InvocationInput::clearRecord($context, $raised[$proposal->id]->causationId, RaiseProposal::class, ['payload_hash' => $hash]);
            }
        }
    }
}
