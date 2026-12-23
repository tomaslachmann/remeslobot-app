<?php

namespace Tests\Support\Assistant;

use App\Domain\Assistant\Script\Script;
use App\Domain\Assistant\Script\ScriptContent;
use Carbon\CarbonImmutable;

/**
 * Tah bere „teď“ z hodin databáze, které `travelTo` neposune; volné časy scénáře na něm závisí. Schválení karty jde
 * z hodin aplikace, proto ho tohle nepřibíjí a `travelTo` ho posune.
 */
final class ScriptClock
{
    public static function pin(CarbonImmutable $at): void
    {
        app()->extend(Script::class, fn (Script $script) => new readonly class($script, $at) implements Script
        {
            public function __construct(private Script $script, private CarbonImmutable $at) {}

            public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
            {
                return $this->script->for($companyId, $personId, $channel, $this->at);
            }

            public function forClaims(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
            {
                return $this->script->forClaims($companyId, $personId, $channel, $this->at);
            }

            public function forApproval(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
            {
                return $this->script->forApproval($companyId, $personId, $channel, $now);
            }
        });
    }

    /**
     * Scénář tahu bez volných časů: jejich výpočet se ptá map a tras, takže by testu, který počítá dotazy nástroje,
     * přidal vlastní a polohy by nechal v mezipaměti.
     */
    public static function withoutSlots(): void
    {
        app()->extend(Script::class, fn (Script $script) => new readonly class($script) implements Script
        {
            public function __construct(private Script $script) {}

            public function for(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
            {
                return $this->script->forClaims($companyId, $personId, $channel, $now);
            }

            public function forClaims(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
            {
                return $this->script->forClaims($companyId, $personId, $channel, $now);
            }

            public function forApproval(string $companyId, ?string $personId, string $channel, CarbonImmutable $now): ScriptContent
            {
                return $this->script->forApproval($companyId, $personId, $channel, $now);
            }
        });
    }
}
