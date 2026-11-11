<?php

namespace App\Domain\Conversation\Blocks\LearnedWeek;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Memories\MemoryOrigin;
use App\Support\Text\Shortened;

/**
 * Co se Bára tento týden naučila (#286, K5: zlepšování musí být vidět): paměti od nejstarší, každá
 * s adresou, větou, o kom nebo o čem je (`about`, jméno člověka nebo název zakázky; `null`
 * u paměti o řemeslníkovi a bez vazby), odkud to Bára ví a kdy si to zapamatovala. Větu i nadpis
 * skládá aplikace ze šablony, text paměti je beze změny.
 */
final readonly class LearnedWeekBlock implements BlockType
{
    public const string NAME = 'learned_week';

    /** Kolik pamětí a kolik znaků textu nese výtah bloku v historii, jako u ostatních bloků (#806). */
    private const int BRIEF_ITEMS = 10;

    private const int BRIEF_TEXT = 80;

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        $origin = json_encode(['type' => 'string', 'enum' => array_column(MemoryOrigin::cases(), 'value')], StrictSchema::JSON_FLAGS);
        $memory = StrictSchema::objectJson([
            'address' => '{"type":"string"}',
            'text' => '{"type":"string"}',
            'about' => '{"type":["string","null"]}',
            'origin' => $origin,
            'remembered_at' => '{"type":"string"}',
        ]);

        return StrictSchema::objectJson(['memories' => '{"type":"array","items":'.$memory.'}']);
    }

    /**
     * Věty s adresou a o kom jsou, aby Bára věděla, co je „to s tím psem“, a mohla to na požádání
     * zapomenout. Celou paměť si dohledá podle adresy.
     */
    public function brief(array $slots): array
    {
        $memories = is_array($slots['memories'] ?? null) ? array_values(array_filter($slots['memories'], is_array(...))) : [];
        $omitted = count($memories) - self::BRIEF_ITEMS;
        $briefs = array_map(fn (array $memory): array => array_map(
            fn (mixed $value): mixed => is_string($value) ? Shortened::to($value, self::BRIEF_TEXT) : $value,
            array_intersect_key($memory, ['address' => true, 'text' => true, 'about' => true]),
        ), array_slice($memories, 0, self::BRIEF_ITEMS));

        return ['memories' => $briefs, ...($omitted > 0 ? ['omitted' => $omitted] : [])];
    }
}
