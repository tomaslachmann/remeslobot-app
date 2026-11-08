<?php

namespace App\Domain\Assistant\Script;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\SignedTimeRangeId;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Volný čas zaměření. `id` je stabilní, dokud firma, člen a čas zůstávají stejné, a čas nese v sobě:
 * nabídku, kterou Bára už dala, jde podle něj ověřit, i když mezitím vypadla z prvních časů.
 */
final readonly class ScriptSlot
{
    private const string PREFIX = 'survey';

    public string $id;

    public function __construct(string $companyId, string $workerUserId, public TimeRange $during, private Timezone $timezone)
    {
        $this->id = SignedTimeRangeId::of(self::PREFIX, $companyId, $workerUserId, $during);
    }

    /** Čas z `id` téže firmy a téhož člena; `null` = `id` jim nepatří nebo není naše. */
    public static function fromId(string $id, string $companyId, string $workerUserId, Timezone $timezone): ?self
    {
        $read = SignedTimeRangeId::read($id, self::PREFIX, $companyId, $workerUserId);

        return $read === null ? null : new self($companyId, $workerUserId, $read[0], $timezone);
    }

    /** @return array{id: string, starts_at: string, ends_at: string} */
    public function data(): array
    {
        return ['id' => $this->id, ...IsoTimeRange::toFieldsIn($this->during, $this->timezone)];
    }
}
