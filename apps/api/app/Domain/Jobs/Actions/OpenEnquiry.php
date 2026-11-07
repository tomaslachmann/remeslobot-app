<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\PersonCustomer;

/**
 * Poptávka zákazníka z rozhovoru, když žádost nepatří k otevřené zakázce zákazníka: založí ji
 * nástroj podržení termínu (rozhodnutí manažera G5 k #345) nebo nástroj nové poptávky i bez
 * termínu (#445, zakladatel: „Ano, z každé nové žádosti“). Je to totéž založení jako
 * {@see CreateJob}, vždy jako poptávka (`JobStatusPolicy::allowsInitial`): bez místa realizace,
 * stavu i důvodu. Zákazník je zákazník tahu, nikdy argument modelu; pod stropem brány ho `Actions::run`
 * ověří proti rozsahu (`ConcernsCustomer`).
 *
 * Třída rizika je volná (zápis bez dopadu ven: poptávka zákazníkovi nic neslibuje, přijetí
 * i odmítnutí rozhoduje řemeslník). `CreateJob` v rozhovoru se zákazníkem zůstává na povolení:
 * tuhle akci zakládají jen nástroje podržení a nové poptávky, což drží architektonický test.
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
