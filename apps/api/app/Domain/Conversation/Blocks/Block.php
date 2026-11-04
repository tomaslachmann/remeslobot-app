<?php

namespace App\Domain\Conversation\Blocks;

/**
 * Blok, který parťák podá řemeslníkovi do rozhovoru (CONTEXT: Blok): druh ({@see BlockType})
 * a sloty podle schématu druhu. V záznamu rozhovoru je jako obsah `{"type", "slots"}`.
 */
final readonly class Block
{
    /**
     * @param  array<string, mixed>  $slots
     */
    public function __construct(
        public string $type,
        public array $slots,
    ) {}

    /**
     * Obsah záznamu rozhovoru druhu blok.
     *
     * @return array{type: string, slots: array<string, mixed>}
     */
    public function body(): array
    {
        return ['type' => $this->type, 'slots' => $this->slots];
    }
}
