<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Authorization\Crossing;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleLocks;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\AgreementRelation;
use App\Domain\Rules\Kinds\ComposesSentence;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RuleInEffect;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleVersion;
use App\Domain\Rules\ScopeCustomer;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Řemeslník potvrdí dohodu (CONTEXT: Dohoda; ADR 0044, #259): vznikne nová dohoda s první
 * verzí, nebo nová verze, která nahradí verzi `supersedes` téhož druhu na stejné úrovni rozsahu. Nahrazená
 * verze se ukončí (`valid_during`), nesmaže. Dohody vznikají jen od řemeslníka, který je
 * potvrdil (`confirmed_by`); parťák za něj dohodu jen navrhne (třída rizika „vždy na
 * potvrzení“, změna vlastních pravidel parťáka).
 *
 * Když na stejné úrovni rozsahu už platí vynucená dohoda téhož druhu, akce ji nepřepíše:
 * odmítne `rule_conflict` s `conflicting_rule_version_id`, tedy nabídkou nahrazení; s tímto ID
 * v `supersedes` ji nahradí. Odporující volné věty posoudí model a nahrazení navrhne sám (#261).
 *
 * Dohoda pro člověka nebo zakázku se týká jejího zákazníka ({@see ConcernsCustomer}, #261): zákazníka
 * říká {@see ScopeCustomer}. Firma, role a skupina žádného jednoho zákazníka nemají.
 * Parťák ji navrhuje nástrojem `propose_rule` a po souhlasu ji provede odložený příkaz `agree_rule`.
 * Dohodu, která chce podpis zařízení (povolení peněz, #1617), zapíše jen {@see AgreeSignedRule}; sama skončí `signature_required`.
 */
final readonly class AgreeRule implements Action, AlwaysConfirm, ConcernsCustomer, PersonalInput
{
    /**
     * @param  string  $canonicalSentence  věta, kterou řemeslník potvrdil; druh, který ji skládá sám z parametrů
     *                                     ({@see ComposesSentence}), ji nečte
     * @param  array<mixed>  $params  parametry druhu (ověří modul druhu)
     * @param  list<string>|null  $ends  ID odporujících verzí, jejichž ukončení řekla karta; `null` = zápis bez karty
     * @param  bool  $prevails  přednost ve střetu s jinou dohodou (`Precision`): dává ji jen řemeslník volbou na kartě,
     *                          která ze střetu vznikla; model ji nastavit nemůže
     * @param  string|null  $crosses  ID platné verze, se kterou se tahle dohoda kříží a u které řemeslník na kartě řekl
     *                                „jednej sama“: přednost dostane ta z obou, která povoluje ({@see Crossings}, #2470)
     */
    public function __construct(
        public string $kind,
        public string $scopeType,
        public ?string $scopeId,
        public string $canonicalSentence,
        public string $origin,
        public array $params = [],
        public ?string $originRef = null,
        public ?string $supersedes = null,
        public ?array $ends = null,
        public bool $prevails = false,
        public ?string $crosses = null,
    ) {}

    public static function personalInput(): array
    {
        return ['canonicalSentence', 'params'];
    }

    /** Neznámý typ rozsahu žádného zákazníka nemá; odmítne ho až {@see handle()}. */
    public function customerId(): ?string
    {
        return app(ScopeCustomer::class)->of($this->scopeType, $this->scopeId);
    }

    /**
     * Musí ji podepsat zařízení ({@see AgreeSignedRule})? Rozhoduje druh podle parametrů.
     *
     * @throws Rejection neznámý druh nebo neplatné parametry
     */
    public function needsSignature(): bool
    {
        $kind = app(RuleKinds::class)->get($this->kind);

        return RuleDraft::needsSignature($kind, $kind->params($this->params));
    }

    /**
     * Co řemeslník potvrdí, dřív než se dohoda zapíše (karta návrhu, #261): ověří druh, rozsah,
     * parametry a větu stejně jako zápis a vrátí kanonickou větu, pro koho dohoda platí (jméno
     * z databáze), větu dohody, kterou nahrazuje, a věty odporujících dohod, které zápis ukončí ({@see RuleRecords::contradicted()}).
     * Nahradit jde jen platnou dohodu firmy téhož druhu na stejné úrovni rozsahu, kterou nová nahradit musí
     * ({@see AgreementRelation::Replaces}); zápis to ověří znovu ({@see RuleRecords::supersede()}) a odporující spočítá znovu.
     * Ve firmě z kontextu.
     *
     * @return array{sentence: string, scope: string, replaces: ?string, ends: list<string>, end_ids: list<string>}
     *
     * @throws Rejection
     * @throws ModelNotFoundException člověk nebo zakázka rozsahu z jiné firmy
     */
    public function describe(string $companyId): array
    {
        $draft = RuleDraft::from($this, $companyId);
        $replaced = null;
        if ($this->supersedes !== null) {
            $sameScope = app(RulesInEffect::class)->onScope($draft->kind->name(), $draft->scopeType, $draft->scopeId);
            $replaced = array_find($sameScope, fn (RuleInEffect $rule) => $rule->versionId === strtolower((string) $this->supersedes))
                ?? throw new Rejection('rule_version_not_current', 'Nahradit jde jen dohodu, která na stejném rozsahu platí a je stejného druhu.');
            AgreementRelation::requireReplaces($draft->kind, $draft->params, $replaced->params);
        }

        $contradicted = RuleRecords::contradicted($draft, $this->supersedes);

        return [
            'sentence' => $draft->sentence,
            'scope' => app(ScopeTypes::class)->get($draft->scopeType)->label($draft->scopeId),
            'replaces' => $replaced?->sentence,
            'ends' => array_map(fn (RuleVersion $version) => $version->canonical_sentence, $contradicted),
            'end_ids' => array_map(fn (RuleVersion $version) => $version->id, $contradicted),
        ];
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Dohodu potvrzuje jen řemeslník.');
        }
        $draft = RuleDraft::from($this, $context->companyId(), $context->signedBy);
        $crossing = $this->crosses === null ? null : $this->confirmedCrossing($context, $draft, $this->crosses);
        $draft = $crossing?->newAllows === true ? $draft->prevailing() : $draft;

        $written = $this->supersedes === null
            ? RuleRecords::agree($context, $draft, $this->ends)
            : RuleRecords::supersede($context, $draft, $this->supersedes, $this->ends);
        if ($crossing?->newAllows === false) {
            RuleRecords::prevail($context, (string) $crossing->with->versionId, $draft);
        }

        return $written;
    }

    /**
     * Střet, u kterého řemeslník řekl „jednej sama“, spočítaný znovu pod zámky obou dohod. Mezitím mohl zmizet (`null`,
     * přednost není nad čím dát); střet s jinou dohodou, než jakou viděl, zápis odmítne.
     *
     * @throws Rejection `rule_crossing_changed`
     */
    private function confirmedCrossing(ActionContext $context, RuleDraft $draft, string $crosses): ?Crossing
    {
        $with = RuleVersion::query()->find($crosses) ?? throw Crossings::changed();
        RuleLocks::both($context, $draft, $with);
        $crossing = app(Crossings::class)->of($this);

        return $crossing === null || $crossing->with->versionId === $with->id ? $crossing : throw Crossings::changed();
    }
}
