<?php

namespace App\Domain\Proposals\Subjects\Conversation;

use App\Domain\Company\Membership;
use App\Domain\Events\CueSubject;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Návrh v rozhovoru řemeslníka s parťákem (CONTEXT: Rozhovor; #219): otázka z tahu v režimu
 * `tradesman` a jeho předání. ID subjektu je uživatel, jemuž rozhovor patří; musí být aktivním
 * členem firmy. Rozhovor zákazníka nemá.
 */
final readonly class ConversationSubject implements ProposalSubject
{
    public const string NAME = 'conversation';

    public function name(): string
    {
        return self::NAME;
    }

    public function assertExists(string $id): void
    {
        if (Membership::activeFor($id) === null) {
            throw (new ModelNotFoundException)->setModel(User::class, [$id]);
        }
    }

    public function customerId(string $id): ?string
    {
        return null;
    }

    /** Rozhovor řemeslníka se zákazníkem místnost nesdílí. */
    public function roomIds(array $ids): array
    {
        return [];
    }

    /** Rozhovor je soukromý: návrh v něm vidí a zodpoví jen jeho vlastník. */
    public function ownedBySubjectUser(): bool
    {
        return true;
    }

    /** Rozhovor řemeslníka subjekt podnětu není (podnět je člověk, zakázka nebo firma, ADR 0044). */
    public function cueSubject(string $id): ?CueSubject
    {
        return null;
    }

    public function mergedIds(string $id): array
    {
        return [$id];
    }
}
