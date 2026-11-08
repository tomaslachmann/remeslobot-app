<?php

namespace App\Domain\Rooms\Outbound\Questions\Notes\PossiblySent;

use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Rooms\Outbound\Questions\Notes\ClosingNote;

/** „Poslat znovu?“ zmizelo a řemeslník musí vědět, že zpráva možná odešla (rozhodnutí zakladatele 8. 11. 2026, #692). */
final readonly class PossiblySentNote implements ClosingNote
{
    public function group(): string
    {
        return 'unknown';
    }

    public function sentence(AssistantPersona $persona, int $count): string
    {
        return ($count > 1 ? 'Přiřazení se vrátilo, tak ty zprávy znovu posílat nebudu. Možná odešly, jistě to nevím. ' : 'Přiřazení se vrátilo, tak tu zprávu znovu posílat nebudu. Možná odešla, jistě to nevím. ')
            .$persona->tradesmanAddress->pick('Když budeš chtít, napiš to po svém.', 'Když budete chtít, napište to po svém.');
    }
}
