<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Modes\Tradesman\TurnInputs;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;

/**
 * Místnost diktátu proti místnosti volání (#1212): nese-li zpráva řemeslníka z tohoto tahu `room_id` místnosti, ze
 * které diktoval, smí volání `write_customer` poslat jen tuto místnost. Jiná by poslala zprávu
 * cizímu zákazníkovi a karta zákazníka bez jména to řemeslníkovi neukáže. Čisté porovnání ID, žádný jazyk;
 * zprávu jinému člověku pošle `person_id` nebo jméno, ty se tu nehlídají. Rozhoduje místnost zpráv, které tah
 * vzal, ne dřívějších (#2064 D2); když ji žádná nenese, kontrola neběží. Text pro model
 * dává nástroj, každý podle toho, co se nestalo.
 */
final readonly class DictationRoom
{
    /** Míří volání do jiné místnosti, než ze které se v tomhle tahu diktovalo? */
    public function mismatch(ToolCall $call, ToolRun $run): bool
    {
        $given = $call->input['room_id'] ?? null;
        if (! is_string($given)) {
            return false;
        }
        $owner = ConversationOwner::of($run->turn);
        $rooms = CompanyContext::run($run->turn->companyId, fn (): array => UserContext::run($owner, fn (): array => self::roomsOf(
            TurnInputs::entries($run->turn, $owner)->where('kind', TextUserKind::NAME)->pluck('body')->all(),
        )));

        return $rooms !== [] && ! in_array(strtolower(trim($given)), $rooms, true);
    }

    /** Místnost zákazníka, ze které řemeslník záznam `$entry` napsal; `null`, když ji záznam nenese. */
    public function of(ConversationEntry $entry): ?string
    {
        return self::roomsOf([$entry->body])[0] ?? null;
    }

    /**
     * Místnosti z obsahů záznamů, malými písmeny.
     *
     * @param  array<array-key, mixed>  $bodies
     * @return list<string>
     */
    private static function roomsOf(array $bodies): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (mixed $body): mixed => is_array($body) ? ($body[TextUserKind::ROOM] ?? null) : null,
            $bodies,
        ), 'is_string')));
    }
}
