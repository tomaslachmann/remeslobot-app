<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Ai\Prompt;
use stdClass;

/** Jen původ a podoba obsahu předaného modelu. Platnost záznamů se posuzuje až při kontrole. */
final readonly class ContextAnnotations
{
    /** @param  list<PresentedRecord>  $toolMemory  v pořadí v bloku */
    public function __construct(public array $toolMemory = [], public bool $includesSearchHistory = false) {}

    public function encode(): stdClass
    {
        return (object) [
            'tool_memory' => array_map(fn (PresentedRecord $record): stdClass => (object) [
                'id' => $record->id,
                'shown' => $record->shown->value,
            ], $this->toolMemory),
            'includes_search_history' => $this->includesSearchHistory,
        ];
    }

    /** Starý tah bez anotací má neznámý obsah. Prázdný seznam naopak dokládá, že blok nebyl. */
    public static function from(Prompt $prompt): ?self
    {
        $records = $prompt->annotations->tool_memory ?? null;
        $history = $prompt->annotations->includes_search_history ?? false;
        if (! is_array($records) || ! is_bool($history)) {
            return null;
        }
        $presented = [];
        foreach ($records as $record) {
            $id = $record instanceof stdClass ? $record->id ?? null : null;
            $shown = $record instanceof stdClass ? $record->shown ?? null : null;
            $shown = is_string($shown) ? RecordPresentation::tryFrom($shown) : null;
            if ($shown === null || ! is_string($id)) {
                return null;
            }
            $presented[] = new PresentedRecord($id, $shown);
        }

        return new self($presented, $history);
    }
}
