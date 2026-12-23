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
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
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
 * neplatí konkrétnější dohoda (jeho karty řídí ta, ne nabízená) a které padlo až po poslední změně dohody v oblasti
 * na kterémkoli rozsahu, který zákazníka pokrývá, i zrušené (zrušení, „vždycky se ptej“). Měsíc po takové změně, i na
 * obecnějším rozsahu, se schválení nepočítají. Čte ve firmě z `CompanyContext::run()` volajícího.
 *
 * @phpstan-type Change array{scope_type: string, scope_id: string, at: CarbonImmutable}
 * @phpstan-type Decision array{card: Proposal, approved: bool, person: ?string}
 */
final readonly class ApprovalStreaks
{
    /** Nejmenší řada, o kterou se nabídka opře (#264: „5 z 5 karet schválených beze změny“). */
    public const int MINIMUM = 5;

    /** Tolik nejnovějších vlastních rozhodnutí řemeslníka v jedné oblasti se prohlíží; časové okno řada nemá (kdo fakturuje dvakrát týdně, by na pět nedošel). */
    private const int LOOKBACK = 60;

    /** Strop rozhodnutí přes všechny oblasti, ať řídká oblast nenačte celou historii firmy. */
    private const int ALL_AREAS = 480;

    /** O tolik sekund se smí rozejít hodiny databáze (`withdrawn_at`) a aplikace (`created_at`), obojí na celé sekundy. */
    private const int CLOCK_SKEW = 5;

    public function __construct(private SettledCards $cards, private ActionAreas $areas, private RuleKinds $kinds, private RulesInEffect $rules, private ScopeTypes $scopes) {}

    /**
     * Řady, o které se dá opřít nabídka: druh dohody doložitelný schváleními, oblast a rozsah (celá firma, zákazník
     * s aspoň {@see self::MINIMUM} kartami), na kterém je řada aspoň {@see self::MINIMUM}; karty nejnovější první.
     *
     * @return list<array{kind: string, area: string, scope: ScopeType, scope_id: string, cards: non-empty-list<Proposal>}>
     */
    public function offerable(): array
    {
        $decisions = $this->decisions();
        $company = Company::current()->id;
        $seen = [];
        $streaks = [];
        foreach (array_filter($this->kinds->all(), fn (RuleKind $kind) => $kind instanceof ProvenByApprovals) as $kind) {
            foreach ($decisions as $area => $decided) {
                $often = array_keys(array_filter(array_count_values(array_filter(array_column($decided, 'person'))), fn (int $cards) => $cards >= self::MINIMUM));
                foreach ($kind->scopeTypes() as $scopeType) {
                    $scope = $this->scopes->get($scopeType);
                    foreach ([$company, ...$often] as $candidate) {
                        try {
                            $scopeId = $scope->scopeId((string) $candidate, $company);
                        } catch (Rejection|ModelNotFoundException) {
                            continue; // rozsah, kterým tenhle zákazník (nebo firma) není
                        }
                        $cards = $this->streak($decided, $kind, $area, $scope, $scopeId, $seen);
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
        $seen = [];

        return $this->streak($this->decisions()[$area] ?? [], $kind, $area, $scope, $scopeId, $seen);
    }

    /**
     * Změnila se dohoda druhu v oblasti přesně na rozsahu v posledním měsíci ({@see OfferRefusals::since()})? Řemeslník
     * ji nastavil, zrušil nebo řekl „vždycky se ptej“: je to čerstvé rozhodnutí jako „Ne“ na nabídku a měsíc se nenabízí.
     */
    public function changedRecently(RuleKind $kind, string $area, ScopeType $scope, string $scopeId): bool
    {
        return self::recent($this->rules->lastChanges($kind->name(), $area), $scope, $scopeId);
    }

    /** @param  list<Change>  $changes */
    private static function recent(array $changes, ScopeType $scope, string $scopeId): bool
    {
        return array_any($changes, fn (array $change) => $change['scope_type'] === $scope->name() && $change['scope_id'] === $scopeId && $change['at']->gte(OfferRefusals::since()));
    }

    /**
     * @param  list<Decision>  $decided  rozhodnutí v oblasti, nejnovější první
     * @param  array{changes?: array<string, list<Change>>, customers?: array<string, array{RuleTarget, int, ?CarbonImmutable}>}  $seen  co už se načetlo (jedno čtení na celé {@see self::offerable()})
     * @return list<Proposal>
     */
    private function streak(array $decided, RuleKind $kind, string $area, ScopeType $scope, string $scopeId, array &$seen): array
    {
        $changes = $seen['changes']["{$kind->name()}:{$area}"] ??= $this->rules->lastChanges($kind->name(), $area);
        if (self::recent($changes, $scope, $scopeId)) {
            return [];
        }
        $streak = [];
        foreach ($decided as $decision) {
            [$target, $specificity, $changed] = $seen['customers']["{$kind->name()}:{$area}:{$decision['person']}"] ??= $this->governed($kind, $area, $decision['person'], $changes);
            $settled = $decision['card']->settled_at;
            if (! $scope->covers($scopeId, $target) || $specificity > $scope->specificity()) {
                continue; // zákazník mimo rozsah, nebo ho v oblasti řídí konkrétnější dohoda
            }
            if (! $decision['approved'] || $settled === null || ($changed !== null && $settled->lte($changed))) {
                break; // zamítnutí, oprava, nebo rozhodnutí z doby před poslední změnou dohody, která se zákazníka týká
            }
            if ($changed?->gte(OfferRefusals::since()) !== true) {
                $streak[] = $decision['card']; // měsíc po změně dohody, i na obecnějším rozsahu, schválení nic nedokládá
            }
        }

        return $streak;
    }

    /**
     * Co o zákazníkovi karty (bez něj o „nikom“) v oblasti platí: jeho cíl, konkrétnost dohody, která ho teď řídí
     * (bez dohody -1), a poslední změna dohody na kterémkoli rozsahu, který ho pokrývá, i ukončené.
     *
     * @param  list<Change>  $changes
     * @return array{RuleTarget, int, ?CarbonImmutable}
     */
    private function governed(RuleKind $kind, string $area, ?string $person, array $changes): array
    {
        $target = $person === null ? new RuleTarget : RuleTarget::forCustomer(Person::query()->with('roles')->find($person));
        $rule = AreaAgreements::onTopic($this->rules->layered($kind->name(), $target), $area);
        $covering = array_filter($changes, fn (array $change) => $this->scopes->get($change['scope_type'])->covers($change['scope_id'], $target));

        return [$target, $rule?->scopeType === null ? -1 : $this->scopes->get($rule->scopeType)->specificity(), $covering === [] ? null : max(array_column($covering, 'at'))];
    }

    /**
     * Vlastní rozhodnutí členů firmy na kartách podle oblasti, nejnovější první, v každé oblasti nejvýš {@see self::LOOKBACK}.
     * Karty, které vyřídila dohoda, a karty bez oblasti se vyřadí dřív, než se strop počítá: jinak by šedesátku zaplnily
     * termíny schvalované dohodou a řada faktur by se nikdy nesešla.
     *
     * @return array<string, list<Decision>>
     */
    private function decisions(): array
    {
        $settled = SettledCards::ofCompany()->whereIn('outcome', [SettlementOutcome::Approved, SettlementOutcome::Declined])
            ->whereRaw('(answer ->> ?) is distinct from ?', [Answer::BY_AGREEMENT, 'true']);
        $decisions = [];
        $this->cards->decided($settled, self::ALL_AREAS, function (Collection $batch) use (&$decisions): Collection {
            return $batch->filter(function (Proposal $card) use (&$decisions): bool {
                $concern = $this->concernOf($card);
                if ($concern === null || count($decisions[$concern['area']] ?? []) >= self::LOOKBACK) {
                    return false;
                }
                $decisions[$concern['area']][] = ['card' => $card, 'approved' => $card->outcome === SettlementOutcome::Approved && ! $this->replaced($card), 'person' => $concern['person']];

                return true;
            });
        });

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
     * po kartě, která se stáhla (s rezervou {@see self::CLOCK_SKEW} na dvoje hodiny): tak vypadá oprava návrhu větou (stará karta se stáhne a hned vznikne nová). Vazbu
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
        // Stažení píšou hodiny databáze, vznik karty hodiny aplikace: s rezervou, v pochybnosti „beze změny“ není.
        $withdrawn = $card->supersedes_id !== null ? null
            : $sameKind(Proposal::query()->whereNotNull('withdrawn_at')->where('withdrawn_at', '<=', $card->created_at?->addSeconds(self::CLOCK_SKEW))->orderByDesc('withdrawn_at'));

        return $card->supersedes_id !== null || ($withdrawn !== null
            && $sameKind(Proposal::query()->where('created_at', '>', $withdrawn->withdrawn_at?->addSeconds(self::CLOCK_SKEW))->where('created_at', '<', $card->created_at)->whereKeyNot($withdrawn->id)) === null);
    }
}
