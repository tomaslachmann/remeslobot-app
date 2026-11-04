<?php

namespace App\Http\Controllers\Conversation;

use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Conversation\Actions\AppendEntry;
use App\Domain\Conversation\Conversation;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\Kinds\TextUser\TextUserKind;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conversation\ConversationDayRequest;
use App\Http\Requests\Conversation\ConversationEntriesRequest;
use App\Http\Requests\Conversation\MessageRequest;
use App\Http\Requests\Conversation\SeenRequest;
use App\Http\Resources\Conversation\ConversationDayResource;
use App\Http\Resources\Conversation\ConversationEntriesResource;
use App\Http\Resources\Conversation\ConversationEntryResource;
use App\Http\Resources\Conversation\ConversationSeenResource;
use App\Http\Responses\ActionFailure;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use LogicException;

/**
 * Rozhovor přihlášeného uživatele s parťákem ve firmě. Každý člen firmy vidí jen svůj rozhovor.
 */
final class ConversationController extends Controller
{
    /**
     * Jeden den rozhovoru (den je stránka) se záznamy v pořadí rozhovoru.
     *
     * Bez `date` je to dnešek firmy (v jejím časovém pásmu); odpověď vždy říká, který den vrací.
     * Předchozí den firmy je složený do jednoho řádku `previous_day.line` („středa · 9 věcí“).
     * U dneška je v `changes.sentence` jedna věta o tom, co se změnilo od Minule (od `seq`, které
     * aplikace naposledy poslala na `PUT …/conversation/seen`); dokud ho nikdy neposlala, je
     * `changes` null.
     */
    public function day(ConversationDayRequest $request, Conversation $conversation): ConversationDayResource
    {
        $date = $request->day() ?? $conversation->today();

        return new ConversationDayResource($conversation->page($date));
    }

    /**
     * Řemeslník viděl svůj rozhovor po záznam `seq` (Minule).
     *
     * Od tohoto záznamu se počítá věta o změnách v `GET …/conversation/day`. Kdy ho poslat (po
     * otevření aplikace, po dočtení dne), rozhoduje aplikace. Minule se posouvá jen dopředu:
     * starší `seq` nic nezmění a odpověď vrátí to platné. `seq`, který v rozhovoru není, je
     * odmítnutí `unknown_seq`.
     *
     * @throws Rejection
     */
    public function seen(SeenRequest $request, Conversation $conversation, string $company): ConversationSeenResource
    {
        $result = $conversation->markSeen(Actor::tradesman($company, UserContext::active()), $request->seq());
        if (! $result->ok()) {
            throw ActionFailure::rejection($result);
        }

        $seq = $result->data['seen_seq'] ?? null;

        return new ConversationSeenResource(is_int($seq) ? $seq : throw new LogicException('Výsledek MarkSeen nese seen_seq.'));
    }

    /**
     * Záznamy rozhovoru po kurzoru `after_seq`, napříč dny, od nejstaršího.
     *
     * Dočtení po výpadku spojení nebo po konci streamu: aplikace pošle `seq` posledního záznamu,
     * který má, a dostane, co přibylo (nejvýš `limit`, výchozí a nejvyšší 100). Když přijde plný
     * počet, čte dál po posledním.
     */
    public function entries(ConversationEntriesRequest $request, Conversation $conversation): ConversationEntriesResource
    {
        return new ConversationEntriesResource($conversation->after($request->afterSeq(), $request->limit()));
    }

    /**
     * Zpráva řemeslníka parťákovi do jeho rozhovoru.
     *
     * ID záznamu vygeneruje aplikace (UUIDv7) a je zároveň klíčem idempotence: opakovaný
     * požadavek po výpadku vrátí tentýž záznam a druhý nezaloží. Stejné ID s jiným textem je
     * odmítnutí `entry_id_taken`. Odpověď parťáka (tah v režimu `tradesman`) tu ještě nevzniká.
     *
     * @throws Rejection
     */
    public function message(MessageRequest $request, Conversation $conversation, string $company, string $entry): ConversationEntryResource
    {
        $userId = UserContext::active();
        $result = $conversation->append(
            Actor::tradesman($company, $userId),
            new AppendEntry(strtolower($entry), $userId, TextUserKind::NAME, ['text' => $request->string('text')->value()]),
        );
        if (! $result->ok()) {
            // Zápis záznamu verzi nehlídá, takže neúspěch je vždy odmítnutí (422), nikdy 409.
            throw ActionFailure::rejection($result);
        }

        // Akce otevřela vlastní transakci; záznam pro odpověď se čte v kontextu téže firmy.
        return new ConversationEntryResource(CompanyContext::run(strtolower($company), fn () => ConversationEntry::query()->findOrFail($result->data['entry_id'])));
    }
}
