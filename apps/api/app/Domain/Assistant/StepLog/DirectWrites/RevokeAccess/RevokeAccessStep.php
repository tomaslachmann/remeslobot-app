<?php

namespace App\Domain\Assistant\StepLog\DirectWrites\RevokeAccess;

use App\Domain\AccessGrants\AccessGrants;
use App\Domain\AccessGrants\Actions\RevokeAccess;
use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\StepLog\DirectWrites\DirectWriteStep;
use App\Domain\Assistant\Tools\RevokeAccess\RevokeAccessTool;
use App\Domain\Steps\StepChange;

/**
 * Vypnutí přístupu na pokyn řemeslníka (`revoke_access`, #1634, story #82 UC-4) jako krok v deníku: `access_revoked`
 * a druh přístupu (`access`), když výsledek {@see RevokeAccess} nese stav `revoked`. Krok nese záznam příkazu.
 * TODO(#1636): deník v aplikaci druh přístupu zatím nejmenuje (řádek je bez názvu kroku).
 */
final class RevokeAccessStep implements DirectWriteStep
{
    public function name(): string
    {
        return RevokeAccessTool::NAME;
    }

    public function result(Result $result, AssistantTurn $turn): ?array
    {
        return ($result->data['state'] ?? null) === AccessGrants::REVOKED && is_string($result->data['kind'] ?? null)
            ? ['change' => StepChange::AccessRevoked->value, 'access' => $result->data['kind']]
            : null;
    }
}
