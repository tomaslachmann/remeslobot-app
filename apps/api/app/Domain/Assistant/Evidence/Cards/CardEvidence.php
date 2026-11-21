<?php

namespace App\Domain\Assistant\Evidence\Cards;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Evidence\EvidenceKind;
use App\Domain\Proposals\Proposal;

/**
 * Karta řemeslníkovi (`proposals/<uuid>`), jak ji nesou postřehy ve složce (#1216): o vzor z odpovědí na karty, nebo
 * o jednu jeho odpověď se nabídka opře. Druh adresy i pravidlo „vyřídil člověk“ jsou tytéž jako u vyřízených karet
 * složky ({@see SettledCards}): čekající karta, karta, kterou stáhla Bára nebo kód, ani vlastní nevyřízená nabídka Báry
 * odpovědí nejsou. Karta jiné firmy pod RLS není.
 */
final readonly class CardEvidence implements EvidenceKind
{
    public const string NAME = SettledCards::REF_KIND;

    public function __construct(private SettledCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function proves(string $id): bool
    {
        return $this->cards->decided(Proposal::query()->whereKey($id)->whereNotNull('settled_at'), 1)->isNotEmpty();
    }
}
