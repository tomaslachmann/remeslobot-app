<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\SaveCustomerContact;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\SaveCustomerContact\SaveCustomerContactTool;

/** Uložený kontakt zákazníka (`save_customer_contact`) na kartě předání. Výsledek příkazu nese jen příznak změny, ne jméno ani kontakt, takže věta je obecná. */
final readonly class SaveCustomerContactSummary implements WriteSummary
{
    public function name(): string
    {
        return SaveCustomerContactTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        return ($result->data['changed'] ?? false) === true ? 'Kontakt zákazníka je uložený (zatím neověřený).' : null;
    }
}
