<?php

namespace App\Domain\Assistant\TradesmanActs;

use App\Domain\Actions\ActorKind;
use App\Domain\Actions\InvocationKeys;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\TradesmanDecisions;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Udělala to Bára na pokyn řemeslníka v rozhovoru (#2504; zakladatel 27. 12. 2026: „Hned, do hodiny (Recommended)“)?
 * Z aktéra to poznat nejde: za člena jedná i krok Hlídače po jeho odpovědi na kartu. Řekne to klíč příkazu, který událost
 * zapsal: nese tah ({@see TurnKey}), nebo rovnou zprávu, na kterou tah odpovídal ({@see InvocationKeys::fromMessage()}).
 * Příkaz karty, kterou za řemeslníka schválila dohoda, nese kartu a ta svůj tah. Pokyn je jen záznam jeho rozhovoru:
 * tah v jiném režimu (Hlídač, porada, zákazník, diktát, hledání) ani příkaz bez klíče ho nemá.
 */
final readonly class ConversationInstructions
{
    public function __construct(private TradesmanDecisions $decisions, private TurnOrigins $origins) {}

    /**
     * Kdy řemeslník dal pokyn, ze kterého událost vznikla, nebo `null`. Tah mohl za běhu vzít i pozdější zprávu:
     * pokyn není nikdy novější než úkon, takže další zpráva starší úkon neomladí. Čte ve firmě z kontextu.
     */
    public function behind(StoredEvent $event): ?CarbonImmutable
    {
        $key = InvocationKeys::of($event->causationId) ?? '';
        $turnId = TurnKey::turnId($key) ?? $this->decisions->agreedInTurn($event);
        $saidAt = $turnId === null ? self::saidInMessage($event, $key) : $this->saidInTurn($turnId);

        return $saidAt === null ? null : min($saidAt, $event->occurredAt);
    }

    /** Čas poslední zprávy, kterou tah rozhovoru `$turnId` vzal; tah v jiném režimu `null` ({@see TurnOrigins::conversationOwner()}). */
    private function saidInTurn(string $turnId): ?CarbonImmutable
    {
        $owner = $this->origins->conversationOwner($turnId);

        return $owner === null ? null : self::saidAt($owner, TurnRecord::query()->find($turnId, ['last_input_id'])?->last_input_id);
    }

    /** Čas zprávy, kterou nese klíč příkazu Báry jednající za člena; zpráva musí být z jeho rozhovoru. */
    private static function saidInMessage(StoredEvent $event, string $key): ?CarbonImmutable
    {
        return $event->actorKind === ActorKind::Assistant->value && $event->actorId !== null
            ? self::saidAt($event->actorId, InvocationKeys::messageId($key))
            : null;
    }

    /** Čas záznamu `$entryId` v rozhovoru uživatele `$userId`; `null`, když to záznam jeho rozhovoru není. */
    private static function saidAt(string $userId, ?string $entryId): ?CarbonImmutable
    {
        return $entryId !== null && Str::isUuid($entryId)
            ? UserContext::run($userId, fn (): ?CarbonImmutable => ConversationEntry::query()->find($entryId)?->created_at)
            : null;
    }
}
