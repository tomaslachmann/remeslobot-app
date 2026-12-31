<?php

namespace App\Domain\Rules\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\ActorKind;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\PersonalInput;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\AlwaysConfirm\AlwaysConfirm;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Internal\RuleDraft;
use App\Domain\Rules\Internal\RuleRecords;
use App\Domain\Rules\Kinds\ComposesSentence;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\ScopeCustomer;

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
 * Co by po zápisu platilo a co řekne karta, ví {@see AgreementPreview}.
 * Dohodu, která chce podpis zařízení (povolení peněz, #1617), zapíše jen {@see AgreeSignedRule}; sama skončí `signature_required`.
 */
final readonly class AgreeRule implements Action, AlwaysConfirm, ConcernsCustomer, PersonalInput
{
    /**
     * @param  string  $canonicalSentence  věta, kterou řemeslník potvrdil; druh, který ji skládá sám z parametrů
     *                                     ({@see ComposesSentence}), ji nečte
     * @param  array<mixed>  $params  parametry druhu (ověří modul druhu)
     * @param  list<string>|null  $ends  ID odporujících verzí, jejichž ukončení řekla karta; `null` = zápis bez karty
     * @param  list<string>  $settles  ID platných verzí, se kterými se tahle dohoda kříží a u kterých řemeslník na kartě řekl
     *                                 „jednej sama“: v tom střetu platí ta z dvojice, která povoluje ({@see Crossings}, #2470).
     *                                 Skládá je kód z odpovědi na kartu, model je nastavit nemůže
     * @param  string|null  $versionId  ID zapsané verze přidělené předem, ať na sebe dohody jedné karty můžou odkázat
     *                                  ({@see AgreementPreview}); jinak ho přidělí zápis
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
        public array $settles = [],
        public ?string $versionId = null,
    ) {}

    /**
     * Táž dohoda s tím, co k ní doplnil náhled karty.
     *
     * @param  list<string>  $ends
     * @param  list<string>  $settles
     */
    public function completed(?string $supersedes, array $ends, array $settles, string $versionId): self
    {
        return clone ($this, ['supersedes' => $supersedes, 'ends' => $ends, 'settles' => $settles, 'versionId' => $versionId]);
    }

    /** Táž dohoda řečená na kartě `$card` ({@see RuleInEffect::saidWith()}). */
    public function saidOn(string $card): self
    {
        return clone ($this, ['originRef' => $card]);
    }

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

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($context->actor->kind !== ActorKind::Tradesman || $context->actor->id === null) {
            throw new Rejection('tradesman_only', 'Dohodu potvrzuje jen řemeslník.');
        }
        $draft = RuleDraft::from($this, $context->companyId(), $context->signedBy);

        return $this->supersedes === null
            ? RuleRecords::agree($context, $draft, $this->ends)
            : RuleRecords::supersede($context, $draft, $this->supersedes, $this->ends);
    }
}
