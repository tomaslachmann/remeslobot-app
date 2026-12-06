<?php

namespace App\Domain\Assistant\Tools\AnswerCard;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Internal\TurnStepRecord;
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

    /**
     * Musí tah `$turn` skončit jeho slovy, protože v něm Bára odpovídala na kartu větou a mlčet o tom nesmí? U každé karty
     * rozhoduje poslední výsledek; chyba bez karty (cizí slova, neplatná odpověď) jen tehdy, když po ní v tahu žádná
     * odpověď větou neprošla (review #1812 kolo 3, L1).
     */
    public function needsWords(AssistantTurn $turn): bool
    {
        $calls = array_values(array_filter($this->journal->steps($turn)->toolResults(), fn (TurnStepRecord $step) => $step->tool_name === AnswerCardTool::NAME));
        $lastByCard = [];
        foreach ($calls as $index => $step) {
            if ($step->proposal_id !== null) {
                $lastByCard[$step->proposal_id] = $step;
            } elseif ($step->is_error && ! array_any(array_slice($calls, $index + 1), fn (TurnStepRecord $later) => ! $later->is_error)) {
                return true;
            }
        }

        return array_any($lastByCard, fn (TurnStepRecord $step, string $card) => $step->is_error || ! $this->followUpTells($turn->companyId, $card));
    }
}
