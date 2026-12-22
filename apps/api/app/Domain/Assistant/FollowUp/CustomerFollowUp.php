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
use App\Domain\Assistant\Skips\ContactPerson\ContactPersonSkip;
use App\Domain\Assistant\Tools\CloseHandoff\CloseHandoffTool;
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
 */
final readonly class CustomerFollowUp
{
    public const string NOT_A_CUSTOMER = 'Tahle věc se netýká žádného zákazníka, nikomu se nic neposílá.';

    public const string NO_PERSON = 'Tohle se ale zákazník nedozví: v téhle místnosti není konkrétní člověk, kterému bych mohla napsat. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    public const string SILENT = 'Tohle se ale zákazník nedozví: u tohohle zákazníka má řemeslník nastavené, že s ním mluví jen on sám. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    /** Slib při zavření nevznikl a přesný důvod už při obnově tahu neznáme. */
    public const string NOT_RELAYED = 'Tohle se ale zákazník nedozví: teď mu napsat nešlo. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    public const string NO_INPUT = 'Tohle se ale zákazník nedozví: nemám zprávu zákazníka, na kterou bych mohla odpovědět. Řekni to řemeslníkovi po pravdě a ať se zákazníkovi ozve sám.';

    /** Kdo to je, přidá {@see CloseHandoffTool}. TODO(#746): text pro model bez evalu. */
    public const string CONTACT_PERSON = 'Samo se ale nic nepošle: zprávu k téhle věci napsala kontaktní osoba, ne zákazník. Má-li se odpověď dozvědět, napiš jí ji teď přes write_customer s jejím person_id a s id jeho zprávy v tradesman_message_ids. Co a komu jsi napsala, řekni řemeslníkovi až podle výsledku.';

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
     * false), karta s příkazem až po vyřízení, a jen když příkaz prošel (#1073). Jedna definice pro spouštěč navazujícího
     * tahu i pro odpovědi, které tah zákazníka vidí v `in_flight` (#1993).
     */
    public function relaysNow(Proposal $proposal, bool $settled): bool
    {
        return $this->relayed->toCustomer($proposal) && $this->waitsForCommand($proposal) === $settled
            && (! $settled || $proposal->outcome === SettlementOutcome::Answered);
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

    /** Proč navazující tah nevznikne (věta pro Báru, aby to řemeslníkovi řekla po pravdě); `null` = vznikne. */
    public function obstacle(Proposal $proposal, AssistantMode $mode): ?string
    {
        $room = $this->room($proposal);

        if ($room === null) {
            return self::NOT_A_CUSTOMER;
        }
        if (RoomCustomer::of($room) === null) {
            return self::NO_PERSON;
        }
        if (! RoomCustomer::reachable($room)) {
            return self::SILENT;
        }

        if ($this->input($room, $proposal, $mode) === null) {
            return self::NO_INPUT;
        }

        return $this->contactAuthor($proposal) === null ? null : self::CONTACT_PERSON;
    }

    /**
     * Kontaktní osoba, která napsala zprávu, na kterou by navazující tah odpovídal; `null`, když ji napsal člověk místnosti
     * nebo autora nemá. Navazující tah jí neodpoví, má rozsah zákazníka ({@see ContactPersonSkip}, #137): řemeslníkova slova
     * jí Bára napíše z rozhovoru s ním nástrojem `write_customer`.
     */
    public function contactAuthor(Proposal $proposal): ?Person
    {
        $message = $this->customerMessage($proposal);
        $author = $message?->author_person_id;

        return $message === null || $author === null || $author === RoomCustomer::of($message->room_id) ? null : Person::query()->with('identifiers')->find($author);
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

            return $proposal === null ? [null, null] : [$this->inputs($proposal), $this->obstacle($proposal, $mode)];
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
