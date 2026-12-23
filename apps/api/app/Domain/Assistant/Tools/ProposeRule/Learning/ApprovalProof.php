<?php

namespace App\Domain\Assistant\Tools\ProposeRule\Learning;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Approvals\ApprovalStreaks;
use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Rejections\OfferRefusals;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Company\Company;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Rules\Kinds\ProvenByApprovals;
use App\Domain\Rules\Kinds\RuleKind;
use App\Domain\Rules\Scopes\ScopeTypes;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Nabídka vyšší samostatnosti s důkazem (#264; zakladatel: „si Bára řekne sama s důkazem (5 z 5 karet schválených
 * beze změny)“): `propose_rule` s druhem doložitelným schváleními ({@see ProvenByApprovals}), parametry a `evidence`.
 * Není to nová cesta: vznikne stejná karta dohody jako z věty řemeslníka ({@see AgreeRuleCommand}, u peněz s podpisem
 * zařízení), jen s původem `proposal` a adresami důkazu. Tady jsou pojistky navíc: důkaz musí být aspoň
 * {@see ApprovalStreaks::MINIMUM} karet z řady, která dohodu v její oblasti a na jejím rozsahu doloží
 * ({@see ApprovalStreaks::of()}, stejné čtení jako postřeh `approved_in_row`); dohodu v té oblasti a rozsahu řemeslník
 * v posledním měsíci sám nezměnil ani nezrušil a nabídku téhož cíle nezamítl ({@see OfferRefusals}); a stejná nabídka
 * už nečeká ({@see self::groupKey()}). Kdy se ozvat, rozhoduje Bára; kód jen nepustí nabídku bez důkazu.
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class ApprovalProof
{
    /** `%1$s` druh dohody, `%2$d` nejmenší řada. TODO(#746): text pro model bez evalu. */
    public const string NOT_PROVEN = 'Nic se nenavrhlo: dohodu %1$s nabídneš sama, jen když řemeslník posledních %2$d nebo víc návrhů v té oblasti pro ty, pro které má platit, schválil sám beze změny '
        .'a žádný mezi nimi nezamítl. Pošli oblast, scope, scope_id a v evidence refs z jednoho řádku approved_in_row; jiné záznamy ani jiný rozsah ji nedoloží. Když takový řádek nemáš, nenabízej to.';

    /** `%1$s` druh dohody, `%2$s` co se schváleními doložit dá ({@see ProvenByApprovals::provable()}). TODO(#746): text pro model bez evalu. */
    public const string NOT_PROVABLE = 'Nic se nenavrhlo: řada schválení (approved_in_row) doloží dohodu %1$s jen takhle: %2$s. Cokoli jiného si nastaví jen řemeslník svou větou; sama to nenabízej.';

    /** Dohodu v oblasti a rozsahu řemeslník nedávno změnil sám (i zrušením nebo „vždycky se ptej“). TODO(#746): text pro model bez evalu. */
    public const string CHANGED_RECENTLY = 'Nic se nenavrhlo: dohodu %s pro tenhle rozsah a oblast řemeslník v posledním měsíci sám nastavil nebo zrušil. Nenabízej mu změnu, počkej, až měsíc uplyne.';

    /** Nabídka s důkazem bez rozsahu: v poradě se není koho doptat. TODO(#746): text pro model bez evalu. */
    public const string ASK_SCOPE = 'Nic se nenavrhlo: nabídka s důkazem z approved_in_row potřebuje scope a scope_id z toho řádku (ne scopes) a params s oblastí. Pošli ji znovu takhle.';

    public function __construct(private ApprovalStreaks $streaks, private OfferRefusals $declined, private ScopeTypes $scopes) {}

    /**
     * Proč dohodu ze vstupu příkazu `$agreement` (po jeho ověření) s důkazem nabídnout nejde, nebo `null`: i u vstupu
     * bez důkazu, ten je kartou z věty řemeslníka.
     *
     * @param  array<string, mixed>  $agreement
     *
     * @throws Rejection|ModelNotFoundException parametry nebo rozsah, které druh nepřijme (po ověření příkazem nemá nastat)
     */
    public function refusal(RuleKind $kind, array $agreement): ?ToolOutcome
    {
        /** @var list<string> $evidence ověřil příkaz */
        $evidence = is_array($agreement['evidence'] ?? null) ? $agreement['evidence'] : [];
        if ($evidence === []) {
            return null;
        }
        /** @var array<string, mixed> $params */
        $params = is_array($agreement['params'] ?? null) ? $agreement['params'] : [];
        $area = $kind instanceof ProvenByApprovals ? $kind->approvedArea($kind->params($params)) : null;
        if ($area === null) {
            return ToolOutcome::error($kind instanceof ProvenByApprovals ? sprintf(self::NOT_PROVABLE, $kind->name(), $kind->provable()) : sprintf(LearningOffer::FROM_SENTENCE_ONLY, $kind->name()));
        }
        $scope = $this->scopes->get(self::text($agreement['scope_type'] ?? null));
        $scopeId = $scope->scopeId(is_string($agreement['scope_id'] ?? null) ? $agreement['scope_id'] : null, Company::current()->id);
        if ($this->streaks->changedRecently($kind, $area, $scope, $scopeId)) {
            return ToolOutcome::error(sprintf(self::CHANGED_RECENTLY, $kind->name()));
        }
        $approved = array_map(fn (Proposal $card) => SettledCards::ref($card), $this->streaks->of($kind, $area, $scope, $scopeId));
        if (count($evidence) < ApprovalStreaks::MINIMUM || array_diff($evidence, $approved) !== []) {
            return ToolOutcome::error(sprintf(self::NOT_PROVEN, $kind->name(), ApprovalStreaks::MINIMUM));
        }
        $declined = $this->declined->refusing($kind->name(), [$agreement], $params);

        return $declined === null ? null : ToolOutcome::error(sprintf(LearningOffer::DECLINED, SettledCards::ref($declined)));
    }

    /**
     * Klíč skupiny karty nabídky s důkazem: stejný cíl jako u odmítnutí ({@see OfferRefusals::targets()}: druh, rozsah,
     * oblast), ne znění, protože počet schválení v něm roste. Dokud taková karta čeká, druhá nevznikne. `null` u karty
     * z věty řemeslníka.
     *
     * @param  array<string, mixed>  $agreement  vstup příkazu dohody
     */
    public function groupKey(array $agreement): ?string
    {
        $target = ($agreement['evidence'] ?? []) === [] ? null
            : $this->declined->targets(self::text($agreement['kind'] ?? null), [$agreement], is_array($agreement['params'] ?? null) ? $agreement['params'] : [])[0] ?? null;

        return $target === null ? null : 'offer:'.hash('sha256', $target);
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }
}
