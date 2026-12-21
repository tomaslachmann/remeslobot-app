<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Vstupy tahu v rozhovoru řemeslníka: záznamy, které tah vzal, po `afterInputId` (výlučně) do `lastInputId` (včetně).
 * Z nich i zařízení tohoto tahu (#1633): jedna definice pro všechny vstupy řemeslníka (text, hlas, slova z karty), protože
 * každý nese zařízení stejně, v poli {@see TextUserKind::DEVICE} své zprávy.
 */
final class TurnInputs
{
    /**
     * Záznamy rozhovoru `$owner`, které tah vzal; tah bez vstupů ze zpráv žádné. Volá se v kontextu firmy i uživatele.
     *
     * @return Builder<ConversationEntry>
     */
    public static function entries(AssistantTurn $turn, string $owner): Builder
    {
        $seq = fn (string $id) => ConversationEntry::query()->whereKey(Str::isUuid($id) ? $id : null)->select('seq');
        $query = ConversationEntry::query()->where('user_id', $owner);
        if ($turn->afterInputId !== null) {
            $query->where('seq', '>', $seq($turn->afterInputId));
        }

        return $turn->lastInputId === null ? $query->whereRaw('false') : $query->where('seq', '<=', $seq($turn->lastInputId));
    }

    /**
     * Zařízení, ze kterého řemeslník napsal poslední vstup tahu, který zařízení nese; `null`, když ho žádný vstup nenese
     * (tah z podnětu, jen výsledek karty, nepodepsaná slova z karty, fotka).
     */
    public static function device(AssistantTurn $turn): ?string
    {
        $owner = ConversationOwner::of($turn);

        return CompanyContext::run($turn->companyId, fn (): ?string => UserContext::run($owner, function () use ($turn, $owner): ?string {
            $entry = self::entries($turn, $owner)->where('kind', TextUserKind::NAME)
                ->whereRaw('body->>? is not null', [TextUserKind::DEVICE])
                ->orderByDesc('seq')->first();
            $device = $entry?->body[TextUserKind::DEVICE] ?? null;

            return is_string($device) ? $device : null;
        }));
    }
}
