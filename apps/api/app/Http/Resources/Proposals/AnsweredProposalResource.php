<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Actions\Result;
use App\Domain\Proposals\ProposalStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * Výsledek odpovědi na návrh. Skládá se z uloženého výsledku příkazu, ne z aktuálního stavu
 * návrhu, takže opakovaný požadavek se stejným klíčem vrátí totéž.
 *
 * @property Result $resource
 */
final class AnsweredProposalResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{proposal_id: string, status: 'answered'} */
    public function toArray(Request $request): array
    {
        return [
            'proposal_id' => $this->proposalId(),
            'status' => ProposalStatus::Answered->value,
        ];
    }

    private function proposalId(): string
    {
        $id = $this->resource->data['proposal_id'] ?? null;

        return is_string($id) ? $id : throw new LogicException('Odpověď na návrh nevrátila jeho ID.');
    }
}
