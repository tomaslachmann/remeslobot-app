<?php

namespace App\Domain\Papers\Content\Blocks\Photos;

use App\Domain\Papers\Content\Blocks\PaperBlockType;

/** Fotky jako odkazy na soubory firmy, v pořadí, jak se ukážou. */
final readonly class PhotosBlock implements PaperBlockType
{
    public function name(): string
    {
        return 'photos';
    }

    public function schema(): string
    {
        return <<<'JSON'
            {"type":"object","additionalProperties":false,"required":["file_ids"],"properties":{"file_ids":{"type":"array","minItems":1,"maxItems":30,"uniqueItems":true,"items":{"type":"string","format":"uuid"}}}}
            JSON;
    }

    public function violation(array $slots): ?string
    {
        return null;
    }

    public function fileIds(array $slots): array
    {
        $ids = is_array($slots['file_ids'] ?? null) ? $slots['file_ids'] : [];

        return array_values(array_filter($ids, is_string(...)));
    }
}
