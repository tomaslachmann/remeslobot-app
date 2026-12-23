<?php

namespace App\Domain\Papers\Content\Blocks\Paragraph;

use App\Domain\Papers\Content\Blocks\PaperBlockType;

/** Odstavec volného textu. */
final readonly class ParagraphBlock implements PaperBlockType
{
    public function name(): string
    {
        return 'paragraph';
    }

    public function schema(): string
    {
        return <<<'JSON'
            {"type":"object","additionalProperties":false,"required":["text"],"properties":{"text":{"type":"string","pattern":"\\S","maxLength":10000}}}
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
