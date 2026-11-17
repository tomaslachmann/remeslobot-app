<?php

namespace App\Domain\Push\Categories\Notice;

use App\Domain\Proposals\OpenProposal;
use App\Domain\Proposals\Types\Notice\NoticeType;
use App\Domain\Push\Categories\PushCategory;

/** Oznámení: věta z obsahu, jedna akce „Beru na vědomí“. */
final readonly class NoticePush implements PushCategory
{
    public function name(): string
    {
        return NoticeType::NAME;
    }

    public function text(OpenProposal $open): string
    {
        $text = $open->proposal->payload['text'] ?? null;

        return is_string($text) && $text !== '' ? $text : 'Máš novou zprávu.';
    }

    public function actions(OpenProposal $open): array
    {
        return [['id' => 'acknowledge', 'title' => 'Beru na vědomí']];
    }
}
