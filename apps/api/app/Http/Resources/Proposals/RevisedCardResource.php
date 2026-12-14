<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Proposals\CardLines\RevisedCard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Výsledek úpravy položek z karty: nová verze konceptu a karta, která čekající nahradila. Náhled a částku nové karty
 * aplikace načte z výpisu návrhů; původní karta je stažená a její souhlas propadl.
 *
 * @property RevisedCard $resource
 */
final class RevisedCardResource extends JsonResource
{
    public static $wrap = null;

    public function __construct(RevisedCard $revised)
    {
        parent::__construct($revised);
    }

    /** @return array{version: int, proposal_id: string|null, blockers: list<array{code: string, reason: string}>} */
    public function toArray(Request $request): array
    {
        return [
            /** Verze konceptu po úpravě. */
            'version' => $this->resource->version,
            /**
             * Karta nad upravenými položkami; při úpravě beze změny táž karta. `null`, když koncept teď vystavit nejde:
             * karta nevznikla a důvody jsou v `blockers`.
             *
             * @format uuid
             */
            'proposal_id' => $this->resource->proposalId,
            /** Co vystavení brání (`code`, věta `reason`); prázdné, když karta vznikla. */
            'blockers' => $this->resource->blockers,
        ];
    }
}
