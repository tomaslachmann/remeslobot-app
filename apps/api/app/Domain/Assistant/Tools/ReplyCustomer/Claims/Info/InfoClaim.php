<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;

/**
 * Tvrzení `info` (návrh §2.2): odpověď se opírá o téma scénáře. Je to opora pro kontrolu, ne věta
 * z kódu: Bára to řekne vlastními slovy (rozhodnutí manažera k #623), proto nemá frázi.
 */
final readonly class InfoClaim implements ClaimKind
{
    public const string NAME = 'info';

    public function name(): string
    {
        return self::NAME;
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            'topic_id' => ['type' => 'string', 'description' => 'id tématu ze scénáře (topics), o které se odpověď opírá. V textu to řekni vlastními slovy.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $topicId = $claim['topic_id'] ?? null;

        return is_string($topicId) ? $script->topic($topicId)?->data() : null;
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }
}
