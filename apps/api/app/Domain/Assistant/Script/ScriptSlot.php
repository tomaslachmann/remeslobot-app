<?php

namespace App\Domain\Assistant\Script;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;
use Carbon\CarbonImmutable;

/**
 * Volný čas zaměření. `id` je stabilní, dokud firma, člen a čas zůstávají stejné, a čas nese v sobě:
 * nabídku, kterou Bára už dala, jde podle něj ověřit, i když mezitím vypadla z prvních časů.
 */
final readonly class ScriptSlot
{
    public string $id;

    public function __construct(string $companyId, string $workerUserId, public TimeRange $during, private Timezone $timezone)
    {
        $times = $during->start->getTimestamp().':'.$during->end->getTimestamp();
        $this->id = 'survey:'.$times.':'.hash('sha256', $companyId.'|'.$workerUserId.'|'.$during->start->getTimestamp().'|'.$during->end->getTimestamp());
    }

    /** Čas z `id` téže firmy a téhož člena; `null` = `id` jim nepatří nebo není naše. */
    public static function fromId(string $id, string $companyId, string $workerUserId, Timezone $timezone): ?self
    {
        if (preg_match('/\Asurvey:(\d{1,12}):(\d{1,12}):[0-9a-f]{64}\z/', $id, $parts) !== 1 || (int) $parts[1] >= (int) $parts[2]) {
            return null;
        }
        $slot = new self($companyId, $workerUserId, new TimeRange(CarbonImmutable::createFromTimestampUTC((int) $parts[1]), CarbonImmutable::createFromTimestampUTC((int) $parts[2])), $timezone);

        return hash_equals($slot->id, $id) ? $slot : null;
    }

    /** @return array{id: string, starts_at: string, ends_at: string} */
    public function data(): array
    {
        return ['id' => $this->id, ...IsoTimeRange::toFieldsIn($this->during, $this->timezone)];
    }
}
