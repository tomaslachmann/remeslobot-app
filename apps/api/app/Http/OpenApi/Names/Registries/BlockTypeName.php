<?php

namespace App\Http\OpenApi\Names\Registries;

use App\Domain\Conversation\Blocks\BlockTypes;
use App\Http\OpenApi\Names\RegistryNames;

/** Druh bloku v rozhovoru z registru {@see BlockTypes} (`block.type` v záznamu rozhovoru). */
final class BlockTypeName implements RegistryNames
{
    public static function names(): array
    {
        return app(BlockTypes::class)->names();
    }
}
