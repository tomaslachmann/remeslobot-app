<?php

namespace App\Domain\Conversation\Kinds\FileUser;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování souboru, který řemeslník poslal do rozhovoru ({@see FileUserKind}). Dokud se nerozhodne,
 * jak dlouho rozhovor drží soubory, běžné mazání je nechá. Soubory rozhovoru patří firmě a na člověka z nich nevede
 * vazba, takže je nechá i jeho výmaz.
 *
 * TODO(#1569): smazání s výmazem člověka se dodělá později samostatně (zakladatel 23. 12. 2026: „Zatím nechat a říct
 * to na kartě“). Účtenka k nákladu má
 * vlastní třídu `receipt`, kterou nese vazba nákladu. Kdo je bude mazat, musí soubory hledat podle této třídy, ne
 * podle záznamů rozhovoru: soubor se uloží dřív než záznam, takže když zápis záznamu selže (`entry_id_taken`
 * s jiným obsahem, výjimka, člen mezitím odebraný), zůstane soubor bez záznamu ({@see ConversationFiles}).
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
