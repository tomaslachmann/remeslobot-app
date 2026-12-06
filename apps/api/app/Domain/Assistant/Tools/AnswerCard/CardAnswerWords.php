<?php

namespace App\Domain\Assistant\Tools\AnswerCard;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Support\Tenancy\CompanyContext;

/**
 * Kdo mu řekne, jak dopadla karta, na kterou odpověděl větou (review #1812 S1, L1). Když vyřízení karty spustí tah v jeho
 * rozhovoru ({@see CardConversation::answerStartsTurn()}), řekne mu výsledek ten tah jako po ťuknutí a tah s odpovědí smí
 * o kartě mlčet. Jinak žádný další tah nepřijde, takže tah s odpovědí bez slov skončit nesmí; stejně tak když odpověď
 * větou v tahu neprošla (třeba „schval obě“ a druhá chce podpis). Jedno pravidlo pro výsledek nástroje i konec tahu.
 */
final readonly class CardAnswerWords
{
    /** {@see CardConversation} až při použití: přes `TurnOrigins` vede na registr režimů a ten na tenhle modul (cyklus). */
    public function __construct(private TurnJournal $journal) {}

    /** Řekne mu výsledek karty `$proposalId` navazující tah v jeho rozhovoru? Čte ve firmě `$companyId`. */
    public function followUpTells(string $companyId, string $proposalId): bool
    {
        return CompanyContext::run($companyId, function () use ($proposalId): bool {
            $card = Proposal::query()->find($proposalId);

            return $card !== null && app(CardConversation::class)->answerStartsTurn($card);
        });
    }

    /** Musí tah `$turn` skončit jeho slovy, protože v něm Bára odpovídala na kartu větou a mlčet o tom nesmí? */
    public function needsWords(AssistantTurn $turn): bool
    {
        foreach ($this->journal->steps($turn)->toolResults() as $step) {
            if ($step->tool_name === AnswerCardTool::NAME
                && ($step->is_error || $step->proposal_id === null || ! $this->followUpTells($turn->companyId, $step->proposal_id))) {
                return true;
            }
        }

        return false;
    }
}
