<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\PersonCustomer;

/**
 * Poptávka zákazníka z rozhovoru, kterou založí nástroj podržení termínu, když žádost nepatří
 * k otevřené zakázce zákazníka (rozhodnutí manažera G5 k #345). Je to totéž založení jako
 * {@see CreateJob}, vždy jako poptávka (`JobStatusPolicy::allowsInitial`): bez místa realizace,
 * stavu i důvodu. Zákazník je zákazník tahu, nikdy argument modelu; pod stropem brány ho `Actions::run`
 * ověří proti rozsahu (`ConcernsCustomer`).
 *
 * Třída rizika je volná (zápis bez dopadu ven: poptávka zákazníkovi nic neslibuje, přijetí
 * i odmítnutí rozhoduje řemeslník). `CreateJob` v rozhovoru se zákazníkem zůstává na povolení
 * (G5: „Pustit se má jen založení poptávky spojené s podržením“): tuhle akci zakládá jen nástroj
 * podržení, což drží architektonický test.
 */
final readonly class OpenEnquiry implements Action, ConcernsCustomer, Free
{
    public function __construct(
        public string $customerPersonId,
        public string $title,
        public string $sourceChannel,
    ) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->customerPersonId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        return (new CreateJob($this->customerPersonId, $this->title, sourceChannel: $this->sourceChannel))->handle($context);
    }
}
