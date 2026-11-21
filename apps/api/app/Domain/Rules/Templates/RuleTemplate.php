<?php

namespace App\Domain\Rules\Templates;

/**
 * Řádek šablony dohod oboru (`rule_templates`, #262): druh dohody, rozsah, parametry druhu a kanonická věta, jak je
 * seznámení ukáže k potvrzení. Rozsah šablony nenese ID: platí pro celou firmu.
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
        public string $scopeType,
        public array $params,
        public string $sentence,
    ) {}
}
