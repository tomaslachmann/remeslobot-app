<?php

namespace App\Domain\Assistant\TradesmanActs;

use App\Domain\Actions\InvocationKeys;
use App\Domain\Assistant\Internal\TurnRecord;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Events\StoredEvent;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\TradesmanDecisions;
use App\Domain\Proposals\TurnKey;
use App\Domain\Proposals\TurnOrigins;
use App\Domain\Proposals\Types\Answer;
use App\Support\Tenancy\UserContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Udělala to Bára na pokyn řemeslníka v rozhovoru (#2504; zakladatel 27. 12. 2026: „Hned, do hodiny (Recommended)“)?
 * Z aktéra to poznat nejde: za člena jedná i krok Hlídače po jeho odpovědi na kartu. Řekne to karta, kterou za něj Bára
 * vyřídila (podle jeho věty nebo podle dohody), jinak klíč příkazu, který událost zapsal: nese tah ({@see TurnKey}), nebo
 * rovnou zprávu, na kterou tah odpovídal ({@see InvocationKeys::fromMessage()}). Pokyn je jen záznam jeho rozhovoru:
 * tah v jiném režimu (Hlídač, porada, zákazník, diktát, hledání) ani příkaz bez klíče ho nemá.
 */
final readonly class ConversationInstructions
{
    public function __construct(private TradesmanDecisions $decisions, private TurnOrigins $origins, private EntryKinds $kinds) {}

    /** Kdy řemeslník dal pokyn, ze kterého událost vznikla, nebo `null`. Čte ve firmě z kontextu. */
    public function behind(StoredEvent $event): ?CarbonImmutable
    {
        $card = $this->decisions->card($event);
        if ($card !== null) {
            return $this->behindCard($card);
        }
        $key = InvocationKeys::of($event->causationId) ?? '';
        $turnId = TurnKey::turnId($key);

        return $turnId === null ? $this->saidIn($event->actorId, InvocationKeys::messageId($key)) : $this->saidInTurn($turnId);
    }

    /** Pokyn za kartou, kterou vyřídila Bára: jeho věta, nebo tah, který založil kartu schválenou dohodou. */
    private function behindCard(Proposal $card): ?CarbonImmutable
    {
        $answer = $card->answer ?? [];

        return Answer::byAgreement($answer) && $card->turn_id !== null
            ? $this->saidInTurn($card->turn_id)
            : $this->saidIn($card->answered_by, Answer::entryOf($answer));
    }

    /** Pokyn, na který tah rozhovoru `$turnId` odpovídal naposledy; tah v jiném režimu `null` ({@see TurnOrigins::conversationOwner()}). */
    private function saidInTurn(string $turnId): ?CarbonImmutable
    {
        $owner = $this->origins->conversationOwner($turnId);

        return $owner === null ? null : $this->saidIn($owner, TurnRecord::query()->find($turnId, ['last_input_id'])?->last_input_id);
    }

    /** Pokyn v záznamu `$entryId` rozhovoru uživatele `$userId`; `null`, když to záznam jeho rozhovoru není. */
    private function saidIn(?string $userId, ?string $entryId): ?CarbonImmutable
    {
        return $userId !== null && $entryId !== null && Str::isUuid($entryId)
            ? UserContext::run($userId, fn (): ?CarbonImmutable => $this->saidAt(ConversationEntry::query()->find($entryId)))
            : null;
    }

    /**
     * Kdy řemeslník řekl nebo rozhodl to, co nese vstup tahu `$entry`. Zpráva je jeho slovo v okamžiku zápisu. Výsledek karty
     * (i slova napsaná do karty) se zapíše až po vyřízení, po výpadku třeba o hodiny později: platí okamžik, kdy kartu
     * rozhodl. Kartu, kterou za něj vyřídila Bára, odpověděl až její tah: platí věta, podle které to udělala, u dohody vstup
     * před výsledkem.
     */
    private function saidAt(?ConversationEntry $entry): ?CarbonImmutable
    {
        if ($entry === null) {
            return null;
        }
        $card = $entry->proposal_id === null ? null : Proposal::query()->find($entry->proposal_id);
        $answer = $card->answer ?? [];
        if (Answer::byAgreement($answer)) {
            return $this->saidAt($this->kinds->inputs(ConversationEntry::query())->where('seq', '<', $entry->seq)->orderByDesc('seq')->first());
        }
        $sentenceId = Answer::entryOf($answer);

        return $sentenceId === null
            ? min($entry->created_at, $card->answered_at ?? $entry->created_at)
            : $this->saidAt(ConversationEntry::query()->find($sentenceId));
    }
}
