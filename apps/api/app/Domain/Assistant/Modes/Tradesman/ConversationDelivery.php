<?php

namespace App\Domain\Assistant\Modes\Tradesman;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Rejection;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Actions\AttachEntryThinking;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryIds;
use App\Domain\Conversation\Kinds\EntryThinking;
use App\Domain\Proposals\TurnKey;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Support\Facades\Log;
use LogicException;

/**
 * Co parťák v režimu `tradesman` podá řemeslníkovi: záznam do jeho rozhovoru za parťáka, který
 * jedná za něj (`Actor::assistantFor` ověřeného vlastníka, {@see ConversationOwner}), v jeho
 * `UserContext` (RLS `company_user_owner`). Jen zápis do rozhovoru: zákazníkovi odsud nejde nic. Režim bez vlastního
 * rozhovoru (Hlídač) jím zapíše do rozhovoru člena, kterého určí sám ({@see appendTo()}, #1171).
 * Mimo režim řemeslníka do rozhovoru píše zatím jen Hlídač, větou po stažení vlastní karty (`TradesmanNote`, #1171).
 * Porada je tah Hlídače, takže jde stejnou cestou a sdílená složka zatím není potřeba (review #1270 L5).
 *
 * ID záznamu je odvozené z klíče (konec tahu, volání nástroje), takže obnovený tah druhý záznam
 * nezaloží. Záznam, který pod klíčem už je, se nepřepisuje: čtecí nástroj po obnově čte nový
 * stav, ale řemeslník už viděl ten první.
 *
 * Přemýšlení doplněné k poslednímu bloku tahu je jen dovětek k už doručenému: co se nezapíše, se
 * zaloguje a tah ani záloha kvůli tomu nespadnou.
 *
 * Rozhovor se resolvuje až při zápisu: registr režimů je singleton, na kterém závisí návrhy
 * (původ návrhu podle režimu), a rozhovor závisí na návrzích, takže závislost v konstruktoru
 * by byla kruh.
 */
final readonly class ConversationDelivery
{
    /**
     * @param  array<string, mixed>  $body
     *
     * @throws LogicException rozhovor záznam odmítl (chyba tahu, ne odpověď modelu)
     */
    public function append(AssistantTurn $turn, string $key, string $kind, array $body): void
    {
        $this->appendTo($turn, ConversationOwner::of($turn), $key, $kind, $body);
    }

    /**
     * Totéž do rozhovoru člena `$owner` firmy tahu, za kterého parťák jedná; členství ověří zápis.
     *
     * @param  array<string, mixed>  $body
     *
     * @throws LogicException rozhovor záznam odmítl (chyba tahu, ne odpověď modelu)
     */
    public function appendTo(AssistantTurn $turn, string $owner, string $key, string $kind, array $body): void
    {
        $entryId = EntryIds::derived($key);

        UserContext::run($owner, function () use ($turn, $owner, $entryId, $kind, $body): void {
            if ($this->written($turn, $entryId)) {
                return;
            }
            $actor = Actor::assistantFor($turn->companyId, $owner)->under(VerdictCeiling::freeOnly());

            try {
                $result = app(Conversation::class)->append($actor, new AppendEntry($entryId, $owner, $kind, $body, turnId: $turn->id));
            } catch (Rejection $e) {
                throw new LogicException("Rozhovor odmítl záznam {$kind} tahu {$turn->id}: {$e->getMessage()}", previous: $e);
            }

            if (! $result->ok()) {
                throw new LogicException("Rozhovor odmítl záznam {$kind} tahu {$turn->id}: {$result->reason}");
            }
        });
    }

    /** Dostal vlastník rozhovoru z tahu aspoň jeden záznam druhu `$kind`? Rozhovor bez vlastníka nic nedostal. */
    public function delivered(AssistantTurn $turn, string $kind): bool
    {
        $owner = ConversationOwner::active($turn->companyId, $turn->subjectId);

        return $owner !== null && UserContext::run($owner, fn (): bool => CompanyContext::run($turn->companyId, fn (): bool => app(Conversation::class)->lastOfTurn($turn->id, $kind) !== null));
    }

    /** Doplní přemýšlení k poslednímu záznamu druhu `$kind` z tahu; tah se závěrečným textem ho má u textu, bez záznamu nikde. */
    public function attachThinking(AssistantTurn $turn, string $kind, EntryThinking $thinking): void
    {
        $owner = ConversationOwner::active($turn->companyId, $turn->subjectId);

        if ($owner === null) {
            return;
        }

        UserContext::run($owner, function () use ($turn, $owner, $kind, $thinking): void {
            $conversation = app(Conversation::class);
            $last = $this->written($turn, EntryIds::derived(TurnKey::final($turn->id))) ? null : CompanyContext::run($turn->companyId, fn () => $conversation->lastOfTurn($turn->id, $kind));

            if ($last === null) {
                return;
            }
            $actor = Actor::assistantFor($turn->companyId, $owner)->under(VerdictCeiling::freeOnly());

            try {
                $reason = $conversation->attachThinking($actor, new AttachEntryThinking($last->id, $thinking))->reason;
            } catch (Rejection $e) {
                $reason = $e->getMessage();
            }

            if ($reason !== null) {
                Log::warning('Přemýšlení se k záznamu tahu nezapsalo.', ['turn_id' => $turn->id, 'entry_id' => $last->id, 'reason' => $reason]);
            }
        });
    }

    private function written(AssistantTurn $turn, string $entryId): bool
    {
        return CompanyContext::run($turn->companyId, fn () => ConversationEntry::query()->whereKey($entryId)->exists());
    }
}
