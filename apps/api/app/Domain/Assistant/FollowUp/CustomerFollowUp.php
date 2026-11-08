<?php

namespace App\Domain\Assistant\FollowUp;

use App\Domain\Assistant\AssistantMode;
use App\Domain\Assistant\AssistantTurn;
use App\Domain\Assistant\Context\TurnContext;
use App\Domain\Assistant\Internal\TurnJournal;
use App\Domain\Assistant\Modes\TurnModes;
use App\Domain\Assistant\Subjects\TurnInput;
use App\Domain\Assistant\Subjects\TurnInputs;
use App\Domain\Events\CueSubject;
use App\Domain\People\Person;
use App\Domain\People\ReplyMode;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;

/**
 * Navazující tah (CONTEXT: Navazující tah; #731, zakladatel 8. 11. 2026: „Bára mu odpoví (Recommended)“):
 * zákazník dostane jeden nový tah, jehož vstupem je to, co řemeslník řekl. Starý tah se nevrací: vyřízené
 * zprávy jsou jen historie, kurzor vstupů se neposouvá a nové zprávy zákazníka jdou běžnou cestou.
 *
 * Tah je vázaný na jeden návrh, takže dostane jen slova z něj, ne odpovědi z jiných karet. Kdy tah vznikne,
 * rozhoduje konzument událostí v modulu místnosti. Čte ve firmě z `CompanyContext::run()` volajícího, kromě {@see self::start()}
 * a {@see self::words()}, které mají firmu z parametru.
 */
final readonly class CustomerFollowUp
{
    public const string NOT_A_CUSTOMER = 'Tahle věc se netýká žádného zákazníka, nikomu se nic neposílá.';

    public const string NO_PERSON = 'Tohle se ale zákazník nedozví: v téhle místnosti není konkrétní člověk, kterému bych mohla napsat. Řekni to řemeslníkovi po pravdě a ať se ozve sám.';

    public const string SILENT = 'Tohle se ale zákazník nedozví: u něj má řemeslník nastavené, že mluví jen on. Řekni mu to po pravdě a ať se mu ozve sám.';

    public const string NO_INPUT = 'Tohle se ale zákazník nedozví: nemám zprávu, na kterou bych mu mohla odpovědět. Řekni to řemeslníkovi po pravdě a ať se ozve sám.';

    public function __construct(
        private TurnJournal $journal,
        private RoomTimeline $timeline,
        private ProposalSubjects $subjects,
        private TurnModes $modes,
    ) {}

    /** Aktuální místnost zákazníka návrhu (i po přesměrování); `null` = návrh žádného zákazníka nemá. */
    public function room(Proposal $proposal): ?string
    {
        $cue = $this->subjects->find($proposal->subject_type)?->cueSubject($proposal->subject_id);

        return $cue?->type === CueSubject::ROOM ? $cue->id : null;
    }

    /** Smí text modelu do místnosti: má člověka a není v režimu „mluvím jen já“ (invariant §1.3). */
    public function reachable(string $roomId): bool
    {
        $personId = RoomCustomer::of($roomId);

        return $personId !== null && Person::query()->findOrFail($personId)->reply_mode !== ReplyMode::Silent;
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
        if (! $this->reachable($room)) {
            return self::SILENT;
        }

        return $this->input($room, $proposal, $mode) === null ? self::NO_INPUT : null;
    }

    /**
     * Založí tah k návrhu `$proposalId` nad místností `$roomId` (subjekt `$subjectType`). `false` = teď to nejde, na místnosti
     * běží jiný tah a job to zkusí znovu. Tah vznikne nejvýš jeden; když mezitím odpadl důvod
     * ({@see self::obstacle()}), nevznikne vůbec a zkoušet to dál nemá smysl.
     *
     * TurnContext se bere až tady: kontext drží katalog nástrojů a v něm je nástroj, který tuhle třídu potřebuje.
     */
    public function start(string $companyId, AssistantMode $mode, string $subjectType, string $roomId, string $proposalId): bool
    {
        if ($this->journal->running($companyId, $subjectType, $roomId) !== null) {
            return false;
        }
        if ($this->journal->followedUp($companyId, $proposalId)) {
            return true;
        }
        [$proposal, $input] = CompanyContext::run($companyId, function () use ($proposalId, $roomId, $mode): array {
            $proposal = Proposal::query()->find($proposalId);

            return [$proposal, $proposal !== null && $this->obstacle($proposal, $mode) === null ? $this->input($roomId, $proposal, $mode) : null];
        });
        if ($proposal === null || $input === null) {
            Log::warning('Navazující tah nevznikl, důvod mezitím odpadl.', ['company_id' => $companyId, 'proposal_id' => $proposalId, 'room_id' => $roomId]);

            return true;
        }
        $after = $proposal->payload['after_input_id'] ?? null;

        return $this->journal->startFollowUp(
            $companyId, $mode, $subjectType, $roomId, is_string($after) ? $after : null, $input->id,
            app(TurnContext::class)->agentVersion($mode), $proposalId,
        ) !== null;
    }

    /**
     * Vstupy navazujícího tahu: jen slova řemeslníka, odpovídá se tam, kde se zákazník ptal.
     * `null` = běžný tah; prázdné = slova nebo zpráva zmizely (výmaz) a tah skončí zálohou.
     */
    public function inputs(AssistantTurn $turn): ?TurnInputs
    {
        $proposalId = $this->journal->followUpOf($turn);
        if ($proposalId === null) {
            return null;
        }
        $proposal = Proposal::query()->find($proposalId);
        $said = $proposal?->answer['text'] ?? null;
        $channel = RoomMessage::query()->whereKey($turn->lastInputId)->value('channel');

        return is_string($said) && is_string($channel)
            ? new TurnInputs([new TurnInput($turn->lastInputId, $channel, $said, $proposal->answered_at ?? CarbonImmutable::now(), from: TurnInput::FROM_TRADESMAN)], RoomCustomer::of($turn->subjectId))
            : new TurnInputs([], null);
    }

    /** Co řemeslník řekl a tenhle tah to má předat; `null` = běžný tah, nebo slova zmizela. */
    public function words(AssistantTurn $turn): ?string
    {
        $proposalId = $this->journal->followUpOf($turn);
        if ($proposalId === null) {
            return null;
        }
        $said = CompanyContext::run($turn->companyId, fn () => Proposal::query()->find($proposalId)?->answer['text'] ?? null);

        return is_string($said) ? $said : null;
    }

    /**
     * Zpráva zákazníka, na kterou Bára odpoví: ta, kvůli které předání vzniklo, v místnosti `$roomId`
     * (po přesměrování se s ní přesunula). `null`, když zmizela nebo přišla kanálem, kterým tah neodpovídá.
     */
    private function input(string $roomId, Proposal $proposal, AssistantMode $mode): ?RoomMessage
    {
        $id = $proposal->payload['last_input_id'] ?? null;
        $input = is_string($id) ? $this->timeline->replyInput(RoomRedirect::resolve($roomId)->id, $id) : null;

        return $input !== null && in_array($input->channel, $this->modes->of($mode)->sources(), true) ? $input : null;
    }
}
