<?php

namespace App\Domain\Proposals\Types\Question\Contents\CustomerNote;

use App\Domain\Events\EventLog;
use App\Domain\Memories\MemoryOrigin;
use App\Domain\Memories\Traces\MemoryTrace;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Commands\RememberCustomerNote\RememberCustomerNoteCommand;
use App\Domain\Proposals\Events\ProposalRaised;
use App\Domain\Proposals\Internal\PayloadHash;
use App\Domain\Proposals\Proposal;
use Illuminate\Support\Str;

/**
 * Stopa paměti z poznámky od zákazníka (#907): slova zákazníka leží i v otázce, ze které paměť
 * vznikla. Když řemeslník nechá paměť zapomenout, zmizí i z obsahu otázky (zůstane třeba
 * `{"kind": "customer_note", "text": "", "about_money": true}`, tvar kontraktu se nemění; příznak
 * peněz zůstává, poznámka položená před #989 ho nemá) a ze vstupu příkazu, který
 * otázku založil. Otisk obsahu se přepočítá z vyprázdněného obsahu, v otázce i ve výsledku
 * příkazu, který ji založil: otisk krátké věty by dál potvrzoval, co v ní stálo, a poznámka se
 * nepodepisuje, takže se na něj nic neváže. Otázka sama a odpověď zůstávají.
 *
 * Odkaz na původ je jen tvrzení toho, kdo paměť zapsal: jiný návrh než poznámku od zákazníka
 * stopa nechá být, ať zapomenutí nevyprázdní cizí otázku.
 *
 * Telefonu se o vyprázdnění neříká nic (#918): paměť z poznámky vzniká až po odpovědi „Zapamatovat“
 * ({@see RememberCustomerNoteCommand}), odpověď je konečná a zodpovězenou otázku výpis návrhů pro
 * aplikaci nevrací. Karta se slovy zákazníka je tou dobou na telefonu dávno stopa „Tvoje odpověď“
 * nebo „Už vyřízeno.“, takže citát nemá kde zůstat a prázdný nemá odkud přijít.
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
        $payload = [...$note->payload, 'text' => ''];
        $hash = PayloadHash::of($payload);
        $note->update(['payload' => $payload, 'payload_hash' => $hash]);
        $raised = $this->events->latest(ProposalRaised::class, $note->id);

        return $raised === null ? [] : [['invocation' => $raised->causationId, 'type' => RaiseProposal::class, 'result' => ['payload_hash' => $hash]]];
    }
}
