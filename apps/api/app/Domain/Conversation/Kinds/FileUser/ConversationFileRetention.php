<?php

namespace App\Domain\Conversation\Kinds\FileUser;

use App\Domain\Files\Retention\RetentionClass;

/**
 * Uchování souboru, který řemeslník poslal do rozhovoru ({@see FileUserKind}). Dokud se nerozhodne,
 * jak dlouho rozhovor drží soubory, nesmaže se nic.
 *
 * TODO(#296): lhůtu a výmaz souborů z rozhovoru rozhodne výmaz komunikace. Účtenka k nákladu má
 * vlastní třídu `receipt`, kterou nese vazba nákladu.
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
