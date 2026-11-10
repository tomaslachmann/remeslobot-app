<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

use App\Domain\Events\EventLog;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\Traces\MemoryTrace;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Proposal;
use Illuminate\Support\Str;

/**
 * Stopa paměti z poznámky od zákazníka (#907): slova zákazníka leží i v otázce, ze které paměť
 * vznikla. Když řemeslník nechá paměť zapomenout, zmizí i z obsahu otázky (zůstane
 * `{"kind": "customer_note", "text": ""}`, tvar kontraktu se nemění) a ze vstupu příkazu, který
 * otázku založil. Otázka sama, odpověď i otisk obsahu zůstávají.
 *
 * Odkaz na původ je jen tvrzení toho, kdo paměť zapsal: jiný návrh než poznámku od zákazníka
 * stopa nechá být, ať zapomenutí nevyprázdní cizí otázku.
 */
final readonly class CustomerNoteTrace implements MemoryTrace
{
    public function __construct(private EventLog $events) {}

    public function name(): string
    {
        return MemoryOrigin::FromCustomer->value;
    }

    public function erase(string $originRef): array
    {
        $note = Str::isUuid($originRef) ? Proposal::query()->lockForUpdate()->find($originRef) : null;

        if ($note === null || ($note->payload['kind'] ?? null) !== CustomerNoteContent::NAME) {
            return [];
        }
        $note->update(['payload' => [...$note->payload, 'text' => '']]);
        $raised = $this->events->latest(ProposalRaised::class, $note->id);

        return $raised === null ? [] : [$raised->causationId => RaiseProposal::class];
    }
}
