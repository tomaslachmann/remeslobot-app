<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Actions\Result;
use Illuminate\Http\Resources\Json\JsonResource;
use LogicException;

/**
 * Výsledek příkazu nad návrhem. Skládá se z uloženého výsledku příkazu, ne z aktuálního stavu
 * návrhu, takže opakovaný požadavek se stejným klíčem vrátí totéž. Literální `status` pro kontrakt
 * uvádí potomek.
 *
 * @property Result $resource
 */
abstract class ProposalResultResource extends JsonResource
{
    public static $wrap = null;

    protected function proposalId(): string
    {
        $id = $this->resource->data['proposal_id'] ?? null;

        return is_string($id) ? $id : throw new LogicException('Příkaz nad návrhem nevrátil jeho ID.');
    }
}
