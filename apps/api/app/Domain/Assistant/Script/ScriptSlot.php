<?php

namespace App\Domain\Assistant\Script;

use App\Domain\Appointments\Travel\ReachableTimes;
use App\Domain\Appointments\Travel\WindowLegs;
use App\Support\Time\IsoTimeRange;
use App\Support\Time\SignedTimeRangeId;
use App\Support\Time\TimeRange;
use App\Support\Time\Timezone;

/**
 * Volný čas zaměření. `id` je stabilní, dokud firma, člen a čas zůstávají stejné, a čas nese v sobě:
 * nabídku, kterou Bára už dala, jde podle něj ověřit, i když mezitím vypadla z prvních časů. Nese i otisk cesty
 * řemeslníka, se kterou se čas počítal (#143): když zákazník řekne adresu až po nabídce nebo se změní sousední termín,
 * otisk nesedí ({@see ReachableTimes::stillReachable()}). `id` bez otisku je čas jen podle kalendáře.
 */
final readonly class ScriptSlot
{
    private const string PREFIX = 'survey';

    /** Začátek značky `id` s otiskem cesty. */
    private const string TRAVEL = 'travel-';

    public string $id;

    /** @param  string|null  $basis  z čeho je spočítaná cesta ({@see WindowLegs::basis()}); `null` = čas je jen podle kalendáře */
    public function __construct(string $companyId, string $workerUserId, public TimeRange $during, private Timezone $timezone, public ?string $basis = null)
    {
        $this->id = SignedTimeRangeId::of(self::PREFIX, $companyId, $workerUserId, $during, label: $basis === null ? null : self::TRAVEL.$basis);
    }

    /** Čas z `id` téže firmy a téhož člena; `null` = `id` jim nepatří nebo není naše. */
    public static function fromId(string $id, string $companyId, string $workerUserId, Timezone $timezone): ?self
    {
        $read = SignedTimeRangeId::read($id, self::PREFIX, $companyId, $workerUserId)
            ?? SignedTimeRangeId::read($id, self::PREFIX, $companyId, $workerUserId, withLabel: true);
        if ($read === null) {
            return null;
        }
        [$during, , $label] = $read;
        if ($label !== null && ! str_starts_with($label, self::TRAVEL)) {
            return null;
        }

        return new self($companyId, $workerUserId, $during, $timezone, $label === null ? null : substr($label, strlen(self::TRAVEL)));
    }

    /** @return array{id: string, starts_at: string, ends_at: string} */
    public function data(): array
    {
        return ['id' => $this->id, ...IsoTimeRange::toFieldsIn($this->during, $this->timezone)];
    }
}
