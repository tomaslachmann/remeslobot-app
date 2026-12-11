<?php

namespace App\Domain\Assistant\Tools\RecordPerson\Operations;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Support\Registry\Named;

/**
 * Operace nástroje `record_person` nad člověkem (nástroj na entitu): jméno je hodnota argumentu `operation`.
 * Každá operace volá jednu doménovou akci lidí na volání a vrací výsledek pro model.
 */
interface PersonOperation extends Named
{
    /** Věta pro model do popisu nástroje: co operace dělá a jaká pole chce. */
    public function description(): string;

    public function run(ToolCall $call, ToolRun $run): ToolOutcome;
}
