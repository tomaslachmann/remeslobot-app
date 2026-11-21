<?php

namespace App\Domain\Rules\Templates;

/**
 * Řádek šablony dohod oboru (`rule_templates`, #262): druh dohody, parametry druhu a kanonická věta, jak je seznámení
 * ukáže k potvrzení. Platí pro celou firmu.
 */
final readonly class RuleTemplate
{
    /**
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public string $id,
        public string $trade,
        public string $kind,
        public array $params,
        public string $sentence,
    ) {}
}
