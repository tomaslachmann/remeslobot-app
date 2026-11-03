<?php

namespace App\Domain\Actions\Risk\CustomerNever;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Risk\RiskClass;
use App\Domain\Actions\Risk\RiskDecision;
use Closure;

/**
 * Zákazník přes odkaz ani přes injekci v textu (parťák, který nejedná za uživatele) nezmění
 * pravidla, ceník ani data jiného člověka: `Actions::run` to odmítne. Ostatním aktérům třída nic
 * nepřidává, rozhodne třída typu pro parťáka.
 */
final readonly class CustomerNeverRisk implements RiskClass
{
    public function name(): string
    {
        return 'customer_never';
    }

    public function markers(): array
    {
        return [CustomerNever::class];
    }

    public function decide(Actor $actor, Closure $granted): RiskDecision
    {
        return $actor->actsForCustomer() ? RiskDecision::forbiddenForCustomer($this->name()) : RiskDecision::execute($this->name());
    }
}
