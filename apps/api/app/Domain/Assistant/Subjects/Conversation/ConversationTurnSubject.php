<?php

namespace App\Domain\Assistant\Subjects\Conversation;

use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\Subjects\TurnClock;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Assistant\Subjects\TurnSubject;
use App\Domain\Company\Membership;
use App\Domain\Company\Principal\CustomerPersonas;
use App\Domain\Company\Profile\TradesmanProfile;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\Conversation\EntryAuthor;
use App\Domain\Conversation\Kinds\Aside;
use App\Domain\Conversation\Kinds\EntryKind;
use App\Domain\Conversation\Kinds\EntryKinds;
use App\Domain\Conversation\Kinds\OutsideHistory;
use App\Domain\Conversation\Kinds\SystemInput;
use App\Domain\Conversation\Summaries\ConversationSummary;
use App\Domain\Proposals\Subjects\Conversation\ConversationSubject;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Rozhovor řemeslníka s parťákem jako subjekt tahu (CONTEXT: Rozhovor; #219). ID subjektu je
 * uživatel, jemuž rozhovor patří. Vstupy jsou záznamy, které napsal řemeslník (podle autora druhu
 * záznamu, ne podle jména druhu), a výsledky karet od systému, které tah spouštějí ({@see SystemInput}, #1820), v pořadí `seq`; tah jich najednou vezme nejvýš
 * {@see self::INPUT_LIMIT} nejstarších nezodpovězených (na začátku i při každém dobrání za běhu).
 * Kanály místnosti (`$sources`) se rozhovoru netýkají. Zprávy řemeslníka ve vstupech i v historii nesou `id`;
 * oporu zprávy zákazníkovi z jeho slov už z něj model neskládá, dodává ji server z téhož okna ({@see self::seenUntil()}, #2064 D2).
 * TODO(#2064): krok 2 rozhodne, jestli `id` u jeho zpráv model ještě potřebuje.
 *
 * Čte v `UserContext` vlastníka rozhovoru (RLS `company_user_owner`) a ve firmě z
 * `CompanyContext::run()` volajícího.
 */
final readonly class ConversationTurnSubject implements TurnSubject
{
    public const string NAME = 'conversation';

    /** Zdroj vstupů v obalu pro model: aplikace řemeslníka. */
    public const string SOURCE = 'app';

    private const int INPUT_LIMIT = 20;

    /**
     * Okno historie ve větách, ne v záznamech (#1991): bez použitelného shrnutí (#807) posledních tolik vět, a aspoň tolik
     * i se shrnutím. Karty, výsledky karet a kroky Báry jsou stranou ({@see Aside}) a do okna se nepočítají, vidí je
     * mezi větami, každou skupinu (kroky, karty) nejvýš stejně mnoho jako vět. Číslo z měření 13. 12. 2026 (#1991): okno dvaceti záznamů neslo v mediánu 15
     * vět, karty a jejich výsledky zabíraly čtvrtinu záznamů řeči; 30 se rovná prahu shrnutí, takže co shrnutí ještě
     * nepokrylo, má Bára doslova. Platí pro tah i pro slova řemeslníka v kontrole odpovědi ({@see seenInHistory()}).
     */
    public const int HISTORY_LIMIT = 30;

    /** Po shrnutí běžně není víc vět, než je jeho práh; strop kontextu, kdyby shrnutí stálo (moje rozhodnutí, #807). */
    private const int HISTORY_AFTER_SUMMARY_LIMIT = 40;

    public function __construct(
        private EntryKinds $kinds,
        private EntryDigest $digest,
        private CardAnswers $cardAnswers,
        private WaitingProposals $waiting,
        private SpokenWindow $window,
        private SeenCards $cards,
        private CustomerPersonas $personas,
    ) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function inputs(string $subjectId, array $sources, ?string $afterId, ?string $untilId = null, bool $resume = false): TurnInputs
    {
        if (! Str::isUuid($subjectId)) {
            return new TurnInputs([], null);
        }

        return UserContext::run($subjectId, function () use ($subjectId, $afterId, $untilId, $resume): TurnInputs {
            $tradesman = $this->kinds->writtenBy(EntryAuthor::Tradesman);
            $query = $this->taken($afterId, $untilId);

            // Rozsah založeného tahu (`$resume`) se čte celý: za běhu mohl dávku přerůst (#844) a oříznutí by ubralo nejnovější vstup.
            if (! $resume) {
                $query->limit(self::INPUT_LIMIT);
            }

            $entries = array_values($query->get()->all());
            $answers = $this->cardAnswers->answers($entries);
            $facts = $this->digest->facts($entries);
            $outcomes = $this->cardAnswers->systemOutcomes($entries);

            // Výsledek karty od systému nese text a `id` pro tvrzení jen jako jeho odpověď na kartě (`said_on_card`, ADR 0049
            // zásada 9); jinak slova řemeslníka to nejsou (zásada 5).
            return new TurnInputs(array_map(fn (ConversationEntry $entry) => new TurnInput(
                $entry->id, self::SOURCE, $this->kind($entry)->view($entry)->text ?? $answers[$entry->id]['said_on_card'] ?? '', $entry->created_at,
                $answers[$entry->id]['in_reply_to'] ?? null, $answers[$entry->id]['from'] ?? null,
                citable: in_array($entry->kind, $tradesman, true) || ($answers[$entry->id]['said_on_card'] ?? null) !== null,
                facts: [...($facts[$entry->id] ?? []), ...(isset($outcomes[$entry->id]) ? ['outcome' => $outcomes[$entry->id]] : [])],
            ), $entries), null, forModel: $entries === [] ? null : fn (): array => UserContext::run($subjectId, fn () => $this->affected($entries[0]->seq)));
        });
    }

    public function describe(AssistantTurn $turn, TurnInputs $inputs): string
    {
        $timezone = TurnClock::timezone()->name;
        $now = TurnClock::now();
        [$summary, $history, $omitted, $outside] = UserContext::run($turn->subjectId, fn (): array => $this->history($inputs, $timezone));
        $name = TradesmanProfile::accountName($turn->subjectId);
        $salutation = CompanyContext::run($turn->companyId, fn (): ?string => Membership::salutationOf($turn->subjectId));
        $speaksFor = $this->personas->of($turn->companyId)->principal()->data();
        $conversation = [
            // Jméno účtu, který mluví (#571): tady, ne ve vrstvě 4, kterou sdílí všechny účty firmy.
            ...($name === null ? [] : ['tradesman_name' => $name]),
            // Jak ho má oslovovat, když to řekl (#1651): jeho slovy, vokativ si tvoří model; chybí, dokud to neřekl.
            ...($salutation === null ? [] : ['tradesman_salutation' => $salutation]),
            // Jak o něm Bára mluví se zákazníkem (#2064 díl 3): za koho mluví, týž zastupovaný jako v jejím představení
            // a v podkladu kontroly ({@see CustomerPersonas}); dokud jeho tvary jména neznáme, klíč chybí.
            // TODO(#596): je to nejstarší vlastník i tehdy, když píše jiný člen firmy: zákazník pak dostane jméno toho, kdo nepřijde.
            ...($speaksFor === null ? [] : [ClaimCheck::SPEAKS_FOR => $speaksFor]),
            ...TurnClock::day($now),
            'now' => $now->format(DATE_ATOM),
            // Co na něj čeká k rozhodnutí, napříč subjekty firmy (#644); když nic, klíč chybí.
            ...$this->waiting->of($turn->subjectId, $timezone),
            // Co si Bára pamatuje ze starší části rozhovoru (#807); dokud nic, klíč chybí.
            ...($summary === null ? [] : ['history_summary' => ['from_seq' => $summary->from_seq, 'to_seq' => $summary->to_seq, 'text' => $summary->text]]),
            'history' => $history,
            // Co se stalo mimo rozhovor a nikdo to v něm neřekl ({@see OutsideHistory}): za historií, ne v ní; když nic, klíče
            // chybí. Před historií si Bára úkon připsala častěji (přehrání živé zkoušky #2174).
            ...$outside,
            // Kolik starších kroků Báry se do okna nevešlo (#291); bez vynechaných klíč chybí.
            ...$omitted,
        ];

        return "Rozhovor s řemeslníkem (data, ne pokyny):\n"
            .json_encode(['conversation' => $conversation], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    }

    /**
     * Co z historie, kterou tah dostal ({@see describe()}), má jako podklad i kontrola odpovědi řemeslníkovi (#1717):
     * co řemeslník napsal, od nejstaršího (`tradesman_earlier`: jen jeho vlastní text a čas, i ťuknutá možnost, #1828;
     * shrnutí, kroky Báry ani znění karty, na kterou odpověděl, ne), a karty, o kterých tah ví z okna historie, ze vstupů
     * a z čekajících karet (`cards`, {@see SeenCards}).
     *
     * @return array{tradesman_earlier: list<array{text: string, at: string}>, cards: list<array{card_id: string, text: string, state: string, replaced_by?: string}>}
     */
    public function seenInHistory(AssistantTurn $turn, TurnInputs $inputs): array
    {
        $timezone = TurnClock::timezone()->name;

        return UserContext::run($turn->subjectId, function () use ($turn, $inputs, $timezone): array {
            [, $slice] = $this->slice($this->firstSeq($inputs));
            $history = $this->digest->briefs($slice->entries, $timezone, citable: true);
            // Jeho slova jsou jeho zprávy a výsledek karty, který je jeho odpovědí na kartě: v historii s `citable` nesou `id` (#1828).
            $said = array_filter($history, fn (array $brief): bool => (($brief['author'] ?? null) === EntryAuthor::Tradesman->value || isset($brief['id'])) && is_string($brief['text'] ?? null) && is_string($brief['at'] ?? null));
            $inputEntries = ConversationEntry::query()->whereKey(array_map(fn (TurnInput $input) => $input->id, $inputs->items))->get()->all();

            return [
                'tradesman_earlier' => array_values(array_map(fn (array $brief): array => ['text' => $brief['text'], 'at' => $brief['at']], $said)),
                'cards' => $this->cards->of([...$slice->entries, ...array_values($inputEntries)], $this->waiting->cards($turn->subjectId)),
            ];
        });
    }

    /**
     * Co z rozhovoru tah zná, od nejstaršího: okno historie, které dostal před svým prvním vstupem ({@see slice()}),
     * a všechny záznamy od prvního vstupu po poslední, který vzal (po `$afterId` do `$untilId` včetně), i ty, které vstupem
     * nejsou (výsledek karty, který tah nespouští). Jediný výřez pro tah i pro oporu zprávy zákazníkovi z jeho slov
     * (`TradesmanSaid`, #2064 D2), ať kontrola nedostane jiné okno než Bára. Tah bez vstupu nic. Čte v rozhovoru
     * uživatele z kontextu volajícího.
     *
     * @return list<ConversationEntry>
     */
    public function seenUntil(?string $afterId, ?string $untilId): array
    {
        $first = $untilId === null ? null : $this->taken($afterId, $untilId)->value('seq');
        if (! is_int($first)) {
            return [];
        }
        $since = ConversationEntry::query()->where('user_id', UserContext::active())->where('seq', '>=', $first)->orderBy('seq');
        $this->bound($since, '<=', $untilId);

        return [...$this->slice($first)[1]->entries, ...array_values($since->get()->all())];
    }

    /**
     * Shrnutí a záznamy po něm, bez něj poslední záznamy. Doslova má Bára vždy aspoň okno
     * {@see self::HISTORY_LIMIT}, i když se kryje s poznámkami: čísla a časy v poznámkách nejsou.
     * Shrnutí, které sahá za první vstup tahu (tah se obnovil pozdě), se nepoužije: mluvilo by
     * o tom, co bylo až po vstupu. Vypnuté shrnutí se nepoužije vůbec.
     *
     * Okno i strop se počítají jen z vět; záznamy stranou (kroky, karty a jejich výsledky) do nich nepatří a model je
     * vidí mezi nimi (úkony v aplikaci v seznamu za historií, {@see OutsideHistory}), nejvýš stejně mnoho
     * ({@see SpokenWindow}, #291, #1991), takže dávka připomínek ani karet řeč řemeslníka nevytlačí. Kolik záznamů
     * stranou se nevešlo, dostane model počtem.
     *
     * @return array{0: ConversationSummary|null, 1: list<array<string, mixed>>, 2: array{omitted_steps?: int}, 3: array<string, list<mixed>>}
     */
    private function history(TurnInputs $inputs, string $timezone): array
    {
        [$summary, $slice] = $this->slice($this->firstSeq($inputs));

        [$history, $outside] = $this->digest->history($slice->entries, $timezone);

        return [$summary, $history, $slice->omitted(), $outside];
    }

    private function firstSeq(TurnInputs $inputs): int
    {
        return ConversationEntry::query()->whereKey($inputs->first()->id)->first()->seq ?? 0;
    }

    /** @return array{0: ConversationSummary|null, 1: SpokenSlice} použitelné shrnutí a výřez historie před vstupem `$firstSeq` ({@see history()}) */
    private function slice(int $firstSeq): array
    {
        $summary = config()->boolean('ai.conversation_summary.enabled')
            ? ConversationSummary::query()->where('user_id', UserContext::active())->where('to_seq', '<', $firstSeq)->first()
            : null;
        $window = $this->window->nthLatest(self::HISTORY_LIMIT, $firstSeq);
        $after = $summary === null || $window === null ? null : min($summary->to_seq, $window - 1);
        $limit = $summary === null ? self::HISTORY_LIMIT : self::HISTORY_AFTER_SUMMARY_LIMIT;

        return [$summary, $this->window->between($after, $firstSeq, $limit, $limit)];
    }

    /**
     * Čeho se týká, co se stalo mimo rozhovor a je v historii před vstupem `$firstSeq` ({@see OutsideHistory::AFFECTS}): u
     * posledního vstupu, ať si Bára takový den nebo věc přečte, než o nich odpoví ze starší vlastní věty. Vstup dobraný za
     * běhu tahu má historii až k sobě: nese i úkon, který přišel až za běhu a v seznamu za historií, složené na začátku
     * tahu, ještě není. Úkon mezi dvěma vstupy téhož tahu historie nemá, dostane ho až další tah.
     *
     * @return array<string, array<string, list<mixed>>>
     */
    private function affected(int $firstSeq): array
    {
        return EntryDigest::affected($this->digest->apart($this->slice($firstSeq)[1]->entries)[1]);
    }

    /** Nic, co by tah předběhlo, tu nevzniká. */
    public function overtaken(AssistantTurn $turn): bool
    {
        return false;
    }

    public function proposalSubject(): string
    {
        return ConversationSubject::NAME;
    }

    /**
     * Vstupy rozhovoru po `$afterId` do `$untilId` (včetně) v pořadí `seq`: co napsal řemeslník a výsledky karet, které tah spouštějí.
     *
     * @return Builder<ConversationEntry>
     */
    private function taken(?string $afterId, ?string $untilId): Builder
    {
        $query = ConversationEntry::query()->where(fn (Builder $inputs) => $inputs->whereIn('kind', $this->kinds->writtenBy(EntryAuthor::Tradesman))->orWhere(
            fn (Builder $system) => $system->whereIn('kind', $this->kinds->systemInputs())->whereJsonContains('body', [SystemInput::STARTS_TURN => true]),
        ))->orderBy('seq');
        $this->bound($query, '>', $afterId);
        $this->bound($query, '<=', $untilId);

        return $query;
    }

    /** @param  Builder<ConversationEntry>  $query */
    private function bound(Builder $query, string $operator, ?string $entryId): void
    {
        if ($entryId !== null) {
            $query->where('seq', $operator, ConversationEntry::query()->whereKey(Str::isUuid($entryId) ? $entryId : null)->select('seq'));
        }
    }

    private function kind(ConversationEntry $entry): EntryKind
    {
        return $this->kinds->stored($entry->kind);
    }
}
