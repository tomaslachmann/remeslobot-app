<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims\DatedTopic;

use App\Domain\Actions\Risk\ConfirmUntilGranted\ConfirmUntilGranted;
use App\Domain\Ai\Schemas\StrictSchema;
use App\Domain\Assistant\Script\ScriptContent;
use App\Domain\Assistant\Script\ScriptEntry;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\SingleIdClaim;
use App\Support\Time\LocalDate;
use App\Support\Time\SpokenTime;

/**
 * Tvrzení `dated_topic` (#628, z review #640): téma scénáře, které říká den, dnes den návratu
 * řemeslníka. Den do věty doplní kód tak, jak by ho řekl člověk („v pátek 13. listopadu“). Zákazník ho
 * bere jako termín, proto platí totéž co u volného času (`slot`): zakladatel 7. 11. 2026:
 * „Bez ceny a termínu sama (Recommended)“. Téma bez dne je věc tvrzení `info`.
 */
final readonly class DatedTopicClaim implements ConfirmUntilGranted, SingleIdClaim
{
    public const string NAME = 'dated_topic';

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
            $this->idKey() => ['type' => 'string', 'description' => 'id tématu ze scénáře (topics), které říká den, třeba kdy je řemeslník zpátky. Místo dne dej do textu {claim:n}: doplní se sám i s předložkou, třeba „v pátek 13. listopadu“.'],
        ]);
    }

    public function support(array $claim, ScriptContent $script): ?array
    {
        $topic = $this->topic($claim, $script);

        return $topic === null || self::date($topic) === null ? null : $topic->data();
    }

    public function phrase(array $claim, ScriptContent $script): ?string
    {
        $topic = $this->topic($claim, $script);
        $date = $topic === null ? null : self::date($topic);

        return $date === null ? null : SpokenTime::onDay($date);
    }

    public function riskType(): string
    {
        return self::class;
    }

    public function endsTurnWithoutSupport(): bool
    {
        return true;
    }

    /** @param  array<string, mixed>  $claim */
    private function topic(array $claim, ScriptContent $script): ?ScriptEntry
    {
        $id = $claim['topic_id'] ?? null;

        return is_string($id) ? $script->topic($id) : null;
    }

    private static function date(ScriptEntry $topic): ?LocalDate
    {
        $date = $topic->content[ScriptEntry::DATE] ?? null;

        return is_string($date) ? LocalDate::fromString($date) : null;
    }
}
