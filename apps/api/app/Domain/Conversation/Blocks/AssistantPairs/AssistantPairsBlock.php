<?php

namespace App\Domain\Conversation\Blocks\AssistantPairs;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Tools\AssistantPairs\ChooseAssistantPairTool;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\Pairs\AssistantPair;
use App\Domain\Conversation\Blocks\BlockType;

/**
 * Nabídka čtyř dvojic jméno a hlas ({@see AssistantPair}, #1649): `pairs` jsou dvojice v pořadí, jak je aplikace ukáže
 * (klíč, jméno, rod, popis hlasu a odkaz na ukázku, `null`, dokud ukázky nejsou). Ťuknutí na dvojici je přímá volba
 * ({@see ChooseAssistantPairTool}); aplikaci k tomu stačí klíč.
 */
final readonly class AssistantPairsBlock implements BlockType
{
    public const string NAME = 'assistant_pairs';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        $pair = StrictSchema::objectJson([
            'key' => json_encode(['type' => 'string', 'enum' => array_column(AssistantPair::cases(), 'value')], StrictSchema::JSON_FLAGS),
            'name' => '{"type":"string"}',
            'gender' => json_encode(['type' => 'string', 'enum' => array_column(AssistantGender::cases(), 'value')], StrictSchema::JSON_FLAGS),
            'voice' => '{"type":"string"}',
            'description' => '{"type":"string"}',
            'sample_url' => '{"type":["string","null"]}',
        ]);

        return StrictSchema::objectJson(['pairs' => '{"type":"array","items":'.$pair.'}']);
    }

    /** Nabídka je stále táž čtyři dvojice, Báře stačí jejich klíče. */
    public function brief(array $slots): array
    {
        $pairs = is_array($slots['pairs'] ?? null) ? $slots['pairs'] : [];

        return ['pairs' => array_values(array_filter(array_column($pairs, 'key'), is_string(...)))];
    }
}
