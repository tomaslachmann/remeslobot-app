<?php

namespace App\Domain\Conversation\Kinds\FileUser;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování souboru, který řemeslník poslal do rozhovoru ({@see FileUserKind}). Dokud se nerozhodne,
 * jak dlouho rozhovor drží soubory, nesmaže se nic.
 *
 * TODO(#296): lhůtu a výmaz souborů z rozhovoru rozhodne výmaz komunikace. Účtenka k nákladu má
 * vlastní třídu `receipt`, kterou nese vazba nákladu. Výmaz musí soubory hledat podle této třídy, ne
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
