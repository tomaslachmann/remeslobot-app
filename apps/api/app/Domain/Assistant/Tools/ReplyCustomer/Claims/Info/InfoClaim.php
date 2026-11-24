<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\Info;

use App\Domain\Actions\Risk\Free\Free;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\DatedTopic\DatedTopicClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;

/**
 * Tvrzení `info` (návrh §2.2): odpověď se opírá o téma scénáře. Je to opora pro kontrolu, ne věta
 * z kódu: Bára to řekne vlastními slovy (rozhodnutí manažera k #623), proto nemá frázi.
 *
 * Téma s datem (den návratu) oporou není: že ho zákazník bere jako termín, je rozhodnutí manažera
 * k #623. Důvod je volba zakladatele 7. 11. 2026 „Bez ceny a termínu sama (Recommended)“. Den řekne
 * Bára tvrzením `dated_topic` ({@see DatedTopicClaim}, #628).
 */
final readonly class InfoClaim implements Free, SingleIdClaim
{
    public const string NAME = 'info';

    public function name(): string
    {
        return self::NAME;
    }

    public function idKey(): string
    {
        return 'topic_id';
    }

    public function schema(): array
    {
        return StrictSchema::object([
            'kind' => ['type' => 'string', 'enum' => [self::NAME]],
            $this->idKey() => ['type' => 'string', 'description' => 'id tématu ze scénáře (topics), o které se odpověď opírá. V textu to řekni vlastními slovy.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $topicId = $claim['topic_id'] ?? null;
        $topic = is_string($topicId) ? $script->topic($topicId) : null;

        return $topic === null || $topic->hasDate() ? null : $topic->data();
    }

    /** Odpověď, která nic nového neslibuje, odejde sama (zakladatel 7. 11. 2026: „Bez ceny a termínu sama (Recommended)“). */
    public function riskType(): string
    {
        return self::class;
    }

    /** Téma mimo scénář nebo s datem Bára dostane jako chybu a odpoví bez něj dalším pokusem (#623). */
    public function endsTurnWithoutSupport(): bool
    {
        return false;
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        return null;
    }
}
