<?php

namespace App\Domain\Proposals\Actions;

use App\Domain\Actions\Result;
use RuntimeException;

/**
 * Čtení výsledku {@see RaiseProposal}: jediné místo, které ví, kde ve výsledku je ID návrhu.
 */
final class RaisedProposal
{
    /** ID návrhu, když vznikl (i přehraný pod stejným klíčem); jinak `null`. */
    public static function id(Result $result): ?string
    {
        $proposalId = $result->data['proposal_id'] ?? null;

        return $result->ok() && is_string($proposalId) ? $proposalId : null;
    }

    /**
     * ID návrhu, bez kterého volající nemůže pokračovat: když návrh nevznikl, výjimka
     * „`$what` nešlo založit: důvod“ (tah spadne a obnoví se).
     */
    public static function require(Result $result, string $what): string
    {
        return self::id($result) ?? throw new RuntimeException("{$what} nešlo založit: {$result->reason}.");
    }
}
