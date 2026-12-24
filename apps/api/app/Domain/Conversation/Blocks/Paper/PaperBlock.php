<?php

namespace App\Domain\Conversation\Blocks\Paper;

use App\Domain\Conversation\Blocks\BlockType;

/**
 * Dokument, který Bára právě napsala, upravila nebo ukázala (#2286): `paper_id`, podle kterého aplikace pod kartou
 * otevře PDF poslední verze, a název v době zápisu bloku.
 */
final readonly class PaperBlock implements BlockType
{
    public const string NAME = 'paper';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): string
    {
        return '{"type":"object","properties":{"paper_id":{"type":"string"},"title":{"type":"string"}},"required":["paper_id","title"],"additionalProperties":false}';
    }

    public function brief(array $slots): array
    {
        return array_intersect_key($slots, ['title' => true]);
    }
}
