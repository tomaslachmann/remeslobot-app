<?php

namespace App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation;

use App\Domain\Ai\ToolCall;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ReplyCustomer\ReplyClaims;
use App\Domain\Assistant\Tools\ToolOutcome;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Str;

/**
 * Místnost diktátu proti místnosti volání (#1212): nese-li zpráva, o kterou se opírá `draft_customer_message`,
 * `room_id` místnosti, ze které řemeslník diktoval, smí volání poslat jen tuto místnost. Jiná by poslala zprávu
 * cizímu zákazníkovi a karta zákazníka bez jména to řemeslníkovi neukáže. Čisté porovnání ID, žádný jazyk;
 * zprávu jinému člověku pošle `person_id` nebo jméno, ty se tu nehlídají. Citované záznamy bez místnosti
 * (psané v rozhovoru) kontrolu nespouští.
 */
final readonly class DictationRoom
{
    public const string MISMATCH = 'Karta nevznikla: room_id neodpovídá místnosti, ze které řemeslník diktuje. Pošli room_id z jeho zprávy; jinému člověku napiš přes person_id nebo jeho jméno.';

    /** Výsledek pro model, když volání míří do jiné místnosti, než ze které se diktovalo; jinak `null`. */
    public function mismatch(ToolCall $call, ToolRun $run): ?ToolOutcome
    {
        $given = $call->input['room_id'] ?? null;
        $ids = array_values(array_unique(array_filter(array_map(
            fn (array $claim): mixed => ($claim['kind'] ?? null) === TradesmanSaidClaim::NAME ? ($claim['conversation_entry_id'] ?? null) : null,
            ReplyClaims::claims($call),
        ), fn (mixed $id): bool => is_string($id) && Str::isUuid($id))));
        if (! is_string($given) || $ids === []) {
            return null;
        }
        $rooms = $this->rooms($run, $ids);

        return $rooms === [] || in_array(strtolower(trim($given)), $rooms, true) ? null : ToolOutcome::error(self::MISMATCH);
    }

    /**
     * Místnosti citovaných záznamů z rozhovoru vlastníka tahu, malými písmeny.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    private function rooms(ToolRun $run, array $ids): array
    {
        $owner = ConversationOwner::of($run->turn);

        return CompanyContext::run($run->turn->companyId, fn (): array => UserContext::run($owner, function () use ($ids, $owner): array {
            $bodies = ConversationEntry::query()->whereKey($ids)->where('user_id', $owner)->where('kind', TextUserKind::NAME)->pluck('body');

            return array_values(array_unique(array_filter(array_map(
                fn (mixed $body): mixed => is_array($body) ? ($body[TextUserKind::ROOM] ?? null) : null,
                $bodies->all(),
            ), 'is_string')));
        }));
    }
}
