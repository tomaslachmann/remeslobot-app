<?php

namespace App\Domain\Assistant\Evidence\Instructions;

use App\Domain\Assistant\Evidence\EvidenceKind;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Support\Tenancy\UserContext;

/**
 * Pokyn řemeslníka v rozhovoru (`instructions/<uuid>`, #433; zakladatel 4. 11. 2026: „trikrat jsi mi rekl, ze mam
 * udelat toto stejne navrhne pravidlo“): jeho zpráva v rozhovoru toho, komu se nabídka pokládá. Jestli zprávy říkají
 * totéž, posoudí model (ADR 0041), kód jejich text nečte: hlídá jen, že jsou to jeho zprávy a že jsou aspoň
 * {@see self::MINIMUM}. Zpráva jiného člena, Báry, cizí firmy ani nabídka mimo rozhovor doložit nejde.
 */
final readonly class InstructionEvidence implements EvidenceKind
{
    public const string NAME = 'instructions';

    public const int MINIMUM = 3;

    public function __construct(private EntryKinds $kinds) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function proves(string $id, SubjectRef $subject): bool
    {
        // Rozhovor patří uživateli, kterému se nabídka pokládá; subjekt, který uživatel není, v rozhovorech nic nemá.
        return UserContext::run($subject->id, fn (): bool => ConversationEntry::query()
            ->whereKey($id)->where('user_id', $subject->id)->whereIn('kind', $this->kinds->writtenBy(EntryAuthor::Tradesman))->exists());
    }

    public function minimum(): int
    {
        return self::MINIMUM;
    }

    public function spentByRefusal(): bool
    {
        return true;
    }
}
