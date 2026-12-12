<?php

namespace App\Http\Resources\Documents;

use App\Domain\Documents\Story\StoryStep;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Příběh vystaveného dokladu (#1511): kroky od nejstaršího. Mobil z kódu kroku (`kind`) a času složí větu příběhu.
 *
 * @property list<StoryStep> $resource
 */
final class DocumentStoryResource extends JsonResource
{
    public static $wrap = null;

    /**
     * @return array{steps: list<array{kind: string, at: string, channel: string|null, document_id: string|null}>}
     */
    public function toArray(Request $request): array
    {
        return [
            /**
             * Kroky příběhu od nejstaršího: kód kroku, čas v pásmu firmy (ISO 8601), kanál u odeslání a dobropis u kroku dobropisu.
             *
             * @var list<array{kind: string, at: string, channel: string|null, document_id: string|null}>
             */
            'steps' => array_map(fn (StoryStep $step) => [
                'kind' => $step->kind,
                'at' => $step->at->toIso8601String(),
                'channel' => $step->channel,
                'document_id' => $step->documentId,
            ], $this->resource),
        ];
    }
}
