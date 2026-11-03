<?php

namespace App\Domain\Assistant\Modes\Origins;

use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Support\Str;

/**
 * Původ návrhu podle režimu tahu, který ho založil ({@see TurnMode::proposalOrigin()}). Čte
 * `assistant_turns` hlavním spojením pod RLS firmy, ve které běží provedení návrhu.
 */
final readonly class ModeTurnOrigins implements TurnOrigins
{
    public function __construct(private TurnModes $modes) {}

    public function allowed(string $turnId): ?InitiatedBy
    {
        $mode = Str::isUuid($turnId) ? TurnRecord::query()->whereKey($turnId)->value('mode') : null;

        return is_string($mode) ? $this->modes->find($mode)?->proposalOrigin() : null;
    }
}
