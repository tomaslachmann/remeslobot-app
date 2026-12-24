<?php

namespace App\Domain\Conversation\Blocks\Paper;

use App\Domain\Conversation\Blocks\Block;
use App\Domain\Conversation\Blocks\BlockType;
use App\Domain\Conversation\Blocks\PaperCard;

/**
 * Dokument, který Bára právě napsala, upravila nebo ukázala (#2286): `paper_id`, podle kterého aplikace pod kartou
 * otevře PDF poslední verze, a název v době zápisu bloku.
 */
final readonly class PaperBlock implements BlockType, PaperCard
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

    public function card(string $paperId, string $title): Block
    {
        return new Block(self::NAME, ['paper_id' => $paperId, 'title' => $title]);
    }

    public function brief(array $slots): array
    {
        return array_intersect_key($slots, ['title' => true]);
    }
}
