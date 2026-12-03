<?php

namespace App\Domain\Assistant\Handoff\DoneWrites\SaveJobAddress;

use App\Domain\Actions\Result;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Handoff\DoneWrites\WriteSummary;
use App\Domain\Assistant\Tools\SaveJobAddress\SaveJobAddressTool;

/** Uložená adresa zakázky (`save_job_address`) na kartě předání; výsledek říká jen, jestli je adresa ověřená. */
final readonly class SaveJobAddressSummary implements WriteSummary
{
    public function name(): string
    {
        return SaveJobAddressTool::NAME;
    }

    public function sentence(Result $result, AssistantTurn $turn): ?string
    {
        if (! isset($result->data['job_id'])) {
            return null;
        }

        return 'Adresa zakázky je uložená'.(($result->data['verified'] ?? false) === true ? '' : ' (zatím neověřená)').'.';
    }
}
