<?php

namespace Tests\Support\Proposals;

use App\Domain\Proposals\OpenProposal;
use App\Domain\Push\Categories\PushCategory;

/** Kategorie oznámení druhu `poll` registrovaného jen v testu ({@see PollType}): nový druh je modul a registrace. */
final class PollPush implements PushCategory
{
    public function name(): string
    {
        return 'poll';
    }

    public function text(OpenProposal $open): string
    {
        return 'Hlasování.';
    }

    public function actions(OpenProposal $open): array
    {
        return [];
    }
}
