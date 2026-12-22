<?php

namespace App\Domain\Assistant\Approvals;

use App\Domain\Actions\Action;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\ActionAreas;
use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Rejections\RejectionStreak;
use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\Commands\GrantedByAgreement;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Types\Approval\ApprovalCall;
use App\Domain\Proposals\Types\Approval\ApprovalType;
use App\Domain\Proposals\WithdrawnBy;
use Carbon\CarbonImmutable;

/**
 * Návrhy, které řemeslník v oblasti samostatnosti schválil za sebou (#264; zakladatel: „Po oblastech, Bára si řekne
 * s důkazem“): důkaz nabídky vyšší samostatnosti. Jedno čtení pro postřeh ve složce porady (`approved_in_row`) i pro
 * ověření důkazu v `propose_rule`, ať fakt, který Bára vidí, a pojistka kódu počítají stejně.
 *
 * Počítají se rozhodnutí člena firmy na kartě schválení: souhlas řadu prodlouží, zamítnutí ji ukončí. Kartu, kterou
 * vyřídila dohoda, stáhla Bára nebo kód, a schválený příkaz, který se neprovedl, nikdo nerozhodl; řadu nemění
 * (stejně jako {@see RejectionStreak}). Schválení je vždy „beze změny“: karta se před
 * souhlasem upravit nedá, úprava je nová karta. Oblast karty je oblast akcí, které by její příkaz po souhlasu provedl
 * a o kterých rozhoduje dohoda ({@see GrantedByAgreement}, {@see ActionAreas}); text karty se nečte. Karta bez takového
 * příkazu, nebo s akcemi víc oblastí, do žádné řady nepatří. Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class ApprovalStreaks
{
    /** Nejmenší řada, o kterou se nabídka opře (#264: „5 z 5 karet schválených beze změny“). */
    public const int MINIMUM = 5;

    /** Tolik nejnovějších rozhodnutí na kartách schválení se prohlíží. */
    private const int LOOKBACK = 60;

    public function __construct(private SettledCards $cards, private ActionAreas $areas) {}

    /**
     * Karty schválené za sebou podle oblasti, nejnovější první; jen rozhodnutí od `$since` (bez něj {@see self::LOOKBACK}
     * nejnovějších). Oblast, jejíž nejnovější rozhodnutí je zamítnutí, tu není.
     *
     * @return array<string, list<Proposal>>
     */
    public function byArea(?CarbonImmutable $since = null): array
    {
        $decisions = SettledCards::ofCompany($since)->where('type', ApprovalType::NAME)
            ->whereIn('outcome', [SettlementOutcome::Approved, SettlementOutcome::Declined]);
        $streaks = [];
        $ended = [];
        foreach ($this->cards->decided($decisions, self::LOOKBACK, withdrawnBy: WithdrawnBy::MEMBERS) as $card) {
            $area = $this->areaOf($card);
            if ($area === null || isset($ended[$area])) {
                continue;
            }
            if ($card->outcome === SettlementOutcome::Approved) {
                $streaks[$area][] = $card;
            } else {
                $ended[$area] = true;
            }
        }

        return $streaks;
    }

    /**
     * Karty schválené za sebou v oblasti `$area`, nejnovější první.
     *
     * @return list<Proposal>
     */
    public function of(string $area): array
    {
        return $this->byArea()[$area] ?? [];
    }

    /** Oblast samostatnosti, o kterou na kartě jde, nebo `null`. */
    private function areaOf(Proposal $card): ?string
    {
        [$command, $call] = ApprovalCall::stored($card->payload, app(DeferredCommands::class)) ?? [null, null];
        if (! $command instanceof GrantedByAgreement || $call === null) {
            return null;
        }
        try {
            $actions = $command->grantedActions($call->input);
        } catch (Rejection) {
            return null;
        }
        $areas = array_unique(array_map(fn (Action $action) => $this->areas->of($action::class)?->name(), $actions));

        return count($areas) === 1 ? $areas[0] : null;
    }
}
