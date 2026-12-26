<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Actions\Rejection;
use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurns;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\FallbackReason;
use App\Domain\Assistant\Internal\TurnFollowUps;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Events\CueSubject;
use App\Domain\People\Person;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\RelayedAnswers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\RelayedAnswerType;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;

/**
 * Navazující tah (CONTEXT: Navazující tah; #731, zakladatel 8. 11. 2026: „Bára mu odpoví (Recommended)“;
 * #810 a #827, zakladatel 9. 11. 2026: „Bára to předá sama (Recommended)“ u odpovědi na kartě, tlačítkem
 * i vlastními slovy):
 * zákazník dostane jeden nový tah, jehož vstupem je to, co řemeslník řekl. Starý tah se nevrací: vyřízené
 * zprávy jsou jen historie, kurzor vstupů se neposouvá a nové zprávy zákazníka jdou běžnou cestou.
 *
 * Tahle třída rozhoduje, jestli a kde tah vznikne; co tah dostane, je ve zdroji tahu (`Sources/FollowUp`).
 * Čte ve firmě z `CompanyContext::run()` volajícího, kromě metod s firmou v parametru.
 *
 * @phpstan-type Blocked array{text: string, always: bool, written: list<RoomMessage>}
 */
final readonly class CustomerFollowUp
{
    public const string NOT_A_CUSTOMER = 'Tahle věc se netýká žádného zákazníka, nikomu se nic neposílá.';

    public const string NO_PERSON = 'Tohle se ale zákazník nedozví: v téhle místnosti není konkrétní člověk, kterému bych mohla napsat. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    public const string SILENT = 'Tohle se ale zákazník nedozví: u tohohle zákazníka má řemeslník nastavené, že s ním mluví jen on sám. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    /** Slib při zavření nevznikl a přesný důvod už při obnově tahu neznáme. */
    public const string NOT_RELAYED = 'Tohle se ale zákazník nedozví: teď mu napsat nešlo. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    public const string NO_INPUT = 'Tohle se ale zákazník nedozví: nemám zprávu zákazníka, na kterou bych mohla odpovědět. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    /** Kdo to je, přidá `CloseHandoffTool`. TODO(#746): text pro model bez evalu, stejně jako dva další. */
    public const string CONTACT_PERSON = 'Nikomu se ale nic samo nepošle: k téhle věci psala kontaktní osoba, ne zákazník.';

    /** Psali oba: odpověď jednomu by dotaz druhého zahodila, takže se samo neposílá nic. */
    public const string BOTH_WROTE = 'Nikomu se ale nic samo nepošle: k téhle věci psal zákazník i kontaktní osoba, každý svou zprávu, a odpověď čekají oba.';

    /** Tichý zákazník a psala i kontaktní osoba: režim platí i pro ni (#137). */
    public const string SILENT_CONTACT = 'Nikdo se to ale nedozví: u tohohle zákazníka má řemeslník nastavené, že s ním mluví jen on sám, a platí to i pro kontaktní osobu, která k téhle věci psala. Řekni mu to po pravdě a že to necháváš na něm.';

    public function __construct(
        private TurnJournal $journal,
        private TurnFollowUps $followUps,
        private RoomTimeline $timeline,
        private ProposalSubjects $subjects,
        private TurnModes $modes,
        private ProposalTypes $types,
        private RelayedAnswers $relayed,
    ) {}

    /**
     * Předává karta odpověď zákazníkovi a je na to teď ta správná chvíle: karta bez příkazu hned po odpovědi (`$settled`
     * false), karta s příkazem až po vyřízení, a jen když příkaz prošel (#1073). Nikdy, když zprávu zákazníkovi nese karta,
     * která z odpovědi vznikla ({@see RelayedAnswers::sentByCard()}, #1819; po slevě ťuknutím i větou). Jedna definice pro spouštěč navazujícího tahu, pro odpovědi,
     * které tah zákazníka vidí v `in_flight` (#1993), i pro to, co zastaví jinou zprávu zákazníkovi ({@see AnswerRelay}).
     */
    public function relaysNow(Proposal $proposal, bool $settled): bool
    {
        // Odpověď na kartu vymazaného člověka (#296) se nepředává: nevznikne tah ani hlášení o nepředané odpovědi.
        return ! $proposal->erased() && $this->relayed->toCustomer($proposal) && $this->waitsForCommand($proposal) === $settled
            && (! $settled || $proposal->outcome === SettlementOutcome::Answered) && ! $this->relayed->sentByCard($proposal);
    }

    /**
     * Na co se Bára řemeslníka zeptala, jak to říká obsah karty ({@see RelayedAnswerType::relayedQuestion()}); předání ani
     * jiný druh návrhu svou otázku nemá.
     */
    public function question(?Proposal $proposal): ?string
    {
        $type = $this->types->find($proposal->type ?? '');

        return $proposal !== null && $type instanceof RelayedAnswerType ? $type->relayedQuestion($proposal) : null;
    }

    /**
     * Provede odpověď na kartě příkaz (potvrzený jiný čas podržení, #1073)? Pak tah smí vzniknout až po jeho
     * úspěšném provedení, ať Bára zákazníkovi neřekne nic, co neprošlo. Karta, jejíž vyřízení nejde přečíst,
     * příkaz nemá.
     */
    public function waitsForCommand(Proposal $proposal): bool
    {
        try {
            return $this->types->find($proposal->type)?->settle($proposal)->command !== null;
        } catch (Rejection) {
            return false;
        }
    }

    /** Aktuální místnost zákazníka návrhu (i po přesměrování); `null` = návrh žádného zákazníka nemá. */
    public function room(Proposal $proposal): ?string
    {
        $cue = $this->subjects->find($proposal->subject_type)?->cueSubject($proposal->subject_id);

        return $cue?->type === CueSubject::ROOM ? $cue->id : null;
    }

    /** Jméno zákazníka návrhu; `null` = návrh zákazníka nemá, nebo o něm jméno nevíme. */
    public function customerName(Proposal $proposal): ?string
    {
        $room = $this->room($proposal);
        $personId = $room === null ? null : RoomCustomer::of($room);

        return $personId === null ? null : Person::query()->find($personId)?->display_name;
    }

    /**
     * Jména těch, kdo k návrhu psali, když mezi nimi je kontaktní osoba (#137), zákazník první; jinak prázdné.
     *
     * @return list<string>
     */
    public function writerNames(Proposal $proposal, AssistantMode $mode): array
    {
        $room = $this->room($proposal);
        $customer = $room === null ? null : RoomCustomer::of($room);
        $authors = $room === null ? [] : array_unique(array_map(fn (RoomMessage $message): ?string => $message->author_person_id ?? $customer, $this->written($room, $proposal, $mode)));
        $contacts = array_values(array_diff(array_filter($authors), [$customer]));
        if ($contacts === []) {
            return [];
        }
        $names = Person::query()->with('identifiers')->whereIn('id', $contacts)->orderBy('id')->get()->map(fn (Person $person): string => $person->shownName() ?? 'Kontaktní osoba')->all();

        return [...(in_array($customer, $authors, true) ? [$this->customerName($proposal) ?? 'Zákazník'] : []), ...array_values($names)];
    }

    /** Proč navazující tah nevznikne (věta pro Báru, aby to řemeslníkovi řekla po pravdě); `null` = vznikne. */
    public function obstacle(Proposal $proposal, AssistantMode $mode): ?string
    {
        return $this->blocked($proposal, $mode)['text'] ?? null;
    }

    /**
     * Překážka navazujícího tahu, nebo `null`, když vznikne: `text` pro Báru, `always` (řekne se, i když řemeslník nic posílat
     * nechce) a `written`, zprávy k věci, když mezi nimi je zpráva kontaktní osoby: komu pak odpověď patří, kód neurčí.
     * Navazující tah má rozsah zákazníka a kontaktní osobě neodpoví (`ContactPersonSkip`, #137), ani když psala jen jednu
     * zprávu dávky; řemeslníkova slova jí i jemu Bára napíše z rozhovoru s ním nástrojem `write_customer`.
     *
     * @return Blocked|null
     */
    public function blocked(Proposal $proposal, AssistantMode $mode): ?array
    {
        $room = $this->room($proposal);

        if ($room === null) {
            return ['text' => self::NOT_A_CUSTOMER, 'always' => true, 'written' => []];
        }
        $customer = RoomCustomer::of($room);
        if ($customer === null) {
            return ['text' => self::NO_PERSON, 'always' => false, 'written' => []];
        }
        $written = $this->written($room, $proposal, $mode);
        $contacts = array_filter($written, fn (RoomMessage $message): bool => ! in_array($message->author_person_id, [null, $customer], true));
        if (! RoomCustomer::reachable($room)) {
            return ['text' => $contacts === [] ? self::SILENT : self::SILENT_CONTACT, 'always' => false, 'written' => []];
        }
        if ($this->input($room, $proposal, $mode) === null) {
            return ['text' => self::NO_INPUT, 'always' => false, 'written' => []];
        }

        return $contacts === [] ? null : ['text' => count($contacts) === count($written) ? self::CONTACT_PERSON : self::BOTH_WROTE, 'always' => false, 'written' => $written];
    }

    /**
     * Zprávy místnosti `$roomId`, kvůli kterým návrh vznikl: celá dávka tahu, ne jen poslední, na kterou odkazuje.
     *
     * @return list<RoomMessage>
     */
    private function written(string $roomId, Proposal $proposal, AssistantMode $mode): array
    {
        $inputs = $this->inputs($proposal);

        return $inputs === null ? [] : $this->timeline->inbound(RoomRedirect::resolve($roomId)->id, $this->modes->of($mode)->sources(), $inputs['after'], $inputs['last']);
    }

    /** Místnost, ve které je zákazník návrhu právě teď; `null` = návrh zmizel, nebo žádného zákazníka nemá. */
    public function roomNow(string $companyId, string $proposalId): ?string
    {
        return CompanyContext::run($companyId, function () use ($proposalId): ?string {
            $proposal = Proposal::query()->find($proposalId);

            return $proposal === null ? null : $this->room($proposal);
        });
    }

    /**
     * Založí tah k návrhu `$proposalId` nad místností `$roomId` (subjekt `$subjectType`). `false` = teď to nejde,
     * v místnosti běží jiný tah a job to zkusí znovu. Tah vznikne nejvýš jeden. Když mezitím odpadl důvod
     * ({@see self::obstacle()}) nebo se job vzdal (`$giveUp`), tah se hned ukončí zálohou bez modelu: Bára
     * řemeslníkovi slíbila, že to předá, a teď se musí dozvědět, že se to zákazník nedozví.
     *
     * TurnContext a AssistantTurns se berou až tady: drží katalog nástrojů a v něm je nástroj, který tuhle třídu potřebuje.
     */
    public function start(string $companyId, AssistantMode $mode, string $subjectType, string $roomId, string $proposalId, bool $giveUp = false): bool
    {
        if ($this->followUps->exists($companyId, $proposalId)) {
            return true;
        }
        if ($this->journal->running($companyId, $subjectType, $roomId) !== null) {
            return false;
        }
        [$inputs, $obstacle] = CompanyContext::run($companyId, function () use ($proposalId, $mode): array {
            $proposal = Proposal::query()->find($proposalId);

            // Karta vymazaného (#298) už nic nespouští ({@see Proposal::erased()}): tah nad jeho místností nevznikne.
            return $proposal === null || $proposal->erased() ? [null, null] : [$this->inputs($proposal), $this->obstacle($proposal, $mode)];
        });

        if ($inputs === null) {
            Log::warning('Navazující tah nevznikl, návrh ani zpráva k němu nejsou.', ['company_id' => $companyId, 'proposal_id' => $proposalId, 'room_id' => $roomId]);

            return true;
        }
        $turn = $this->followUps->start(
            $companyId, $mode, $subjectType, $roomId, $inputs['after'], $inputs['last'],
            app(TurnContext::class)->agentVersion($mode), $proposalId,
        );

        if ($turn === null) {
            return false;
        }
        if ($obstacle !== null || $giveUp) {
            app(AssistantTurns::class)->abandon($companyId, $subjectType, $roomId, $mode, $turn->id, $this->journal->attempts($turn), FallbackReason::NotStarted);
        }

        return true;
    }

    /**
     * Zpráva zákazníka, kvůli které návrh vznikl, v aktuální místnosti zákazníka návrhu (po přesměrování se s ní
     * přesunula); `null`, když návrh zákazníka nemá nebo zpráva zmizela. Postřehy ve složce (#1216) ji ukážou u předané
     * otázky.
     */
    public function customerMessage(Proposal $proposal): ?RoomMessage
    {
        $room = $this->room($proposal);

        return $room === null ? null : $this->inputIn($room, $proposal);
    }

    /**
     * Zpráva zákazníka, na kterou Bára odpoví: ta, kvůli které předání vzniklo, v místnosti `$roomId`
     * (po přesměrování se s ní přesunula). `null`, když zmizela nebo přišla kanálem, kterým tah neodpovídá.
     */
    private function input(string $roomId, Proposal $proposal, AssistantMode $mode): ?RoomMessage
    {
        $input = $this->inputIn($roomId, $proposal);

        return $input !== null && in_array($input->channel, $this->modes->of($mode)->sources(), true) ? $input : null;
    }

    /** Zpráva zákazníka, kvůli které návrh vznikl, v místnosti `$roomId` i po přesměrování; `null`, když zmizela. */
    private function inputIn(string $roomId, Proposal $proposal): ?RoomMessage
    {
        $id = $this->inputs($proposal)['last'] ?? null;

        return $id === null ? null : $this->timeline->replyInput(RoomRedirect::resolve($roomId)->id, $id);
    }

    /**
     * Zprávy zákazníka, kvůli kterým návrh vznikl: předání je nese v obsahu, otázka z `ask_tradesman` ne
     * a má je tah, který ji položil (#810; obsah zůstává, je podepsaný `payload_hash` i u starších karet).
     *
     * @return array{after: ?string, last: string}|null
     */
    private function inputs(Proposal $proposal): ?array
    {
        $last = $proposal->payload['last_input_id'] ?? null;

        if (! is_string($last)) {
            return $proposal->turn_id === null ? null : $this->followUps->inputsOf($proposal->turn_id);
        }
        $after = $proposal->payload['after_input_id'] ?? null;

        return ['after' => is_string($after) ? $after : null, 'last' => $last];
    }
}
