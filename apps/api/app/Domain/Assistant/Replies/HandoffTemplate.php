<?php

namespace App\Domain\Assistant\Replies;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\MessageTemplate;

/**
 * Šablona předání (CONTEXT: Šablona zprávy): zákazník se dozví, že odpověď dá řemeslník sám
 * a parťák mu to předal. Tvar slovesa podle rodu persony. Oslovení řemeslníka (jméno, rod)
 * zakladatel zatím nerozhodl; přibude jako parametr šablony bez změny volajících.
 */
final readonly class HandoffTemplate implements MessageTemplate
{
    public const string NAME = 'handoff';

    public function name(): string
    {
        return self::NAME;
    }

    public function render(AssistantPersona $persona): string
    {
        return $persona->gender->pick(
            'Tohle vám řekne řemeslník sám, předala jsem mu to.',
            'Tohle vám řekne řemeslník sám, předal jsem mu to.',
        );
    }
}
