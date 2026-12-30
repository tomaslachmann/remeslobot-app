<?php

namespace App\Domain\Assistant\Tools\ReplyCustomer\Claims;

use App\Domain\Assistant\ClaimChecks\MessageRecords;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use Illuminate\Support\Str;

/**
 * Kterých záznamů se týkala dřívější zpráva Báry, podle tvrzení uložených u ní (`room_messages.claims`, #137): kontrola
 * pak zakázku nehádá z textu. Nese jen druh, id a zakázku. Čas ani stav záznamu tu schválně nejsou: jsou dnešní, a co
 * zákazník tehdy slyšel, říká jen text zprávy (čekající termín dostane nový čas pod stejným id).
 *
 * Druhy, které zakázku záznamu neznají, a zprávy bez tvrzení (šablony, starší řádky) nic nenesou.
 */
final readonly class EarlierClaims implements MessageRecords
{
    public function __construct(private ClaimKinds $kinds) {}

    public function of(array $messages): array
    {
        $records = [];
        foreach ($messages as $message) {
            foreach ($message->claims ?? [] as $claim) {
                $kind = is_string($claim['kind'] ?? null) ? $this->kinds->find($claim['kind']) : null;
                $id = $kind instanceof RecordOnJob ? $claim[$kind->idKey()] ?? null : null;
                if (is_string($id) && Str::isUuid($id)) {
                    $records[$message->id][] = ['kind' => $kind->name(), 'id' => $id];
                }
            }
        }
        $jobs = $this->jobs(array_merge(...array_values($records)), array_values(array_unique(array_map(fn (RoomMessage $message): string => $message->room_id, $messages))));

        return array_map(fn (array $claims): array => ['claims' => array_map(fn (array $claim): array => [...$claim, ...$jobs[$claim['kind']][$claim['id']] ?? []], $claims)], $records);
    }

    /**
     * Názvy zakázek naráz pro celou historii: jeden dotaz za druh a jeden za zakázky, ať jejich počet neroste s délkou
     * rozhovoru. Zakázku, která mezitím přešla na jiného zákazníka, už nejmenuje.
     *
     * @param  list<array{kind: string, id: string}>  $records
     * @param  list<string>  $roomIds
     * @return array<string, array<string, array{job: string}>> podle druhu a id záznamu
     */
    private function jobs(array $records, array $roomIds): array
    {
        $jobIds = [];
        foreach (array_unique(array_column($records, 'kind')) as $name) {
            $kind = $this->kinds->get($name);
            $ids = array_column(array_filter($records, fn (array $record): bool => $record['kind'] === $name), 'id');
            $jobIds[$name] = $kind instanceof RecordOnJob ? $kind->jobIds(array_values(array_unique($ids))) : [];
        }
        $all = array_unique(array_merge(...array_map(array_values(...), array_values($jobIds))));
        $titles = $all === [] ? [] : Job::query()->whereKey($all)->whereIn('customer_person_id', Room::query()->select('person_id')->whereIn('id', $roomIds))->get(['id', 'title'])->mapWithKeys(fn (Job $job): array => [$job->id => $job->title])->all();

        return array_map(fn (array $ofKind): array => array_map(fn (string $title): array => ['job' => $title], array_filter(array_map(fn (string $jobId): ?string => $titles[$jobId] ?? null, $ofKind), is_string(...))), $jobIds);
    }
}
