<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Decisions\Execute\ExecuteDecision;
use App\Domain\Assistant\Decisions\ExecuteAndNotify\ExecuteAndNotifyDecision;
use App\Domain\Assistant\Decisions\GateDecision;
use App\Domain\Assistant\Decisions\Propose\ProposeDecision;
use App\Domain\Assistant\Decisions\Reject\RejectDecision;
use App\Domain\Assistant\Gate\Charset\CharsetStep;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Gate\ModeAllowlist\ModeAllowlistStep;
use App\Domain\Assistant\Gate\RiskClass\RiskClassStep;
use App\Domain\Assistant\Gate\SilentCustomer\SilentCustomerStep;
use App\Domain\Assistant\Gate\Source\SourceStep;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use Illuminate\Contracts\Foundation\Application;

/**
 * Moduly brány nástrojů: kroky tabulky v pořadí, ve kterém se brána ptá ({@see GateStep}, pořadí drží
 * `GateStepOrderTest`) a rozhodnutí, která z nich vzejdou ({@see GateDecision}). Registrují se pod tagy
 * {@see AssistantServiceProvider::GATE_STEPS} a {@see AssistantServiceProvider::DECISIONS}; nový krok nebo rozhodnutí
 * je nový modul a řádek tady.
 */
final class GateModules
{
    public static function tag(Application $app): void
    {
        $app->tag([ModeAllowlistStep::class, SourceStep::class, ToolInputStep::class, CharsetStep::class, CustomerScopeStep::class, RiskClassStep::class, ClaimsStep::class, SilentCustomerStep::class], AssistantServiceProvider::GATE_STEPS);
        $app->tag([ExecuteDecision::class, ExecuteAndNotifyDecision::class, ProposeDecision::class, RejectDecision::class], AssistantServiceProvider::DECISIONS);
    }
}
