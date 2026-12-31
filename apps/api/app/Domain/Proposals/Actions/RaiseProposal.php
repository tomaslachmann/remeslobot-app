<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ForgettableRecordInput;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Proposals\CitedAgreements;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\FollowUps\FollowUps;
use App\Domain\Proposals\Informing\About;
use App\Domain\Proposals\Informing\InformTradesman;
use App\Domain\Proposals\Internal\PayloadHash;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\TurnCardCap;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\CompletesPayload;
use App\Domain\Proposals\Types\DecisionCardType;
use App\Domain\Proposals\Types\InformsOnly;
use App\Domain\Proposals\Types\ProposalType;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Authorization\Inform;
use App\Support\Json\CanonicalJson;
use Carbon\CarbonImmutable;
use LogicException;

/**
 * Založí návrh (agregát návrh, ADR 0038). Volá ho {@see Proposals::raise()} se stejným klíčem
 * idempotence, jaký nese návrh (`turn:{turn_id}:{krok}:{index}`, {@see TurnKey}): opakovaný
 * tah vrátí uložený výsledek a druhý návrh nezaloží; databáze klíč drží unikátní ve firmě.
 * Obsah, subjekt a podpis ověří moduly druhu a subjektu; druh, který obsah doplňuje
 * ({@see CompletesPayload}), ho doplní před ověřením. Navazující krok naplánuje podle druhu.
 * Zda souhlas musí podepsat zařízení, určí obsah (druh, příkaz); `requiresSignature`
 * volajícího podpis jen přidá, ubrat ho nemůže. Karta s podpisem z tahu rozhovoru řemeslníka
 * ({@see TurnOrigins::conversationOwner()}) dostane hned žádost o podpis ({@see RequestSignature}, #1810).
 *
 * Pojistka proti opakování (#226): návrh s klíčem skupiny (`group_key`), pod kterým ve firmě už jiný
 * návrh čeká ({@see ProposalStatus::open()}), odmítne s důvodem `already_pending` a ID čekajícího návrhu
 * v datech (`pending_proposal_id`), ne výjimkou; co z toho řekne modelu, rozhodne volající z tahu. Klíč
 * vyplní, kdo návrh zakládá (otázka z volání nástroje tahu, `TurnQuestion`); částečný unikátní index ho
 * drží i při souběhu.
 * Nástupce při nahrazení (#397) projde: předchůdce je v téže transakci už stažený.
 *
 * Denní strop karet z myšlení (#248): nová karta druhu {@see DecisionCardType} z tahu jde přes port {@see TurnCardCap},
 * který ji na plném stropu odmítne. Nástupce a obnovená otázka kartu nepřidávají, strop je nehlídá.
 *
 * Krok z myšlení může říct, podle které dohody vznikl (`ruleVersionId`, #1219), a ve které složce ji Bára viděla
 * (`ruleSubjectType`/`ruleSubjectId`, subjekt složky tahu; bez něj složka subjektu karty); kód odkaz ověří ({@see self::ruleVersion()}).
 *
 * Obsah návrhu je ve vstupu příkazu. U poznámky od zákazníka jsou to slova, která jde nechat
 * zapomenout, proto akce nese {@see ForgettableRecordInput}: vyprázdnit jde jen vstup záznamu
 * té jedné poznámky, vstupy ostatních návrhů zůstávají (#907). Výmaz člověka navíc rediguje obsah a otisk věty
 * odmítnutých pokusů nad jeho subjekty ({@see PersonalInput}, #1570): návrh z nich nevznikl, takže je jinak nic nenajde.
 */
final readonly class RaiseProposal implements Action, ForgettableRecordInput, Free, PersonalInput
{
    /** Pod klíčem skupiny už jiný návrh čeká (#226). */
    public const string ALREADY_PENDING = 'already_pending';

    /**
     * Klíč skupiny věty řemeslníkovi (#226, #1157; rozhodnutí orchestrátora 17. 11. 2026): otisk druhu návrhu,
     * subjektu a přesného znění. Jazyk kód nečte (ADR 0041): stejnou věc jinými slovy pozná jen model.
     */
    public static function groupKey(string $type, SubjectRef $subject, string $text): string
    {
        return $type.':'.hash('sha256', CanonicalJson::encode([
            'type' => $type, 'subject_type' => $subject->type, 'subject_id' => $subject->id, 'text' => $text,
        ]));
    }

    /** ID návrhu, který pod klíčem skupiny čeká, z odmítnutí {@see self::ALREADY_PENDING}; jinak `null`. */
    public static function pendingId(Result $result): ?string
    {
        $waiting = $result->data['pending_proposal_id'] ?? null;

        return is_string($waiting) ? $waiting : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public string $type,
        public string $subjectType,
        public string $subjectId,
        public array $payload,
        public string $idempotencyKey,
        public bool $requiresSignature = false,
        public ?string $turnId = null,
        public ?string $toolCallId = null,
        public ?string $agentVersion = null,
        public ?string $groupKey = null,
        public ?string $ruleVersionId = null,
        public ?string $ruleSubjectType = null,
        public ?string $ruleSubjectId = null,
        /** Rozhodne o kartě hned dohoda (#1617)? Žádost o podpis pak založí volající, až karta zůstane čekat. */
        public bool $agreementFirst = false,
        /** Karta, z jejíhož provedení tahle vznikla (`ApprovedCommand::$proposalId`): fakt, že na ni navazuje. */
        public ?string $followsId = null,
        /** O čem návrh je; oznámení to říct musí. TODO(#2539): karta a otázka zatím nemusí, přijde nahlas. */
        public ?About $about = null,
    ) {}

    public static function personalInput(): array
    {
        return ['payload', 'groupKey'];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return $this->insert($context);
    }

    /** @internal Sdílený zápis v transakci založení nebo nahrazení.
     * @return array<string, mixed>
     *
     * @throws Rejection
     */
    public function insert(ActionContext $context, ?Proposal $prior = null, ?Proposal $restored = null, ?CarbonImmutable $remindedAt = null): array
    {
        $type = app(ProposalTypes::class)->find($this->type)
            ?? throw new Rejection('unknown_type', "Druh návrhu {$this->type} neexistuje.");
        $subject = app(ProposalSubjects::class)->find($this->subjectType)
            ?? throw new Rejection('unknown_subject', "Subjekt návrhu {$this->subjectType} neexistuje.");
        $subject->assertExists($this->subjectId);
        $payload = $type instanceof CompletesPayload ? $type->complete($this->payload) : $this->payload;
        $type->validate($payload, new SubjectRef($subject->name(), $this->subjectId));

        if ($this->requiresSignature && ! $type->signable()) {
            throw new Rejection('signature_not_applicable', "Návrh druhu {$this->type} se v telefonu nepotvrzuje.");
        }
        $groupKey = $this->groupKey ?? $prior?->group_key;
        if ($groupKey !== null && $type instanceof InformsOnly) {
            // Oznámení se nepotvrzuje, zestárne samo ({@see Listing::NOTICE_DAYS}): zestárlé klíč skupiny uvolní, ať stejná věta
            // po týdnu projde i přes částečný unikátní index.
            Proposal::query()->where('group_key', $groupKey)->whereIn('status', ProposalStatus::open())->where('created_at', '<', Listing::freshSince())->update(['group_key' => null]);
        }
        $waiting = $groupKey === null ? null : Proposal::query()->where('group_key', $groupKey)->whereIn('status', ProposalStatus::open())->value('id');
        if (is_string($waiting)) {
            throw new Rejection(self::ALREADY_PENDING, 'Stejný návrh už čeká na odpověď.', ['pending_proposal_id' => $waiting]);
        }
        if ($this->turnId !== null && $prior === null && $restored === null && $type instanceof DecisionCardType) {
            app(TurnCardCap::class)->admit($this->turnId, $context);
        }
        // Podpis určuje obsah (příkaz s penězi); příznak volajícího ho jen přidá.
        $requiresSignature = $this->requiresSignature || $type->requiresSignature($payload);
        $folder = $this->folder(new SubjectRef($subject->name(), $this->subjectId), $restored);
        $cited = $this->ruleVersion($folder, $restored);

        $followUp = $type->followUp() === null ? null : app(FollowUps::class)->get($type->followUp());
        // Lhůta navazujícího kroku se měří od vzniku návrhu: obojí z jednoho okamžiku (#395).
        $raisedAt = now()->toImmutable();
        $dueAt = $followUp === null ? null : $raisedAt->add($followUp->delay());
        if ($prior !== null) {
            $dueAt = $prior->follow_up_at === null || $dueAt === null ? null : min($prior->follow_up_at, $dueAt);
        }
        // Obnovená otázka ({@see RestoreProposal}) má pořadí i připomínku původní: už připomenutá se nepřipomíná podruhé,
        // jinak se lhůta měří od vzniku původní otázky, ne od obnovení.
        if ($restored !== null) {
            $dueAt = $remindedAt !== null || $followUp === null || $restored->created_at === null ? null : $restored->created_at->add($followUp->delay());
        }
        $proposal = Proposal::query()->create([
            'type' => $type->name(),
            'subject_type' => $subject->name(),
            'subject_id' => $this->subjectId,
            'payload' => $payload,
            'payload_hash' => PayloadHash::of($payload),
            'status' => ProposalStatus::Pending,
            'requires_signature' => $requiresSignature,
            'inform' => $this->inform($type, $subject),
            'follow_up' => $followUp?->name(),
            'follow_up_at' => $dueAt,
            'reminded_at' => $prior->reminded_at ?? $remindedAt,
            'supersedes_id' => $prior?->id,
            'follows_id' => $this->followsId,
            'group_key' => $groupKey,
            'idempotency_key' => $this->idempotencyKey,
            'turn_id' => $this->turnId,
            'tool_call_id' => $this->toolCallId,
            'agent_version' => $this->agentVersion,
            'rule_version_id' => $cited,
            'rule_subject_type' => $cited === null ? null : $folder?->type,
            'rule_subject_id' => $cited === null ? null : $folder?->id,
            'created_at' => $restored->created_at ?? $raisedAt,
            'updated_at' => $raisedAt,
        ]);
        $context->record(ProposalRaised::class, $proposal->id, [
            'subject_id' => $proposal->subject_id,
            'requires_signature' => $requiresSignature,
            'turn_id' => $this->turnId,
        ]);
        // Karta s podpisem z jeho pokynu v rozhovoru si o podpis řekne hned (#1810, zakladatel 6. 12. 2026: „Ano, hned“);
        // o kartě, na kterou má napřed odpovědět dohoda (#1617), si řekne volající, až jestli zůstane čekat.
        $owner = $requiresSignature && ! $this->agreementFirst && $this->turnId !== null ? app(TurnOrigins::class)->conversationOwner($this->turnId) : null;
        if ($owner !== null) {
            RequestSignature::record($context, $proposal, $owner, null);
        }

        return ['proposal_id' => $proposal->id, 'payload_hash' => $proposal->payload_hash, 'status' => ProposalStatus::Pending->value];
    }

    /** Jak se o návrhu řemeslník dozví: rozhoduje se tady a jednou, pak se to jen čte ({@see Proposal::$inform}). */
    private function inform(ProposalType $type, ProposalSubject $subject): Inform
    {
        $informsOnly = $type instanceof InformsOnly;
        if ($this->about === null) {
            return $informsOnly ? throw new LogicException("Oznámení {$this->idempotencyKey} neříká, o čem je.") : Inform::Alert;
        }

        return app(InformTradesman::class)->of($this->about, $subject->customerId($this->subjectId), waits: ! $informsOnly);
    }

    /**
     * Odkaz na dohodu, podle které krok vznikl (#1219), se složkou, ve které ho Bára viděla: od volajícího, u obnovené otázky
     * po původní kartě. Nástupce z nového volání bere jen to, co řeklo volání: kartu podle dohody nemusel dělat (review #2090
     * L3). Uloží se jen dohoda, kterou Bára v té složce dostává a která teď platí ({@see CitedAgreements}, S1); jiný odkaz
     * kartu nezastaví, jen se nezapíše (samovypnutí počítá jen ověřené odkazy). Složka se ukládá s odkazem, ať vypnutí
     * ověří tutéž množinu ({@see Proposal::citedIn()}).
     */
    private function ruleVersion(?SubjectRef $folder, ?Proposal $restored): ?string
    {
        $id = $this->ruleVersionId ?? $restored?->rule_version_id;

        return $id === null || $folder === null ? null : app(CitedAgreements::class)->cited($folder, $id)?->versionId;
    }

    /** Složka odkazu: od volajícího (bez ní složka subjektu karty `$card`), u obnovené otázky bez odkazu volajícího po původní kartě. */
    private function folder(SubjectRef $card, ?Proposal $restored): ?SubjectRef
    {
        if ($this->ruleVersionId === null) {
            return $restored?->citedIn();
        }

        return $this->ruleSubjectType === null || $this->ruleSubjectId === null ? $card : new SubjectRef($this->ruleSubjectType, $this->ruleSubjectId);
    }
}
