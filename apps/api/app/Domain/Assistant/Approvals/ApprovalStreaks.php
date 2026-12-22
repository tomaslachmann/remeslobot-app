<?php

namespace App\Domain\Assistant\Approvals;

use App\Domain\Actions\Action;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Rejections\OfferRefusals;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\AnswerCardByAgreement;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Rules\Kinds\AreaAgreements;
use App\Domain\Rules\Kinds\ProvenByApprovals;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Kinds\RuleKinds;
use App\Domain\Rules\RulesInEffect;
use App\Domain\Rules\RuleTarget;
use App\Domain\Rules\Scopes\ScopeType;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Throwable;

/**
 * Návrhy, které řemeslník schválil za sebou beze změny (#264; zakladatel: „Po oblastech, Bára si řekne s důkazem“):
 * důkaz nabídky vyšší samostatnosti. Jedna definice pro postřeh ve složce porady (`approved_in_row`) i pro ověření
 * důkazu v `propose_rule`, ať fakt, který Bára vidí, a pojistka kódu počítají stejně.
 *
 * Co je rozhodnutí: souhlas nebo zamítnutí, které dal člen firmy sám. Kartu, kterou vyřídila dohoda ({@see Answer::byAgreement()}),
 * stáhla Bára nebo kód, a schválený příkaz, který se neprovedl, nikdo nerozhodl; řadu nemění. Souhlas s kartou, která
 * nahradila staženou kartu téhož druhu (řemeslník návrh opravil, {@see self::replaced()}), není „beze změny“ a řadu
 * ukončí stejně jako zamítnutí. Oblast a zákazník karty jsou oblast a zákazník akcí, které by karta po souhlasu
 * provedla ({@see AnswerCardByAgreement::onConsent()}, {@see ActionAreas}, {@see ConcernsCustomer}); text se nečte.
 *
 * Co dohodu na rozsahu doloží ({@see self::of()}): rozhodnutí o zákazníkovi, kterého rozsah pokrývá, u kterého v oblasti
 * neplatí konkrétnější dohoda (jeho karty řídí ta, ne nabízená) a které padlo až po poslední změně dohody v oblasti:
 * té, která pro zákazníka platí, i kterékoli na nabízeném rozsahu (zrušení, „vždycky se ptej“). Čte ve firmě
 * z `CompanyContext::run()` volajícího.
 *
 * @phpstan-type Decision array{card: Proposal, approved: bool, person: ?string}
 */
final readonly class ApprovalStreaks
{
    /** Nejmenší řada, o kterou se nabídka opře (#264: „5 z 5 karet schválených beze změny“). */
    public const int MINIMUM = 5;

    /** Tolik nejnovějších rozhodnutí na kartách se prohlíží; časové okno řada nemá (kdo fakturuje dvakrát týdně, by na pět nedošel). */
    private const int LOOKBACK = 60;

    public function __construct(private SettledCards $cards, private ActionAreas $areas, private RuleKinds $kinds, private RulesInEffect $rules, private ScopeTypes $scopes) {}

    /**
     * Řady, o které se dá opřít nabídka: druh dohody doložitelný schváleními, oblast a rozsah (celá firma, zákazník
     * karet), na kterém je řada aspoň {@see self::MINIMUM}; karty nejnovější první.
     *
     * @return list<array{kind: string, area: string, scope: ScopeType, scope_id: string, cards: non-empty-list<Proposal>}>
     */
    public function offerable(): array
    {
        $decisions = $this->decisions();
        $company = Company::current()->id;
        $streaks = [];
        foreach (array_filter($this->kinds->all(), fn (RuleKind $kind) => $kind instanceof ProvenByApprovals) as $kind) {
            foreach ($decisions as $area => $decided) {
                foreach ($kind->scopeTypes() as $scopeType) {
                    $scope = $this->scopes->get($scopeType);
                    foreach (array_unique([$company, ...array_filter(array_column($decided, 'person'))]) as $candidate) {
                        try {
                            $scopeId = $scope->scopeId($candidate, $company);
                        } catch (Rejection|ModelNotFoundException) {
                            continue; // rozsah, kterým tenhle zákazník (nebo firma) není
                        }
                        $cards = $this->streak($decided, $kind, $area, $scope, $scopeId);
                        if (count($cards) >= self::MINIMUM) {
                            $streaks[] = ['kind' => $kind->name(), 'area' => $area, 'scope' => $scope, 'scope_id' => $scopeId, 'cards' => $cards];
                        }
                    }
                }
            }
        }

        return $streaks;
    }

    /**
     * Karty, které dohodu druhu `$kind` v oblasti `$area` na rozsahu doloží: schválené za sebou beze změny, nejnovější první.
     *
     * @return list<Proposal>
     */
    public function of(RuleKind $kind, string $area, ScopeType $scope, string $scopeId): array
    {
        return $this->streak($this->decisions()[$area] ?? [], $kind, $area, $scope, $scopeId);
    }

    /**
     * Změnila se dohoda druhu v oblasti přesně na rozsahu v posledním měsíci ({@see OfferRefusals::since()})? Řemeslník
     * ji nastavil, zrušil nebo řekl „vždycky se ptej“: je to čerstvé rozhodnutí jako „Ne“ na nabídku a měsíc se nenabízí.
     */
    public function changedRecently(RuleKind $kind, string $area, ScopeType $scope, string $scopeId): bool
    {
        return $this->rules->lastChange($kind->name(), $scope->name(), $scopeId, $area)?->gte(OfferRefusals::since()) === true;
    }

    /**
     * @param  list<Decision>  $decided  rozhodnutí v oblasti, nejnovější první
     * @return list<Proposal>
     */
    private function streak(array $decided, RuleKind $kind, string $area, ScopeType $scope, string $scopeId): array
    {
        if ($this->changedRecently($kind, $area, $scope, $scopeId)) {
            return [];
        }
        $changed = $this->rules->lastChange($kind->name(), $scope->name(), $scopeId, $area);
        $inEffect = [];
        $streak = [];
        foreach ($decided as $decision) {
            $person = $decision['person'];
            $target = $person === null ? new RuleTarget : RuleTarget::forCustomer(Person::query()->with('roles')->find($person));
            $rule = array_key_exists($person ?? '', $inEffect) ? $inEffect[$person ?? ''] : $inEffect[$person ?? ''] = AreaAgreements::onTopic($this->rules->layered($kind->name(), $target), $area);
            $settled = $decision['card']->settled_at;
            if (! $scope->covers($scopeId, $target) || ($rule?->scopeType !== null && $this->scopes->get($rule->scopeType)->specificity() > $scope->specificity())) {
                continue; // zákazník mimo rozsah, nebo ho v oblasti řídí konkrétnější dohoda
            }
            if (! $decision['approved'] || $settled === null || ($changed !== null && $settled->lte($changed)) || ($rule?->validFrom !== null && $settled->lte($rule->validFrom))) {
                break; // zamítnutí, oprava, nebo rozhodnutí z doby před poslední změnou dohody
            }
            $streak[] = $decision['card'];
        }

        return $streak;
    }

    /**
     * Rozhodnutí členů firmy na kartách podle oblasti, nejnovější první.
     *
     * @return array<string, list<Decision>>
     */
    private function decisions(): array
    {
        $settled = SettledCards::ofCompany()->whereIn('outcome', [SettlementOutcome::Approved, SettlementOutcome::Declined]);
        $decisions = [];
        foreach ($this->cards->decided($settled, self::LOOKBACK) as $card) {
            $concern = Answer::byAgreement($card->answer ?? []) ? null : $this->concernOf($card);
            if ($concern !== null) {
                $approved = $card->outcome === SettlementOutcome::Approved && ! $this->replaced($card);
                $decisions[$concern['area']][] = ['card' => $card, 'approved' => $approved, 'person' => $concern['person']];
            }
        }

        return $decisions;
    }

    /**
     * Oblast samostatnosti a zákazník, o které na kartě jde; `null` u karty bez úkonu, o kterém rozhoduje dohoda, s úkony
     * víc oblastí, a u karty, kterou dnešní kód nepřečte (jedna taková nesmí shodit složku celé firmy; TODO(#1570):
     * vstupy karet se budou mazat).
     *
     * @return array{area: string, person: ?string}|null
     */
    private function concernOf(Proposal $card): ?array
    {
        try {
            $actions = AnswerCardByAgreement::onConsent($card)['actions'] ?? [];
            $customers = array_unique(array_filter(array_map(fn (Action $action) => $action instanceof ConcernsCustomer ? $action->customerId() : null, $actions)));
        } catch (Throwable) {
            return null;
        }
        $areas = array_unique(array_map(fn (Action $action) => $this->areas->of($action::class)?->name(), $actions));

        return count($areas) === 1 && $areas[0] !== null ? ['area' => $areas[0], 'person' => count($customers) === 1 ? strtolower((string) array_first($customers)) : null] : null;
    }

    /**
     * Nahradila karta `$card` jinou? Buď je nástupcem (`supersedes_id`), nebo je první kartou téhož druhu na svém subjektu
     * po kartě, která se stáhla: tak vypadá oprava návrhu větou (stará karta se stáhne a hned vznikne nová). Vazbu
     * na staženou kartu návrh nenese, proto podle pořadí; v pochybnosti „beze změny“ není (schválení po staženém návrhu
     * téhož druhu se nepočítá, i když šlo o jinou věc).
     */
    private function replaced(Proposal $card): bool
    {
        $types = app(ProposalTypes::class);
        $kind = $types->kindOf($card);
        $sameKind = function (Builder $cards) use ($card, $types, $kind): ?Proposal {
            /** @var list<Proposal> $others */
            $others = $cards->where('subject_type', $card->subject_type)->where('subject_id', $card->subject_id)->where('type', $card->type)->whereKeyNot($card->id)->limit(self::LOOKBACK)->get()->all();

            return array_find($others, fn (Proposal $other) => $types->kindOf($other) === $kind);
        };
        $withdrawn = $card->supersedes_id !== null ? null : $sameKind(Proposal::query()->whereNotNull('withdrawn_at')->where('withdrawn_at', '<=', $card->created_at)->orderByDesc('withdrawn_at'));

        return $card->supersedes_id !== null
            || ($withdrawn !== null && $sameKind(Proposal::query()->where('created_at', '>=', $withdrawn->withdrawn_at)->where('created_at', '<', $card->created_at)->whereKeyNot($withdrawn->id)) === null);
    }
}
