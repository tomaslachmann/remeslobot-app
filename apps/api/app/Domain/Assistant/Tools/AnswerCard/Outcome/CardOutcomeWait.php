<?php

namespace App\Domain\Assistant\Tools\AnswerCard\Outcome;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\CardConversation;
use App\Domain\Proposals\Proposal;
use App\Support\Database\Wakeup;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Contracts\Container\Container;

/**
 * Po odpovědi větou tah krátce počká na výsledek karty (#1821, #1809, ADR 0049 zásady 2–4). Příkaz karty neprovádí: provede
 * ho vykonavatel mimo tah stejně jako po ťuknutí a výsledek zapíše do rozhovoru řemeslníka záznamem, který je vstupem tahu
 * ({@see CardConversation::reportsToAnsweringTurn()}): u karty z místnosti výsledek od systému, u karty z jeho rozhovoru
 * zatím věta jako po ťuknutí (TODO(#1828)). Tady se jen čeká, než ten záznam v rozhovoru je; běžící tah si ho pak vezme
 * jako vstup po kole nástrojů (vstupy za běhu, #844) a navazující job tahu ho za kurzorem tahu už nenajde. Když se nedočká,
 * záznam spustí další tah. Výsledek tak dostane právě jeden tah bez značky „doručeno“. Karta, jejíž vyřízení do rozhovoru
 * nic nezapíše ({@see CardConversation::outcomeStartsTurn()}), čekání ukončí hned po vyřízení.
 *
 * Čeká probuzením zápisem do logu událostí ({@see EventWait}) jako worker konzumentů, ne spánkem ve smyčce; po každém
 * probuzení se jednou podívá, nejvýš {@see self::SECONDS}. Napřed začne poslouchat a teprve pak se podívá, ať zápis mezi
 * pohledem a prvním poslechem čekání neprospí. Firma s odloženým zpracováním událostí nečeká vůbec: výsledek přijde, až se
 * zpracování dožene. Registr konzumentů ({@see EventConsumers}) se bere z kontejneru až při čtení, protože jeho konzumenti
 * přes nástroje tahu závisí na tomhle čekání (cyklus závislostí, stejně jako `Evals\…\BackgroundWork`).
 */
final readonly class CardOutcomeWait
{
    /**
     * Strop čekání (s). Po celou dobu drží tah worker; živá zkouška 6. 12. 2026 měla od odpovědi k výsledku 4–5 s
     * (návrh architekta k #1819, spor 5). Upraví ho měření P2.
     */
    public const float SECONDS = 6.0;

    /** Krátké první čekání, kterým se začne poslouchat ({@see Wakeup} poslouchá až při čekání). */
    private const float START_LISTENING = 0.001;

    public function __construct(
        private CardConversation $cards,
        private EntryKinds $kinds,
        private EventWait $events,
        private Container $container,
    ) {}

    /** Počká na výsledek karty `$proposalId`, na kterou tah `$turn` právě odpověděl. Mimo transakci. */
    public function await(AssistantTurn $turn, string $proposalId): OutcomeDelivery
    {
        $reports = CompanyContext::run($turn->companyId, function () use ($proposalId): bool {
            $card = Proposal::query()->find($proposalId);

            return $card !== null && $this->cards->reportsToAnsweringTurn($card);
        });
        if (! $reports) {
            return OutcomeDelivery::Unreported;
        }
        if (CompanyContext::run($turn->companyId, fn () => $this->container->make(EventConsumers::class)->blockedInCurrentCompany()) !== []) {
            return OutcomeDelivery::Pending;
        }

        // Monotónní čas jako v {@see \App\Support\Database\Wakeup}: posun hodin systému strop neposune.
        $deadline = hrtime(true) + (int) (self::SECONDS * 1e9);
        $this->events->wait(self::START_LISTENING);
        while (($delivery = $this->delivery($turn, $proposalId)) === null) {
            $left = ($deadline - hrtime(true)) / 1e9;
            if ($left <= 0 || ! $this->events->wait($left)) {
                return $this->delivery($turn, $proposalId) ?? OutcomeDelivery::Pending;
            }
        }

        return $delivery;
    }

    /**
     * Je výsledek karty v rozhovoru řemeslníka tahu jako záznam, který je vstupem tahu (od systému, nebo věta za něj)?
     * Vyřízená karta, jejíž výsledek do rozhovoru nepřijde, je {@see OutcomeDelivery::Unreported}; `null` = ještě ne.
     *
     * @phpstan-impure čte databázi, kterou mezitím mění vykonavatel
     */
    private function delivery(AssistantTurn $turn, string $proposalId): ?OutcomeDelivery
    {
        $inputs = [...$this->kinds->systemInputs(), ...$this->kinds->writtenBy(EntryAuthor::Tradesman)];

        return CompanyContext::run($turn->companyId, fn (): ?OutcomeDelivery => match (true) {
            UserContext::run($turn->subjectId, fn (): bool => ConversationEntry::query()->where('proposal_id', $proposalId)->whereIn('kind', $inputs)->exists()) => OutcomeDelivery::Reported,
            $this->settledUnreported($proposalId) => OutcomeDelivery::Unreported,
            default => null,
        });
    }

    /** Karta je vyřízená a její výsledek do rozhovoru řemeslníka nepřijde. Čte ve firmě z kontextu volajícího. */
    private function settledUnreported(string $proposalId): bool
    {
        $card = Proposal::query()->find($proposalId);

        return $card !== null && $card->outcome !== null && ! $this->cards->outcomeStartsTurn($card);
    }
}
