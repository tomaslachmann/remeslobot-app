<?php

namespace App\Domain\Conversation\Kinds\FileUser;

use App\Domain\Conversation\Kinds\Erased\ConversationErasureStep;
use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování souboru, který řemeslník poslal do rozhovoru ({@see FileUserKind}). Dokud se nerozhodne,
 * jak dlouho rozhovor drží soubory, běžné mazání je nechá. Soubory rozhovoru patří firmě a na člověka z nich nevede
 * vazba; výmaz člověka je proto nehledá podle subjektu, ale smaže soubory záznamů z tahů, ve kterých Bára s vymazaným
 * pracovala ({@see ConversationErasureStep}, #1569; zakladatel 24. 12. 2026: „Ano, smazat“). Účtenka k nákladu má vlastní
 * třídu `receipt`, kterou nese vazba nákladu, a zůstává.
 *
 * Soubor se uloží dřív než záznam, takže když zápis záznamu selže (`entry_id_taken` s jiným obsahem, výjimka, člen
 * mezitím odebraný), zůstane soubor bez záznamu ({@see ConversationFiles}) a výmaz ho nenajde.
 */
final class ConversationFileRetention implements RetentionClass
{
    public const string NAME = 'conversation_file';

    public function name(): string
    {
        return self::NAME;
    }

    public function mayDelete(string $fileId): bool
    {
        return false;
    }
}
