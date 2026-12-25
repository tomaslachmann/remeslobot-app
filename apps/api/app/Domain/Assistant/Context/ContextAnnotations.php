<?php

namespace App\Domain\Assistant\Context;

use App\Domain\Ai\Prompt;
use App\Domain\Assistant\Subjects\SubjectDescription;
use stdClass;

/** Jen původ a podoba obsahu předaného modelu. Platnost záznamů se posuzuje až při kontrole. */
final readonly class ContextAnnotations
{
    /**
     * @param  list<PresentedRecord>  $toolMemory  v pořadí v bloku
     * @param  list<string>  $subjectParts  části, které subjekt vložil do svého popisu ({@see SubjectDescription::$parts})
     */
    public function __construct(public array $toolMemory = [], public array $subjectParts = []) {}

    public function encode(): stdClass
    {
        return (object) [
            'tool_memory' => array_map(fn (PresentedRecord $record): stdClass => (object) [
                'id' => $record->id,
                'shown' => $record->shown->value,
            ], $this->toolMemory),
            'subject_parts' => $this->subjectParts,
        ];
    }

    /** Starý tah bez anotací nebo bez některého údaje má neznámý obsah. Prázdný seznam naopak dokládá, že nic vloženo nebylo. */
    public static function from(Prompt $prompt): ?self
    {
        $records = $prompt->annotations->tool_memory ?? null;
        $parts = $prompt->annotations->subject_parts ?? null;
        if (! is_array($records) || ! is_array($parts)) {
            return null;
        }
        $names = [];
        foreach ($parts as $part) {
            if (! is_string($part)) {
                return null;
            }
            $names[] = $part;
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

        return new self($presented, $names);
    }
}
