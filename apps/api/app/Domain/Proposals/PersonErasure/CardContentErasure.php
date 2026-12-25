<?php

namespace App\Domain\Proposals\PersonErasure;

use App\Domain\Actions\ActionContext;
use App\Domain\Actions\InvocationInput;
use App\Domain\Actions\InvocationPeriod;
use App\Domain\Actions\Rejection;
use App\Domain\Events\EventLog;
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
use App\Domain\Proposals\Internal\Decisions;
use App\Domain\Proposals\Internal\PayloadHash;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Vyprázdnění karet a vstupů příkazů, které je založily a zodpověděly (#296 díl C, #1570, ADR 0040). Jediné místo, které
 * to dělá: karty vymazávaného člověka mu předá krok výmazu ({@see ProposalsErasureStep}), karty dokladu vystaveného až
 * po výmazu jeho vystavení ({@see self::afterIssue()}, #297).
 *
 * Co s návrhem udělá:
 * - otevřený stáhne ({@see Decisions::withdrawErased()}), takže na něj už nejde odpovědět a nic se podle něj neprovede;
 * - obsah, odpověď i důvod stažení vyprázdní ({@see ErasedContent}), smaže klíč skupiny (otisk věty) a žádost o podpis
 *   (slova řemeslníka);
 * - otisk obsahu přepočítá, jen ne u karty s podpisem: podpis zařízení je nad původním otiskem a rozhodnutím, a aby šel
 *   dál ověřit, obojí zůstane (rozhodnutí orchestrátora 23. 12. 2026);
 * - vyprázdní vstup příkazu, který návrh založil, a otisk v jeho výsledku ({@see InvocationInput::clearRecord()});
 * - ve vstupech příkazů, které návrh nahradily, stáhly, zodpověděly nebo k němu chtěly podpis, nahradí pole se slovy
 *   hodnotou `null` ({@see self::redactInputs()}, #1570), i u pokusů, které neprošly a událost po nich není. Rozhodnutí
 *   a otisk podepsané karty drží návrh sám, vstup `AnswerSignedProposal` je proto nepotřebuje.
 */
final readonly class CardContentErasure
{
    /** Obsah nese některé z ID jako hodnotu, v jakékoli hloubce. */
    private const string MENTIONS = "exists (select 1 from jsonb_path_query(proposals.payload, '$.**') as leaf where jsonb_typeof(leaf) = 'string' and lower(leaf #>> '{}') = any (?::text[]))";

    /** Příkazy, které nesou slova k návrhu `proposalId`: odpovědi, žádost o podpis a důvod stažení. */
    private const array SPEAKERS = [AnswerProposal::class, AnswerSignedProposal::class, AnswerInConversation::class, AnswerCardBySentence::class, RequestSignature::class, WithdrawProposal::class];

    /** Příkazy, které návrh `predecessorId` nahradily jiným a nesou jeho celý obsah. */
    private const array REPLACERS = [SupersedeProposal::class, ReplaceEditedCard::class];

    public function __construct(private ErasedContent $content, private EventLog $events) {}

    /**
     * Podmínka nad návrhy pro `whereRaw`: jejich obsah nese některé z `$ids`.
     *
     * @param  list<string>  $ids
     * @return array{literal-string, list<string>}
     */
    public static function mentioning(array $ids): array
    {
        return [self::MENTIONS, ['{'.implode(',', array_map(strtolower(...), $ids)).'}']];
    }

    /**
     * Karty dokladu `$documentId`, který byl právě vystaven vymazanému zákazníkovi: i ta, která ho vystavila, i dřívější
     * nahrazené, odmítnuté a stažené. Vyřízená karta nedostane značku `erased_at`: zůstává v rozhovoru i s PDF dokladu a
     * Bára po ní řekne, jak to dopadlo ({@see Proposal::erased()} by to zastavilo).
     *
     * @throws Rejection
     */
    public function afterIssue(ActionContext $context, string $documentId): void
    {
        $cards = Proposal::query()->whereNull('erased_at')->whereRaw(...self::mentioning([$documentId]))->orderBy('id')->lockForUpdate()->get();
        $this->erase($context, $cards->filter(self::open(...)));
        $this->clear($context, $cards->reject(self::open(...)), []);
        self::redactInputs($context, array_values($cards->modelKeys()));
    }

    /**
     * Zamčené `$proposals` stáhne, vyprázdní a označí `erased_at`: schválený, který exekutor ještě neprovedl, se podle
     * značky neprovede, vyprázdněný obsah už neříká co. Vstupy ostatních příkazů k nim rediguje {@see self::redactInputs()}.
     *
     * @param  Collection<int, Proposal>  $proposals
     *
     * @throws Rejection
     */
    public function erase(ActionContext $context, Collection $proposals): void
    {
        foreach ($proposals as $proposal) {
            if (self::open($proposal)) {
                Decisions::withdrawErased($context, $proposal);
            }
        }
        $this->clear($context, $proposals, ['erased_at' => now()]);
    }

    /**
     * @param  Collection<int, Proposal>  $proposals
     * @param  array{erased_at?: mixed}  $mark
     */
    private function clear(ActionContext $context, Collection $proposals, array $mark): void
    {
        $raised = $this->events->latestOf(ProposalRaised::class, array_values($proposals->modelKeys()));
        foreach ($proposals as $proposal) {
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
                'version' => DB::raw('version + 1'),
                'updated_at' => now(),
                ...$mark,
            ]);
            // Návrh z nahrazení nebo obnovení založil jiný příkaz: nahrazení rediguje {@see self::redactInputs()}, obnovení obsah ve vstupu nemá.
            if (isset($raised[$proposal->id])) {
                InvocationInput::clearRecord($context, $raised[$proposal->id]->causationId, RaiseProposal::class, ['payload_hash' => $hash]);
            }
        }
    }

    /**
     * Slova ve vstupech příkazů k návrhům `$proposalIds` a k návrhům, které nevznikly: nad subjekty `$subjectIds`, nebo
     * protože stejný z `$proposalIds` už čekal ({@see RaiseProposal::ALREADY_PENDING}; karta v rozhovoru řemeslníka).
     * `$during` omezí vstupy na období, kdy subjekty člověku patřily.
     *
     * @param  list<string>  $proposalIds
     * @param  list<string>  $subjectIds
     */
    public static function redactInputs(ActionContext $context, array $proposalIds, array $subjectIds = [], InvocationPeriod $during = new InvocationPeriod): void
    {
        InvocationInput::redact($context, RaiseProposal::class, ['subjectId' => $subjectIds], ['pending_proposal_id' => $proposalIds], during: $during);
        foreach (self::REPLACERS as $command) {
            InvocationInput::redact($context, $command, ['predecessorId' => $proposalIds, 'replacement.subjectId' => $subjectIds], ['proposal_id' => $proposalIds], ['payload_hash'], during: $during);
        }
        foreach (self::SPEAKERS as $command) {
            InvocationInput::redact($context, $command, ['proposalId' => $proposalIds], during: $during);
        }
    }

    private static function open(Proposal $proposal): bool
    {
        return in_array($proposal->status, ProposalStatus::open(), true);
    }

    /** @param  array<string, mixed>|null  $content */
    private static function json(?array $content): ?string
    {
        return $content === null ? null : json_encode((object) $content, JSON_THROW_ON_ERROR);
    }
}
