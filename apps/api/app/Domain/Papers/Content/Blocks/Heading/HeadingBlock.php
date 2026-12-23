<?php

namespace App\Domain\Papers\Content\Blocks\Heading;

use App\Domain\Papers\Content\Blocks\PaperBlockType;

/** Nadpis dokumentu nebo jeho části; `level` 1 je nejvyšší. Název dokumentu je zvlášť, do bloků nepatří. */
final readonly class HeadingBlock implements PaperBlockType
{
    public function name(): string
    {
        return 'heading';
    }

    public function schema(): string
    {
        return <<<'JSON'
            {"type":"object","additionalProperties":false,"required":["text","level"],"properties":{"text":{"type":"string","pattern":"\\S","maxLength":200},"level":{"type":"integer","minimum":1,"maximum":3}}}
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
