<?php

namespace App\Domain\Assistant\Evidence\Cards;

use App\Domain\Assistant\Evidence\EvidenceKind;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;

/**
 * Karta řemeslníkovi (`proposals/<uuid>`), jak ji nesou postřehy ve složce (#1216): o vzor z odpovědí na karty, nebo
 * o jednu jeho odpověď se nabídka opře. Důkazem je jen karta vyřízená člověkem, stejně jako u vyřízených karet složky
 * (kdo ji vyřídil, říká {@see CardConversation::decider()}). Čekající karta, karta, kterou stáhla Bára nebo kód,
 * ani vlastní nevyřízená nabídka Báry odpovědí nejsou. Karta jiné firmy pod RLS není.
 */
final readonly class CardEvidence implements EvidenceKind
{
    public const string NAME = 'proposals';

    public function __construct(private CardConversation $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function proves(string $id): bool
    {
        $card = Proposal::query()->whereKey($id)->whereNotNull('settled_at')->first();

        return $card !== null && $this->cards->decider($card) !== null;
    }
}
