<?php

namespace Tests\Support\Akce;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Company\Company;

/**
 * Testovací akce: přečte pásmo firmy a uloží jinou změnu (jméno).
 */
final readonly class PrectiPasmoAPrejmenuj implements Action
{
    public function __construct(
        public string $name,
    ) {}

    public function handle(ActionContext $context): array
    {
        $company = Company::query()->findOrFail($context->companyId());
        $timezone = $company->timezone->name;
        $company->update(['name' => $this->name]);

        return ['timezone' => $timezone];
    }
}
