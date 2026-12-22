<?php

namespace App\Domain\Assistant\Tools\ProposeRule\Learning;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\Approvals\ApprovalStreaks;
use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Rejections\OfferRefusals;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Proposals\Commands\AgreeRule\AgreeRuleCommand;
use App\Domain\Proposals\Proposal;
use App\Domain\Rules\Kinds\ProvenByApprovals;
use App\Domain\Rules\Kinds\RuleKind;

/**
 * Nabídka vyšší samostatnosti s důkazem (#264; zakladatel: „si Bára řekne sama s důkazem (5 z 5 karet schválených
 * beze změny)“): `propose_rule` s druhem doložitelným schváleními ({@see ProvenByApprovals}), parametry a `evidence`.
 * Není to nová cesta: vznikne stejná karta dohody jako z věty řemeslníka ({@see AgreeRuleCommand}, u peněz s podpisem
 * zařízení), jen s původem `proposal` a adresami důkazu. Tady je jediná pojistka navíc: důkaz musí být aspoň
 * {@see ApprovalStreaks::MINIMUM} karet z řady, kterou řemeslník v oblasti dohody schválil za sebou
 * ({@see ApprovalStreaks}, stejné čtení jako postřeh `approved_in_row`), a nabídku téhož cíle nesmí mít z posledního
 * měsíce odmítnutou ({@see OfferRefusals}). Kdy se ozvat, rozhoduje Bára; kód jen nepustí nabídku bez důkazu.
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class ApprovalProof
{
    /** `%1$s` druh dohody, `%2$d` nejmenší řada. TODO(#746): text pro model bez evalu. */
    public const string NOT_PROVEN = 'Nic se nenavrhlo: dohodu %1$s nabídneš sama, jen když řemeslník posledních %2$d nebo víc návrhů v té oblasti schválil '
        .'a žádný mezi nimi nezamítl. V evidence pošli adresy z refs řádku approved_in_row té oblasti; jiné záznamy ji nedoloží. Když takový řádek nemáš, nenabízej to.';

    public function __construct(private ApprovalStreaks $streaks, private OfferRefusals $declined) {}

    /**
     * Proč dohodu ze vstupu příkazu `$agreement` (po jeho ověření) s důkazem nabídnout nejde, nebo `null`: i u vstupu
     * bez důkazu, ten je kartou z věty řemeslníka.
     *
     * @param  array<string, mixed>  $agreement
     *
     * @throws Rejection parametry, které druh nepřijme (po ověření příkazem nemá nastat)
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
            return ToolOutcome::error(sprintf(LearningOffer::FROM_SENTENCE_ONLY, $kind->name()));
        }
        $approved = array_map(fn (Proposal $card) => SettledCards::ref($card), $this->streaks->of($area));
        if (count($evidence) < ApprovalStreaks::MINIMUM || array_diff($evidence, $approved) !== []) {
            return ToolOutcome::error(sprintf(self::NOT_PROVEN, $kind->name(), ApprovalStreaks::MINIMUM));
        }
        $declined = $this->declined->refusing($kind->name(), [$agreement], $params);

        return $declined === null ? null : ToolOutcome::error(sprintf(LearningOffer::DECLINED, SettledCards::ref($declined)));
    }
}
