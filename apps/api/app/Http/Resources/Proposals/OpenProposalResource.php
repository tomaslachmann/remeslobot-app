<?php

namespace App\Http\Resources\Proposals;

use App\Domain\Proposals\OpenProposal;
use App\Http\OpenApi\Json\JsonObject;
use App\Http\OpenApi\Names\Registries\ProposalTypeName;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Návrh, který čeká na rozhodnutí řemeslníka. `payload` je obsah návrhu v tvaru podle druhu
 * (`type`); větu k zobrazení z něj skládá aplikace. `answer_options` jsou odpovědi, které jde
 * poslat přesně tak, jak jsou; `free_text_field` je pole odpovědi vlastními slovy (`null` = jen
 * volby). `requires_signature`: souhlas musí podepsat zařízení a tento endpoint ho bez podpisu
 * odmítne (`signature_required`, #275). `cancel_offered` je schválení, ke kterému parťák po lhůtě
 * nabídl zrušení; odpovědět na ně jde dál.
 *
 * @property OpenProposal $resource
 */
final class OpenProposalResource extends JsonResource
{
    public static $wrap = null;

    /** @return array{id: string, type: string, status: string, payload: array<string, mixed>, answer_options: list<array<string, mixed>>, free_text_field: string|null, requires_signature: bool, created_at: string} */
    public function toArray(Request $request): array
    {
        $proposal = $this->resource->proposal;

        return [
            'id' => $proposal->id,
            /** @var ProposalTypeName */
            'type' => $proposal->type,
            /**
             * Jen otevřené stavy, výpis jiné nevrací. Výčet opakuje `ProposalStatus::open()`
             * (výběr `Proposals::open()`); shodu hlídá test kontraktu v `ProposalsApiTest`.
             *
             * @var 'pending'|'cancel_offered'
             */
            'status' => $proposal->status->value,
            /** @var JsonObject */
            'payload' => $proposal->payload,
            /** @var list<JsonObject> */
            'answer_options' => $this->resource->options->choices,
            'free_text_field' => $this->resource->options->freeTextField,
            'requires_signature' => $proposal->requires_signature,
            'created_at' => $proposal->created_at?->toIso8601ZuluString() ?? '',
        ];
    }
}
