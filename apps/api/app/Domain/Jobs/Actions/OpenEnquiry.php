<?php

namespace App\Domain\Jobs\Actions;

use App\Domain\Actions\Action;
use App\Domain\Actions\ActionContext;
use App\Domain\Actions\Ceiling\ConcernsCustomer;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Risk\Free\Free;
use App\Domain\People\PersonCustomer;
use App\Domain\Rooms\ReturnedAssignment;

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
 *
 * Poptávka z tahu nese tah a jeho místnost: tah, který mezitím předběhlo vrácení přiřazení, ji pod zámkem
 * místnosti nezaloží. Jinak by vznikla až po zpracování vrácení a kontrolu řemeslníka by minula (#738).
 */
final readonly class OpenEnquiry implements Action, ConcernsCustomer, Free
{
    public function __construct(
        public string $customerPersonId,
        public string $title,
        public string $sourceChannel,
        public ?string $turnRoomId = null,
        public ?string $turnId = null,
    ) {}

    public function customerId(): string
    {
        return PersonCustomer::of($this->customerPersonId);
    }

    /** @throws Rejection */
    public function handle(ActionContext $context): array
    {
        if ($this->turnRoomId !== null && $this->turnId !== null) {
            ReturnedAssignment::refuseOvertaken($context, $this->turnRoomId, $this->turnId);
        }

        return (new CreateJob($this->customerPersonId, $this->title, sourceChannel: $this->sourceChannel))->handle($context);
    }
}
