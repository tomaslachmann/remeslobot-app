<?php

namespace App\Domain\Company\ReducedMode;

use App\Domain\Actions\Rejection;
use App\Domain\Company\Company;
use App\Domain\Company\CompanyServiceProvider;
use App\Support\Registry\NamedRegistry;
use Closure;
use Throwable;

/**
 * Registr důvodů úsporného režimu (pod {@see CompanyServiceProvider::REDUCED_MODE_REASONS}). Důvod
 * přichází ve vstupu akce přepínače, proto neznámý důvod je odmítnutí.
 *
 * @extends NamedRegistry<ReducedModeReason>
 */
final class ReducedModeReasons extends NamedRegistry
{
    /**
     * Jména důvodů, ze kterých se firma vrací sama ({@see ReducedModeReason::fromSpending()}).
     *
     * @return list<string>
     */
    public function fromSpending(): array
    {
        return $this->namesOf(fn (ReducedModeReason $reason) => $reason->fromSpending());
    }

    /**
     * Jména důvodů, které ukončí přijatá platba ({@see ReducedModeReason::fromSubscription()}).
     *
     * @return list<string>
     */
    public function fromSubscription(): array
    {
        return $this->namesOf(fn (ReducedModeReason $reason) => $reason->fromSubscription());
    }

    /**
     * Jména důvodů z předplatného, které firmu v úsporném režimu právě drží, i když se ukazuje jiný.
     *
     * @return list<string>
     */
    public function subscriptionReasonsOf(Company $company): array
    {
        return array_values(array_intersect($this->fromSubscription(), [$company->mode_reason, ...array_keys($company->held_mode_reasons ?? [])]));
    }

    /**
     * @param  Closure(ReducedModeReason): bool  $matches
     * @return list<string>
     */
    private function namesOf(Closure $matches): array
    {
        return array_values(array_map(fn (ReducedModeReason $reason) => $reason->name(), array_filter($this->all(), $matches)));
    }

    protected function kind(): string
    {
        return 'Důvod úsporného režimu';
    }

    protected function type(): string
    {
        return ReducedModeReason::class;
    }

    protected function missing(string $name): Throwable
    {
        return new Rejection('unknown_reduced_mode_reason', "Důvod úsporného režimu {$name} neexistuje.");
    }
}
