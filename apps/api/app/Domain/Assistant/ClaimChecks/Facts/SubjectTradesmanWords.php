<?php

namespace App\Domain\Assistant\ClaimChecks\Facts;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Context\Dossier\Dossier;
use App\Domain\Assistant\Context\Dossier\DossierSettledCards;
use App\Domain\Assistant\Subjects\TurnSubjects;
use App\Domain\Proposals\PendingProposals;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\SettlementOutcome;

/**
 * Podklad {@see ClaimCheck::TRADESMAN_WORDS} ze všech karet subjektu tahu, na které řemeslník odpověděl (#1989; zakladatel
 * 13. 12. 2026: „Ano, vždy (Doporučeno)“: Bára smí zákazníkovi kdykoli zopakovat, co jí k němu řemeslník řekl, včetně
 * podmínek, které mu vzkázal, a cenu, kterou mu sám řekl, i za pár dní: „Ano, zopakuje sama (Doporučeno)“; novou cenu
 * ani slevu sama nedává). Jedna definice pro každý zdroj tahu: běžný tah, navazující tah i myšlení; zdroj sem dá jen
 * karty, které v tahu předává sám, a každá je v podkladech jednou.
 *
 * Výběr je stejný jako vyřízené karty ve složce ({@see DossierSettledCards::cards()}, okno {@see Dossier::DAYS} dní
 * od začátku tahu). Model zákaznického tahu složku nevidí (je jen pro myšlení), zná ta slova jen z dřívějších tahů:
 * ze zpráv, které zákazníkovi poslal, a v myšlení ze složky. Jen výsledek `answered`: karta s příkazem, který po odpovědi
 * neprošel (`failed`), slova má, ale systém je odmítl provést, takže nic nedokládá (review #1350 S1); zamítnutou ani
 * staženou kartu řemeslník nezodpověděl. Všechna slova nesou čas odpovědi ({@see TradesmanWords::dated()}) a jdou od
 * nejstarší odpovědi, i ta, která zdroj předává: platí pozdější slova k téže věci (věta pokynu `CheckFactsGuide::WORDS_ORDER`).
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class SubjectTradesmanWords
{
    public function __construct(private DossierSettledCards $cards, private PendingProposals $proposals, private TradesmanWords $words) {}

    /**
     * @param  list<Proposal>  $relayed  karty, které zdroj tahu předává sám (navazující tah, myšlení po odpovědi)
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(AssistantTurn $turn, array $relayed = []): array
    {
        // Registr subjektů z kontejneru až při čtení, stejně jako nástroje, které zakládají karty (`ProposeRuleTool`).
        $subject = app(TurnSubjects::class)->proposalSubjectOf($turn);
        $ids = array_map(fn (Proposal $card) => $card->id, $relayed);
        $cards = $this->cards->cards($subject, $this->proposals->mergedIds($subject), $turn->startedAt->utc()->subDays(Dossier::DAYS))
            ->filter(fn (Proposal $card) => self::evidences($card) && ! in_array($card->id, $ids, true))
            ->concat($relayed)
            ->sortBy(fn (Proposal $card) => $card->answered_at?->utc()->format('Y-m-d H:i:s.u') ?? '9999');

        return array_values(array_filter(array_map(fn (Proposal $card) => $this->words->dated($card), $cards->values()->all())));
    }

    /**
     * Dokládají slova řemeslníka z karty něco? Jen s výsledkem `answered` (viz výše). Stejný výběr používá i blok `in_flight`
     * tahu zákazníka (`AnswersToRelay`, #1993): Bára tam vidí jen odpovědi, které jí kontrola tvrzení pak uzná.
     */
    public static function evidences(Proposal $card): bool
    {
        return $card->outcome === SettlementOutcome::Answered;
    }
}
