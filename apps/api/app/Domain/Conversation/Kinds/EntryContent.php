<?php

namespace App\Domain\Conversation\Kinds;

use App\Domain\Actions\Rejection;

/**
 * Obsah a odkazy zapisovaného záznamu, jak je ověřuje modul druhu ({@see EntryKind::validate()}).
 */
final readonly class EntryContent
{
    /** Kód odmítnutí neplatného obsahu nebo odkazů. */
    public const string INVALID = 'invalid_entry';

    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public array $body,
        public ?string $proposalId = null,
        public ?string $stepId = null,
    ) {}

    /**
     * Záznam odkazuje přesně na tyto záznamy (`proposal`, `step`), na žádné jiné.
     *
     * @param  list<'proposal'|'step'>  $refs
     *
     * @throws Rejection
     */
    public function assertRefs(array $refs): void
    {
        $present = array_keys(array_filter(['proposal' => $this->proposalId, 'step' => $this->stepId], fn (?string $id) => $id !== null));
        sort($refs);

        if ($present !== $refs) {
            throw new Rejection(self::INVALID, sprintf('Záznam má odkazovat na [%s], odkazuje na [%s].', implode(', ', $refs), implode(', ', $present)));
        }
    }
}
