<?php

namespace App\Domain\Assistant\ClaimChecks\Facts;

use App\Domain\Assistant\Tools\ReplyCustomer\Claims\ClaimKinds;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\RecordOnJob;
use App\Domain\Jobs\Job;
use App\Domain\Rooms\RoomMessage;

/**
 * Kterých záznamů se týkala dřívější zpráva Báry, podle tvrzení uložených u ní (`room_messages.claims`, #137): kontrola
 * pak zakázku nehádá z textu. Nese jen druh, id a zakázku. Čas ani stav záznamu tu schválně nejsou: jsou dnešní, a co
 * zákazník tehdy slyšel, říká jen text zprávy (čekající termín dostane nový čas pod stejným id).
 *
 * Druhy, které zakázku záznamu neznají, a zprávy bez tvrzení (šablony, starší řádky) nic nenesou.
 */
final readonly class EarlierClaims
{
    public function __construct(private ClaimKinds $kinds) {}

    /**
     * Čte ve firmě volajícího.
     *
     * @return list<array{kind: string, id: string, job?: string}>
     */
    public function of(RoomMessage $message): array
    {
        $records = [];
        foreach ($message->claims ?? [] as $claim) {
            $name = $claim['kind'] ?? null;
            $kind = is_string($name) ? $this->kinds->find($name) : null;
            $id = $kind instanceof RecordOnJob ? $claim[$kind->idKey()] ?? null : null;
            if (! $kind instanceof RecordOnJob || ! is_string($id)) {
                continue;
            }
            $jobId = $kind->jobId($claim);
            $title = $jobId === null ? null : Job::query()->whereKey($jobId)->value('title');
            $records[] = ['kind' => $kind->name(), 'id' => $id, ...(is_string($title) ? ['job' => $title] : [])];
        }

        return $records;
    }
}
