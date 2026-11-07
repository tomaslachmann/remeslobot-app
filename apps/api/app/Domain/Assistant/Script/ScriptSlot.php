<?php

namespace App\Domain\Assistant\Script;

use App\Support\Time\IsoTimeRange;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/** Volný čas zaměření. `id` je stabilní, dokud firma, člen a čas zůstávají stejné. */
final readonly class ScriptSlot
{
    public string $id;

    public function __construct(string $companyId, string $workerUserId, public TimeRange $during, private Timezone $timezone)
    {
        $this->id = 'survey:'.hash('sha256', $companyId.'|'.$workerUserId.'|'.$during->start->getTimestamp().'|'.$during->end->getTimestamp());
    }

    /** @return array{id: string, starts_at: string, ends_at: string} */
    public function data(): array
    {
        return ['id' => $this->id, ...IsoTimeRange::toFieldsIn($this->during, $this->timezone)];
    }
}
