<?php

namespace Tests\Support\Proposals;

use App\Domain\Proposals\Commands\DeferredCommands;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Rooms\InitiatedBy;

/** Tah návrhu v testu: každému tahu dovolí zadaný původ (návrhy v testu nemají skutečný tah). */
final readonly class FixedTurnOrigins implements TurnOrigins
{
    public function __construct(private ?InitiatedBy $origin) {}

    /**
     * Registr odložených příkazů se zapomene: start aplikace ho mohl sestavit s původní
     * implementací (kontrola katalogu nástrojů sestaví nástroje i s jejich závislostmi).
     */
    public static function allow(?InitiatedBy $origin): void
    {
        app()->instance(TurnOrigins::class, new self($origin));
        app()->forgetInstance(DeferredCommands::class);
    }

    public function allowed(string $turnId): ?InitiatedBy
    {
        return $this->origin;
    }
}
