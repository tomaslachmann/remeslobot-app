<?php

namespace App\Domain\Papers\Content\Blocks;

use App\Domain\Actions\Rejection;
use App\Domain\Ai\SchemaValidator;
use App\Domain\Papers\PapersServiceProvider;
use App\Support\Registry\NamedRegistry;

/**
 * Registr druhů bloků dokumentu (pod {@see PapersServiceProvider::BLOCK_TYPES}). Druh i sloty píše model, proto
 * neznámý druh a sloty mimo schéma jsou odmítnutí.
 *
 * @extends NamedRegistry<PaperBlockType>
 */
final class PaperBlockTypes extends NamedRegistry
{
    public const string INVALID = 'invalid_paper_block';

    /**
     * Druh bloku, jehož sloty odpovídají jeho schématu i vlastní kontrole.
     *
     * @param  array<string, mixed>  $slots
     * @param  int  $position  pořadí bloku v dokumentu od 1, do zprávy
     *
     * @throws Rejection
     */
    public function checked(string $type, array $slots, int $position): PaperBlockType
    {
        $module = $this->find($type) ?? throw self::invalid($position, 'neznámý druh, vyber z: '.implode(', ', $this->names()));
        $violations = SchemaValidator::violations($module->schema(), json_encode((object) $slots, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $violation = $violations === [] ? $module->violation($slots) : implode('; ', $violations);

        return $violation === null ? $module : throw self::invalid($position, $violation);
    }

    public static function invalid(int $position, string $why): Rejection
    {
        return new Rejection(self::INVALID, "Blok {$position} dokumentu není platný: {$why}.", ['position' => $position]);
    }

    protected function kind(): string
    {
        return 'Druh bloku dokumentu';
    }

    protected function type(): string
    {
        return PaperBlockType::class;
    }
}
