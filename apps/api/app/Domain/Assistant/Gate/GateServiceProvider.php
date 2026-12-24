<?php

namespace App\Domain\Assistant\Gate;

use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Gate\Charset\CharsetStep;
use App\Domain\Assistant\Gate\Claims\ClaimsStep;
use App\Domain\Assistant\Gate\CustomerScope\CustomerScopeStep;
use App\Domain\Assistant\Gate\ModeAllowlist\ModeAllowlistStep;
use App\Domain\Assistant\Gate\RepliesOnCard\RepliesOnCardStep;
use App\Domain\Assistant\Gate\RepliesOnCard\ReplyShownFirstQuestion;
use App\Domain\Assistant\Gate\RiskClass\RiskClassStep;
use App\Domain\Assistant\Gate\SilentCustomer\SilentCustomerStep;
use App\Domain\Assistant\Gate\SilentCustomer\SilentModeQuestion;
use App\Domain\Assistant\Gate\Source\SourceStep;
use App\Domain\Assistant\Gate\Table\GateTable;
use App\Domain\Assistant\Gate\ToolInput\ToolInputStep;
use App\Domain\Rooms\RoomsServiceProvider;
use Illuminate\Support\ServiceProvider;

/**
 * Brána nástrojů: kroky v pořadí, ve kterém se ptá, a otázky odchozích zpráv, které zastavenou odpověď vrátí na kartu stejně
 * jako jejich krok brány. Vyčleněné z {@see AssistantServiceProvider}, který je na stropu délky (#1446).
 */
final class GateServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->tag([
            ModeAllowlistStep::class, SourceStep::class, ToolInputStep::class, CharsetStep::class, CustomerScopeStep::class, RiskClassStep::class, ClaimsStep::class, SilentCustomerStep::class, RepliesOnCardStep::class,
        ], AssistantServiceProvider::GATE_STEPS);
        $this->app->tag([SilentModeQuestion::class, ReplyShownFirstQuestion::class], RoomsServiceProvider::QUESTIONS);

        GateSteps::bind($this->app, AssistantServiceProvider::GATE_STEPS);
        $this->app->bind(ToolGate::class, GateTable::class);
    }
}
