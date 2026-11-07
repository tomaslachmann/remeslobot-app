<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info;

use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKind;

/**
 * Tvrzení `info` (návrh §2.2): odpověď se opírá o téma scénáře. Je to opora pro kontrolu, ne věta
 * z kódu: Bára to řekne vlastními slovy (rozhodnutí manažera k #623), proto nemá frázi.
 *
 * Téma s datem (den návratu) oporou není: zákazník ho bere jako termín a sama odejde jen odpověď
 * bez ceny a termínu (zakladatel 7. 11. 2026: „Bez ceny a termínu sama (Recommended)“).
 * TODO(#628): den návratu patří k tvrzením o termínu.
 */
final readonly class InfoClaim implements ClaimKind
{
    public const string NAME = 'info';

    private const string DATE = 'date';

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
        $topic = is_string($topicId) ? $script->topic($topicId) : null;

        return $topic === null || array_key_exists(self::DATE, $topic->content) ? null : $topic->data();
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }
}
