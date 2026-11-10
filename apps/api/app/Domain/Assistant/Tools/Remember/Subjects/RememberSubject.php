<?php

namespace App\Domain\Assistant\Tools\Remember\Subjects;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\AssistantServiceProvider;
use App\Domain\Assistant\Tools\Remember\RememberTool;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Memories\MemorySubject;
use App\Support\Registry\Named;

/**
 * Ke komu nebo k čemu paměť z nástroje `remember` patří ({@see RememberTool}, #872): modul pod
 * {@see AssistantServiceProvider::REMEMBER_SUBJECTS}, jméno je hodnota {@see MemorySubject}.
 * Který subjekt to je, říká Bára polem `subject`; modul jen dohledá jeho ID. Nástroj se podle
 * subjektu nevětví.
 */
interface RememberSubject extends Named
{
    /**
     * ID subjektu ve firmě tahu (`null` = subjekt žádné ID nemá), nebo výsledek pro Báru, když ho
     * z volání jistě určit nejde: pak se nic neuloží. Volá se ve firmě z `CompanyContext::run()`.
     */
    public function resolve(ToolCall $call, ToolRun $run): string|ToolOutcome|null;
}
