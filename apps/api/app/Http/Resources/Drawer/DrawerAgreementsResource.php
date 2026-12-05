<?php

namespace App\Http\Resources\Drawer;

use App\Domain\Drawer\Sections\Agreements\AgreementsOverview;
use App\Http\Resources\Proposals\OpenProposalResource;
use App\Http\Resources\Proposals\ProposalCard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\MissingValue;

/**
 * Přihrádka Dohody (#295, návrh 33): pět oddílů v pořadí, v jakém je aplikace kreslí. Oddíl „Čeká na tvoje ano“
 * (`waiting`) nese odpověď jen, když něco čeká.
 *
 * @property AgreementsOverview $resource
 */
final class DrawerAgreementsResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @param  list<ProposalCard>  $waiting  karty čekajících návrhů dohod ve stejném pořadí jako v přehledu
     */
    public function __construct(AgreementsOverview $overview, private readonly array $waiting)
    {
        parent::__construct($overview);
    }

    /** @return array{autonomy: list<array{area: string, level: string, allows: bool}>, rules: AnonymousResourceCollection<int, DrawerRuleResource>, learned: DrawerRecordPageResource, waiting: MissingValue|AnonymousResourceCollection<int, OpenProposalResource>, fixed_boundaries: list<array{code: string, per_day?: int, from?: string, until?: string}>} */
    public function toArray(Request $request): array
    {
        $overview = $this->resource;

        return [
            'autonomy' => $overview->autonomy,
            'rules' => DrawerRuleResource::collection($overview->rules),
            'learned' => new DrawerRecordPageResource($overview->learned),
            'waiting' => $this->waiting === [] ? new MissingValue : OpenProposalResource::collection($this->waiting),
            'fixed_boundaries' => $overview->fixedBoundaries,
        ];
    }
}
