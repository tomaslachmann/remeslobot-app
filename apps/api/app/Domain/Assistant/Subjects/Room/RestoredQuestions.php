<?php

namespace App\Domain\Assistant\Subjects\Room;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Actions\RestoreProposal;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Proposal;
use Illuminate\Support\Facades\Log;

/**
 * Po vrácení přiřazení se zavřel nástupce otázky, který vznikl nad vrácenou zprávou (#619). Původní otázku
 * z doby před přiřazením nikdo nezodpověděl a pořád platí, takže se obnoví a řemeslník ji uvidí jako předtím
 * (rozhodnutí zakladatele 9. 11. 2026, #794). Nahrazování jsou stále stejné kroky {@see SupersedeProposal},
 * obnovu dělá {@see RestoreProposal}; tady se jen vybírá, co z řetězu platí.
 *
 * Neplatí otázka, kterou Bára položila nad vrácenou zprávou ({@see $returnedTurnIds}): ta se zavřela stejně
 * jako její nástupce. Řetěz Q1→Q2→Q3 se zavřeným Q3 se proto vrací k nejbližšímu předchůdci, který nad vrácenou
 * zprávou nevznikl, a když takový není, nic se neobnoví. Otázku, kterou řemeslník stihl rozhodnout, nahradit nešlo
 * a její nástupce se nezavírá, takže se sem nedostane.
 */
final readonly class RestoredQuestions
{
    public function __construct(private Actions $actions) {}

    /**
     * Obnoví, co se obnovit má, po zavřených kartách. Vrací počet obnovených otázek.
     *
     * @param  list<Proposal>  $closed  karty zavřené vrácením
     * @param  list<string>  $returnedTurnIds  tahy, které vzaly vrácenou zprávu
     */
    public function restore(StoredEvent $event, array $closed, array $returnedTurnIds): int
    {
        $restored = 0;
        foreach ($closed as $card) {
            $original = $this->original($card, $returnedTurnIds);
            if ($original === null) {
                continue;
            }
            $result = $this->actions->run(Actor::assistant($event->companyId), new RestoreProposal($original->id, $this->successorOf($original)->id, $card->id), "room.unassigned:{$event->id}:restore:{$card->id}");
            if ($result->ok()) {
                $restored++;
            } else {
                Log::warning('Po vrácení přiřazení se nepovedlo obnovit nahrazenou otázku.', ['proposal_id' => $original->id, 'code' => $result->data['code'] ?? null, 'reason' => $result->reason]);
            }
        }

        return $restored;
    }

    /**
     * Nejbližší předchůdce zavřené karty, který nevznikl nad vrácenou zprávou.
     *
     * @param  list<string>  $returnedTurnIds
     */
    private function original(Proposal $card, array $returnedTurnIds): ?Proposal
    {
        for ($prior = $this->predecessorOf($card); $prior !== null; $prior = $this->predecessorOf($prior)) {
            if (! in_array($prior->turn_id, $returnedTurnIds, true)) {
                return $prior;
            }
        }

        return null;
    }

    private function predecessorOf(Proposal $card): ?Proposal
    {
        return $card->supersedes_id === null ? null : Proposal::query()->find($card->supersedes_id);
    }

    private function successorOf(Proposal $original): Proposal
    {
        return Proposal::query()->where('supersedes_id', $original->id)->firstOrFail();
    }
}
