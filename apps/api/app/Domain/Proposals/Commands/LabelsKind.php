<?php

namespace App\Domain\Proposals\Commands;

/**
 * Příkaz, který umí česky pojmenovat svůj druh pro řemeslníka (#228): věta v paměti „Nenavrhovat …“ se
 * zobrazuje v Šuplíku, takže v ní nesmí být technické jméno příkazu. Příkaz bez popisu paměť o zahozených
 * návrzích nezaloží.
 */
interface LabelsKind extends DeferredCommand
{
    /** Druh návrhu ve 4. pádě bez členu („odpověď zákazníkovi“), jak se vloží za „Nenavrhovat“. */
    public function kindLabel(): string;
}
