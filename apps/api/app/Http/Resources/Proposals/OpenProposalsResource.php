<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Proposals\OpenProposal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Návrhy firmy, které čekají na rozhodnutí, od nejstaršího.
 *
 * @property list<OpenProposal> $resource
 */
final class OpenProposalsResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{proposals: AnonymousResourceCollection<int, OpenProposalResource>} */
    public function toArray(Request $request): array
    {
        return ['proposals' => OpenProposalResource::collection($this->resource)];
    }
}
