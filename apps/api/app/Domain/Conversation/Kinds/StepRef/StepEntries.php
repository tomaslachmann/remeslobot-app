<?php

namespace App\Domain\Conversation\Kinds\StepRef;

use App\Domain\Actions\Actor;
use App\Domain\Company\Principal\Principal;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\EntryIds;
use App\Support\Tenancy\CompanyContext;

/**
 * Místo kroku parťáka v rozhovoru řemeslníka, za kterého Bára jednala (CONTEXT: Krok): záznam `step_ref`,
 * díky kterému krok uvidí v přihrádkách Dny i Co udělala Bára ({@see Conversation::ownSteps()}). Zapisuje
 * systém bez modelu. ID záznamu je odvozené z kroku, takže opakované zpracování druhý záznam nezaloží.
 */
final readonly class StepEntries
{
    public function __construct(private Conversation $conversation) {}

    /**
     * Krok `$stepId` firmy `$companyId` dostane místo v rozhovoru člena `$userId`, za kterého Bára jednala,
     * případně v tahu `$turnId`. Když za žádného člena nejednala (zpráva, kterou poslala sama, tah pro
     * zákazníka), jedná za zastupovaného člena, stejně jako tah pro zákazníka ({@see Principal::memberId()}).
     * Firma bez aktivního vlastníka krok v rozhovoru nemá.
     */
    public function place(string $companyId, ?string $userId, string $stepId, ?string $turnId = null): void
    {
        $userId = CompanyContext::run($companyId, fn () => Principal::memberId($companyId, $userId));

        if ($userId !== null) {
            $this->conversation->appendFromEvent(
                Actor::system($companyId),
                new AppendEntry(EntryIds::derived("step_ref:{$stepId}"), $userId, StepRefKind::NAME, [], stepId: $stepId, turnId: $turnId),
                ['step_id' => $stepId],
            );
        }
    }
}
