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
 * podmínek, které mu vzkázal; sleva a cena zůstávají pod dohodami). Jedna definice pro každý zdroj tahu: běžný tah,
 * navazující tah i myšlení; zdroj ji doplní jen o kartu, kterou v tahu předává sám, a ta tu podruhé není.
 *
 * Výběr je stejný jako vyřízené karty ve složce ({@see DossierSettledCards::cards()}, okno {@see Dossier::DAYS} dní
 * od začátku tahu), takže kontrola vidí aspoň to, co model. Jen výsledek `answered`: karta s příkazem, který po odpovědi
 * neprošel (`failed`), slova má, ale systém je odmítl provést, takže nic nedokládá (review #1350 S1). Slova nesou
 * čas odpovědi ({@see TradesmanWords::dated()}): „zítra“ z odpovědi před třemi dny je pořád posouditelné. Od nejstarší.
 * Čte ve firmě z `CompanyContext::run()` volajícího.
 */
final readonly class SubjectTradesmanWords
{
    public function __construct(private DossierSettledCards $cards, private PendingProposals $proposals, private TradesmanWords $words) {}

    /**
     * @param  list<string>  $relayed  karty, jejichž slova zdroj tahu dává sám
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(AssistantTurn $turn, array $relayed = []): array
    {
        // Registr subjektů z kontejneru až při čtení, stejně jako nástroje, které zakládají karty (`ProposeRuleTool`).
        $subject = app(TurnSubjects::class)->proposalSubjectOf($turn);
        $answered = $this->cards->cards($subject, $this->proposals->mergedIds($subject), $turn->startedAt->utc()->subDays(Dossier::DAYS))
            ->filter(fn (Proposal $card) => $card->outcome === SettlementOutcome::Answered && ! in_array($card->id, $relayed, true))
            ->reverse();

        return array_values(array_filter(array_map(fn (Proposal $card) => $this->words->dated($card), $answered->all())));
    }
}
