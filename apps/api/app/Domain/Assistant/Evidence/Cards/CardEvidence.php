<?php

namespace App\Domain\Assistant\Evidence\Cards;

use App\Domain\Assistant\Context\Dossier\Cards\SettledCards;
use App\Domain\Assistant\Evidence\EvidenceKind;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Proposals\WithdrawnBy;

/**
 * Karta řemeslníkovi (`proposals/<uuid>`), jak ji nesou postřehy ve složce (#1216): o vzor z odpovědí na karty, nebo
 * o jednu jeho odpověď se nabídka opře. Druh adresy, pravidlo „vyřízená“ i „vyřídil člověk“ jsou tytéž jako u vyřízených
 * karet složky ({@see SettledCards}), jen člověkem je tu člen firmy: kartu staženou zákazníkem přes odkaz řemeslník
 * nerozhodl (orchestrátor k S1 v #1316). Čekající karta, karta, kterou stáhla Bára nebo kód, ani vlastní nevyřízená
 * nabídka Báry odpovědí nejsou. Karta jiné firmy pod RLS není.
 */
final readonly class CardEvidence implements EvidenceKind
{
    public const string NAME = SettledCards::REF_KIND;

    public function __construct(private SettledCards $cards) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function proves(string $id, SubjectRef $subject): bool
    {
        return $this->cards->decided(SettledCards::card($id), 1, withdrawnBy: WithdrawnBy::MEMBERS)->isNotEmpty();
    }

    /** Stačí jedna odpověď (`basis` answer); vzor si tři vyžádá nabídka sama. */
    public function minimum(): int
    {
        return 1;
    }

    /** Odmítnutí nabídky z karet hlídá jen její cíl (#1215). */
    public function spentByRefusal(): bool
    {
        return false;
    }
}
