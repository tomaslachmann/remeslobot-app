<?php

namespace App\Domain\Assistant\Modes\Tradesman\Writing;

use App\Domain\Assistant\ClaimChecks\ClaimCheck;
use App\Domain\Assistant\ClaimChecks\Facts\TradesmanWords;
use App\Domain\Assistant\Modes\Tradesman\ConversationOwner;
use App\Domain\Assistant\Subjects\Conversation\CardAnswers;
use App\Domain\Assistant\Subjects\Conversation\ConversationTurnSubject;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Tools\DraftCustomerMessage\Dictation\DictationRoom;
use App\Domain\Assistant\Tools\HisWords\HisWordsInTurn;
use App\Domain\Assistant\Tools\ReplyCustomer\Claims\TradesmanSaid\TradesmanSaidClaim;
use App\Domain\Assistant\Tools\ToolRun;
use App\Domain\Conversation\ConversationEntry;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubject;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Answer;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\SpokenAnswerType;
use App\Domain\Rooms\InboundRouting\InboundRoutes;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\UserContext;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Podklad kontroly {@see ClaimCheck::TRADESMAN_SAID}: co řemeslník Báře sám napsal v rozhovoru, ze kterého zákazníkovi píše
 * (`write_customer` i nástroje termínů). Dodává ho server, model žádná id neposílá (#2064 D2; zakladatel 21. 12. 2026: „jo jdi
 * doporucenou cestou“): v živých zkouškách id komolil nebo vynechával a správná zpráva kvůli tomu nevznikla. Oporou jsou
 * i dřívější zprávy téhož rozhovoru (zakladatel 17. 12. 2026: „I dřívější zprávy (Doporučeno)“): „Přijdu k ní zítra v osm.“
 * a pak „Jo, napiš jí to.“ Kód text nečte (ADR 0041), co z nich zprávu dokládá, posoudí kontrola.
 *
 * „Co řemeslník řekl“ má jednu definici pro všechny nástroje (review #2254 S3, S4; rozhodl orchestrátor 23. 12. 2026,
 * zakladatel může změnit):
 * - které záznamy: totéž okno rozhovoru, které dostal tah ({@see ConversationTurnSubject::seenUntil()}: historie před
 *   prvním vstupem a vše po poslední vstup tahu, i odpověď na kartu, která tah nespustila). Co Bára v historii vidí
 *   a smí předat, kontrola dostane; vlastní strop počtu ani stáří tu není;
 * - co z každého: {@see TradesmanSaidClaim::said()} (jeho slova, i ťuknutá odpověď na kartu, a kdy to napsal s kalendářem
 *   dnů, {@see TradesmanWords::week()}). Text Báry je u nich jen jako otázka, na kterou odpovídal; jeho tvrzení to není.
 *   Větu, kterou Bára zapsala jako odpověď na kartu, nese se zněním té karty ({@see self::heardOn()}, #1819): bez něj kontrola
 *   dostala jeho „Ano, dej mu těch 10 %.“ jako odpověď na poslední zprávu Báry o něčem jiném (živé přehrání PR #2361);
 * - koho se týkal ({@see self::CUSTOMER}): zákazník místnosti, ze které to napsal, nebo karty, na kterou odpovídal, a jestli
 *   je to příjemce zprávy. Cena řečená v místnosti Dvořáka tak nepodepře zprávu Novákové (review #2254 S1);
 * - jestli je z tohoto tahu ({@see self::CURRENT}).
 *
 * První podklad je příjemce zprávy ({@see ClaimCheck::RECIPIENT}: jméno a identifikátory zákazníka, jak je o něm Bára dostává z nástrojů,
 * `Person::display_name` a {@see Person::shownIdentifiers()}): jeho slova dokládají tvrzení jen pro toho, o kom mluvil,
 * a kontrola by jinak nepoznala cenu řečenou o jiném (review #2061 S1).
 */
final readonly class TradesmanSaid
{
    /** Pole podkladu: je to vstup tohoto tahu (`true`), nebo dřívější záznam téhož rozhovoru (`false`)? */
    public const string CURRENT = 'current';

    /**
     * Pole podkladu: kterého zákazníka se jeho slova týkala podle místa, kde je řekl (`name`, když ho jde pojmenovat),
     * a jestli je to příjemce zprávy, nebo u slov z tohoto tahu zákazník, za kterého příjemce píše (`is_recipient`, #137). Chybí u slov z jeho
     * rozhovoru bez místnosti a karty zákazníka. Když v nich řemeslník někoho sám označí, platí jeho označení; to čte kontrola, ne kód (review #2254 kolo 2 S1).
     */
    public const string CUSTOMER = 'customer';

    /** Pole podkladu příjemce: jména zákazníků, za které příjemce firmě píše; chybí, když za nikoho. */
    public const string WRITES_FOR = 'writes_for';

    private const string UNNAMED = 'zákazník beze jména';

    public function __construct(private HisWordsInTurn $words, private TradesmanSaidClaim $claim, private DictationRoom $rooms, private ProposalSubjects $subjects, private InboundRoutes $routes, private ProposalTypes $types) {}

    /**
     * Příjemce `$personId` (když ho firma má) a slova řemeslníka z okna rozhovoru, které dostal tah, od nejstarších.
     *
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    public function of(ToolRun $run, ?string $personId): array
    {
        return self::inConversation($run, function () use ($run, $personId): array {
            $current = $this->inputIds($run);
            // Z kontejneru až při čtení: subjekt rozhovoru drží odpovědi na karty a ty registr návrhů (cyklus závislostí).
            $entries = app(ConversationTurnSubject::class)->seenUntil($run->turn->afterInputId, $run->turn->lastInputId);
            $said = $customers = [];
            foreach ($this->supports($entries) as [$entry, $support, $cards]) {
                // Zákazník se v okně opakuje: jednou na kartu a místnost, ne dotazy pro každou zprávu zvlášť (review #2254 L2).
                $room = $this->rooms->of($entry);
                $now = in_array($entry->id, $current, true);
                $about = [];
                foreach ($cards === [] ? [null] : $cards as $card) {
                    $about[] = $customers[($card->id ?? '').'|'.($room ?? '').'|'.($now ? 'now' : '')] ??= $this->customer($card, $room, $personId, $now);
                }
                // Jedna věta ke kartám různých zákazníků („Ano, oběma.“) nepatří prvnímu z nich: čí je, kód neví a pole chybí.
                $customer = count(array_unique($about, SORT_REGULAR)) === 1 ? $about[0] : [];
                $said[] = ['kind' => ClaimCheck::TRADESMAN_SAID, 'content' => [...$support, ...$customer, self::CURRENT => $now]];
            }

            return [...$this->recipient($personId), ...$said];
        });
    }

    /**
     * Jen jeho slova, bez příjemce, pro otázku, která žádnou zprávu neposuzuje: z údaje, čí místnosti nebo karty se týkala
     * ({@see self::CUSTOMER}), zbude jméno zákazníka. `is_recipient` by tu byl vždy `false` a jen mátl (review #2326 kolo 8 S2).
     *
     * @return list<array<string, mixed>>
     */
    public function words(ToolRun $run): array
    {
        $said = array_column(array_filter($this->of($run, null), fn (array $fact): bool => $fact['kind'] === ClaimCheck::TRADESMAN_SAID), 'content');

        return array_map(fn (array $content): array => ! isset($content[self::CUSTOMER]) ? $content
            : [...$content, self::CUSTOMER => data_get($content, self::CUSTOMER.'.name') ?? self::UNNAMED], $said);
    }

    /** Napsal v tomhle tahu něco on? Tah po neprovedené kartě jeho slova nemá. */
    public function spoke(ToolRun $run): bool
    {
        return self::inConversation($run, fn (): bool => $this->supports(array_values(
            ConversationEntry::query()->where('user_id', UserContext::active())->whereKey($this->inputIds($run))->get()->all(),
        )) !== []);
    }

    /** @return list<string> ID vstupů, které tah vzal */
    private function inputIds(ToolRun $run): array
    {
        return array_map(fn (TurnInput $input): string => $input->id, $this->words->inputs($run));
    }

    /**
     * Záznamy z `$entries`, které nesou jeho slova, s oporou ({@see TradesmanSaidClaim::said()}) a kartami, na které odpovídal.
     *
     * @param  list<ConversationEntry>  $entries
     * @return list<array{0: ConversationEntry, 1: array<string, mixed>, 2: list<Proposal>}>
     */
    private function supports(array $entries): array
    {
        $cards = app(CardAnswers::class);
        $proposals = $cards->referenced($entries);
        $answers = $cards->of($entries, $proposals);
        $heard = $this->heardOn($entries);
        $supports = [];
        foreach ($entries as $entry) {
            // Odpověděl-li větou na kartu, odpovídal na její znění, ne na poslední zprávu Báry před svou větou.
            $support = $this->claim->said($entry, $answers[$entry->id] ?? $this->question($heard[$entry->id] ?? []));
            if ($support !== null) {
                $supports[] = [$entry, $support, isset($proposals[$entry->proposal_id ?? '']) ? [$proposals[$entry->proposal_id ?? '']] : $heard[$entry->id] ?? []];
            }
        }

        return $supports;
    }

    /**
     * Karty, na které odpověděl větou, podle ID záznamu, ve kterém ji řekl: zapsala ho odpověď karty ({@see Answer::ENTRY}).
     * Ťuknutí sem nepatří, kartu nese jeho záznam sám (`proposal_id`).
     *
     * @param  list<ConversationEntry>  $entries
     * @return array<string, list<Proposal>>
     */
    private function heardOn(array $entries): array
    {
        $ids = array_map(fn (ConversationEntry $entry): string => $entry->id, $entries);
        $cards = [];
        foreach ($ids === [] ? [] : Proposal::query()->whereIn('answer->'.Answer::ENTRY, $ids)->orderBy('id')->get() as $card) {
            $entryId = $card->answer[Answer::ENTRY] ?? null;
            if (is_string($entryId)) {
                $cards[$entryId][] = $card;
            }
        }

        return $cards;
    }

    /**
     * Znění karet `$cards` jako otázka u jeho záznamu, ve tvaru {@see CardAnswers::of()}; `null`, když žádná znění nemá.
     *
     * @param  list<Proposal>  $cards
     * @return array{in_reply_to: array{question: string}, from: null, said_on_card: null}|null
     */
    private function question(array $cards): ?array
    {
        $questions = array_filter(array_map(function (Proposal $card): ?string {
            $type = $this->types->find($card->type);

            return $this->types->relayedQuestionOf($card) ?? ($type instanceof SpokenAnswerType ? $type->spokenQuestion($card) : null);
        }, $cards));

        return $questions === [] ? null : ['in_reply_to' => ['question' => implode("\n", $questions)], 'from' => null, 'said_on_card' => null];
    }

    /**
     * {@see self::CUSTOMER} jeho slov: zákazník subjektu karty `$card`, na kterou odpovídal ({@see ProposalSubject::customerId()}),
     * jinak zákazník místnosti `$room`, ze které psal ({@see DictationRoom::of()}). Strukturované údaje, text kód nečte. Karta
     * v jeho rozhovoru zákazníka nemá a pole chybí; místnost bez člověka (skryté číslo), ať z ní psal, nebo do ní vede
     * subjekt karty ({@see ProposalSubject::roomIds()}), příjemcem není a jméno nemá (review #2254 L1).
     * U slov z tohoto tahu (`$now`) je příjemcem i kontaktní osoba toho zákazníka ({@see InboundRoutes::customersOf()}, #137):
     * „řekni jí, že přijedu“ z jeho místnosti dokládá zprávu jí a kdo za koho píše, ví jen firma, ne kontrola. Dřívější slova
     * z jeho místnosti (doplatek, cena) patří jen jemu, dokud v nich řemeslník sám neoznačí ji.
     *
     * @return array<string, array{name?: string, is_recipient: bool}>
     */
    private function customer(?Proposal $card, ?string $room, ?string $recipientId, bool $now): array
    {
        $subject = $card === null ? null : $this->subjects->find($card->subject_type);
        try {
            $customerId = $card === null ? null : $subject?->customerId($card->subject_id);
            $customerId ??= $room === null ? null : RoomCustomer::of($room);
        } catch (ModelNotFoundException) {
            $customerId = null;
        }
        $inRoom = $room !== null || ($card !== null && $subject !== null && $subject->roomIds([$card->subject_id]) !== []);
        if ($customerId === null && ! $inRoom) {
            return [];
        }
        $name = $customerId === null ? null : Person::query()->with('identifiers')->find($customerId)?->shownName();

        $isRecipient = $customerId !== null && $recipientId !== null
            && ($customerId === $recipientId || ($now && in_array($customerId, $this->routes->customersOf($recipientId), true)));

        return [self::CUSTOMER => [...($name === null ? [] : ['name' => $name]), 'is_recipient' => $isRecipient]];
    }

    /**
     * Čte ve firmě tahu a v rozhovoru jeho vlastníka.
     *
     * @template T
     *
     * @param  Closure(): T  $read
     * @return T
     */
    private static function inConversation(ToolRun $run, Closure $read): mixed
    {
        return CompanyContext::run($run->turn->companyId, fn () => UserContext::run(ConversationOwner::of($run->turn), $read));
    }

    /**
     * Komu zpráva jde, jak člověka Bára zná z nástrojů (jméno a identifikátory), s rolí zákazníka ({@see ClaimCheck::ROLE}),
     * ať ho kontrola nesplete s řemeslníkem ze `speaks_for`; nic, když ho firma nemá. Když příjemce píše za zákazníky firmy
     * (kontaktní osoba, {@see InboundRoutes::customersOf()}, #137), nese jejich jména ({@see self::WRITES_FOR}, #2311): kdo ke
     * komu patří, ví firma, a kontrola bez toho „napiš jeho ženě“ přiřkla jiné zákaznici, o které byla řeč předtím.
     *
     * @return list<array{kind: string, content: array<string, mixed>}>
     */
    private function recipient(?string $personId): array
    {
        $person = $personId === null ? null : Person::query()->with('identifiers')->find($personId);
        if ($person === null) {
            return [];
        }
        // Seřazená: pořadí z databáze se mezi voláními může měnit a kontrola má dostat pokaždé stejný podklad.
        $customers = Person::query()->with('identifiers')->findMany($this->routes->customersOf($person->id))->map(fn (Person $customer): ?string => $customer->shownName())->filter()->sort()->values()->all();

        return [['kind' => ClaimCheck::RECIPIENT, 'content' => [ClaimCheck::ROLE => ClaimCheck::ROLE_CUSTOMER, 'name' => $person->display_name, 'identifiers' => $person->shownIdentifiers(), ...($customers === [] ? [] : [self::WRITES_FOR => $customers])]]];
    }
}
