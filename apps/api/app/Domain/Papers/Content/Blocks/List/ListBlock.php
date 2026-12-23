<?php

namespace App\Domain\Papers\Content\Blocks\List;

use App\Domain\Papers\Content\Blocks\PaperBlockType;

/** Seznam s odrážkami, nebo číslovaný (`ordered`). */
final readonly class ListBlock implements PaperBlockType
{
    public function name(): string
    {
        return 'list';
    }

    public function schema(): string
    {
        return <<<'JSON'
            {"type":"object","additionalProperties":false,"required":["items","ordered"],"properties":{"items":{"type":"array","minItems":1,"maxItems":100,"items":{"type":"string","pattern":"\\S","maxLength":1000}},"ordered":{"type":"boolean"}}}
            JSON;
    }

    public function violation(array $slots): ?string
    {
        return null;
    }

    public function normalized(array $slots): array
    {
        return $slots;
    }

    public function fileIds(array $slots): array
    {
        return [];
    }
}
