<?php

namespace App\Domain\Conversation\Blocks;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Conversation\ConversationServiceProvider;
use App\Domain\Conversation\Kinds\EntryContent;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů bloků (pod {@see ConversationServiceProvider::BLOCK_TYPES}). Druh bloku přichází
 * ze zapisovaného obsahu, proto neznámý druh i sloty mimo schéma druhu jsou odmítnutí.
 *
 * @extends NamedRegistry<BlockType>
 */
final class BlockTypes extends NamedRegistry
{
    /**
     * Ověří, že druh bloku existuje a sloty odpovídají jeho schématu.
     *
     * @param  array<string, mixed>  $slots
     *
     * @throws Rejection
     */
    public function validate(string $type, array $slots): void
    {
        $module = $this->find($type) ?? throw new Rejection(EntryContent::INVALID, "Druh bloku {$type} neexistuje.");
        $json = json_encode($slots === [] ? (object) [] : $slots, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $violations = SchemaValidator::violations($module->schema(), $json);

        if ($violations !== []) {
            throw new Rejection(EntryContent::INVALID, "Sloty bloku {$type} neodpovídají jeho schématu: ".implode('; ', $violations).'.');
        }
    }

    /** Blok pro historii tahu (#806). Druh, který registr už nezná (starý blok), nese jen jméno. */
    public function brief(Block $block): Block
    {
        return new Block($block->type, $this->find($block->type)?->brief($block->slots) ?? []);
    }

    protected function kind(): string
    {
        return 'Druh bloku';
    }

    protected function type(): string
    {
        return BlockType::class;
    }
}
