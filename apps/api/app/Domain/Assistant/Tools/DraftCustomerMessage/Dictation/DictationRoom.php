<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Místnost diktátu proti místnosti volání (#1212): nese-li zpráva, o kterou se opírá zpráva zákazníkovi z rozhovoru
 * s řemeslníkem (`draft_customer_message` tvrzeními, `write_customer` polem `tradesman_message_ids`, návrh #2064 díl 2),
 * `room_id` místnosti, ze které řemeslník diktoval, smí volání poslat jen tuto místnost. Jiná by poslala zprávu
 * cizímu zákazníkovi a karta zákazníka bez jména to řemeslníkovi neukáže. Čisté porovnání ID, žádný jazyk;
 * zprávu jinému člověku pošle `person_id` nebo jméno, ty se tu nehlídají. Rozhoduje místnost zpráv, které tah
 * vzal, a když žádná žádnou nenese, místnost citovaných záznamů; bez místnosti nikde kontrola neběží. Text pro model
 * dává nástroj, každý podle toho, co se nestalo.
 */
final readonly class DictationRoom
{
    public const string MISMATCH = 'Karta nevznikla: room_id neodpovídá místnosti, ze které řemeslník diktuje. Pošli room_id z jeho zprávy; jinému člověku napiš přes person_id nebo jeho jméno.';

    /**
     * Míří volání do jiné místnosti, než ze které se diktovalo? `$cited` jsou ID záznamů, o které se volání opírá.
     *
     * @param  list<string>  $cited
     */
    public function mismatch(ToolCall $call, ToolRun $run, array $cited): bool
    {
        $given = $call->input['room_id'] ?? null;
        if (! is_string($given)) {
            return false;
        }
        $cited = array_values(array_filter($cited, fn (string $id): bool => Str::isUuid($id)));
        $owner = ConversationOwner::of($run->turn);
        $rooms = CompanyContext::run($run->turn->companyId, fn (): array => UserContext::run($owner, function () use ($cited, $run, $owner): array {
            // Místnost vstupů tohoto tahu rozhoduje; až když žádný nese ji, citované záznamy.
            $inputs = $this->roomsOf($this->turnInputs($run, $owner));

            return $inputs !== [] ? $inputs : $this->roomsOf(ConversationEntry::query()->whereKey($cited)->where('user_id', $owner)->where('kind', TextUserKind::NAME));
        }));

        return $rooms !== [] && ! in_array(strtolower(trim($given)), $rooms, true);
    }

    /**
     * ID záznamů, o které se opírají tvrzení `tradesman_said` volání `draft_customer_message`.
     *
     * @return list<string>
     */
    public static function claimed(ToolCall $call): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (array $claim): mixed => ($claim['kind'] ?? null) === TradesmanSaidClaim::NAME ? ($claim['conversation_entry_id'] ?? null) : null,
            ReplyClaims::claims($call),
        ), fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
    }

    /**
     * Zprávy řemeslníka, které tah vzal: po `afterInputId` (výlučně) do `lastInputId` (včetně).
     *
     * @return Builder<ConversationEntry>
     */
    private function turnInputs(ToolRun $run, string $owner): Builder
    {
        $turn = $run->turn;
        $seq = fn (string $id) => ConversationEntry::query()->whereKey(Str::isUuid($id) ? $id : null)->select('seq');
        $query = ConversationEntry::query()->where('user_id', $owner)->where('kind', TextUserKind::NAME);
        if ($turn->afterInputId !== null) {
            $query->where('seq', '>', $seq($turn->afterInputId));
        }

        return $turn->lastInputId === null ? $query->whereRaw('false') : $query->where('seq', '<=', $seq($turn->lastInputId));
    }

    /**
     * Místnosti záznamů z dotazu, malými písmeny.
     *
     * @param  Builder<ConversationEntry>  $entries
     * @return list<string>
     */
    private function roomsOf(Builder $entries): array
    {
        return array_values(array_unique(array_filter(array_map(
            fn (mixed $body): mixed => is_array($body) ? ($body[TextUserKind::ROOM] ?? null) : null,
            $entries->pluck('body')->all(),
        ), 'is_string')));
    }
}
