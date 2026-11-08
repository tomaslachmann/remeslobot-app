<?php

namespace App\Domain\Assistant\Modes\Origins;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Assistant\Modes\TurnMode;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;
use Illuminate\Support\Str;

/**
 * Původ návrhu podle režimu tahu, který ho založil ({@see TurnMode::proposalOrigin()}), a režim
 * tahu pro podnět po předání. Čte `assistant_turns` hlavním spojením pod RLS firmy z kontextu
 * (provedení návrhu, konzument podnětů).
 */
final readonly class ModeTurnOrigins implements TurnOrigins
{
    public function __construct(private TurnModes $modes) {}

    public function allowed(string $turnId): ?InitiatedBy
    {
        $mode = $this->mode($turnId);

        return $mode === null ? null : $this->modes->find($mode)?->proposalOrigin();
    }

    public function fromCustomer(string $turnId): bool
    {
        return $this->mode($turnId) === AssistantMode::Customer->value;
    }

    private function mode(string $turnId): ?string
    {
        $mode = Str::isUuid($turnId) ? TurnRecord::query()->whereKey($turnId)->value('mode') : null;

        return is_string($mode) ? $mode : null;
    }
}
