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
 * skládá aplikace ze šablony, text paměti je beze změny. Vedle pamětí dohody, které z návrhu Báry
 * řemeslník potvrdil (#1222): ID verze, věta dohody, pro koho platí (`scope`) a kdy začala platit.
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

        $agreement = StrictSchema::objectJson([
            'id' => '{"type":"string"}',
            'sentence' => '{"type":"string"}',
            'scope' => '{"type":"string"}',
            'agreed_at' => '{"type":"string"}',
        ]);

        return StrictSchema::objectJson([
            'memories' => '{"type":"array","items":'.$memory.'}',
            'agreements' => '{"type":"array","items":'.$agreement.'}',
        ]);
    }

    /**
     * Věty s adresou a o kom jsou, aby Bára věděla, co je „to s tím psem“, a mohla to na požádání
     * zapomenout. Celou paměť si dohledá podle adresy.
     */
    public function brief(array $slots): array
    {
        $memories = $this->items($slots['memories'] ?? null);
        $agreements = $this->items($slots['agreements'] ?? null);
        $omitted = max(0, count($memories) - self::BRIEF_ITEMS) + max(0, count($agreements) - self::BRIEF_ITEMS);

        return [
            'memories' => $this->shortened($memories, ['address', 'text', 'about']),
            'agreements' => $this->shortened($agreements, ['sentence', 'scope']),
            ...($omitted > 0 ? ['omitted' => $omitted] : []),
        ];
    }

    /** @return list<array<mixed>> */
    private function items(mixed $slot): array
    {
        return is_array($slot) ? array_values(array_filter($slot, is_array(...))) : [];
    }

    /**
     * Prvních {@see self::BRIEF_ITEMS} položek jen s polem `$keys`, dlouhé texty zkrácené.
     *
     * @param  list<array<mixed>>  $items
     * @param  list<string>  $keys
     * @return list<array<mixed>>
     */
    private function shortened(array $items, array $keys): array
    {
        return array_map(fn (array $item): array => array_map(
            fn (mixed $value): mixed => is_string($value) ? Shortened::to($value, self::BRIEF_TEXT) : $value,
            array_intersect_key($item, array_flip($keys)),
        ), array_slice($items, 0, self::BRIEF_ITEMS));
    }
}
