<?php

namespace App\Domain\Assistant\Tools\AskForDecision\InAnswer;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Assistant\Tools\WithdrawProposal\ProposalWithdrawal;
use App\Domain\Proposals\ProposalStatus;
use App\Domain\Proposals\Subjects\ProposalSubjects;

/**
 * Čekající karty, na které se Bára otázkou v odpovědi ptá (`proposal_ids` u `ask_for_decision`, ADR 0049 dodatek): id od
 * modelu se ověří stejně jako u odpovědi větou (karta firmy tahu, řemeslník ji vidí a čeká). Otázka je tím fakt, ne jen
 * text: když s odpovědí odejde, nese ji záznam odpovědi (`QuestionCards`) a `CardInReach` podle ní pozná, že mu Bára kartu předložila.
 */
final readonly class AskedCards
{
    public function __construct(private ProposalWithdrawal $cards, private ProposalSubjects $subjects) {}

    /** @return list<string>|null id čekajících karet z volání (bez pole žádné); `null`, když některé id čekající kartě nepatří */
    public function waiting(ToolCall $call, ToolRun $run): ?array
    {
        $ids = $call->input['proposal_ids'] ?? [];
        if (! is_array($ids)) {
            return null;
        }
        $waiting = [];
        foreach ($ids as $id) {
            $card = $this->cards->find($run, $id);
            if ($card === null || ! in_array($card->status, ProposalStatus::open(), true) || ! $this->subjects->visibleTo($card->subject_type, $card->subject_id, $run->actor()->id)) {
                return null;
            }
            $waiting[] = $card->id;
        }

        return array_values(array_unique($waiting));
    }
}
