<?php

namespace App\Domain\Proposals;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Person;
use App\Domain\Proposals\Actions\AnswerProposal;
use App\Domain\Proposals\Actions\AnswerSignedProposal;
use App\Domain\Proposals\Actions\ConfirmCancel;
use App\Domain\Proposals\Actions\RaiseProposal;
use App\Domain\Proposals\Actions\SupersedeProposal;
use App\Domain\Proposals\Actions\WithdrawProposal;
use App\Domain\Proposals\Internal\StoredProposals;
use App\Domain\Proposals\Internal\VisibleProposals;
use App\Domain\Proposals\Subjects\ProposalSubjects;
use App\Domain\Proposals\Types\Approval\Agreements\AgreementChoice;
use App\Domain\Proposals\Types\ProposalTypes;
use App\Domain\Proposals\Types\ShowsAgreements;
use App\Domain\Rooms\CustomerMessages\CustomerMessage;
use App\Domain\Rooms\CustomerMessages\CustomerMessages;
use App\Domain\Rooms\RoomCustomer;
use App\Domain\Rules\AgreementsChanged;
use App\Domain\Rules\Preview\CrossingDecision;
use App\Support\Time\LocalDate;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Str;

/**
 * Návrhy parťáka (CONTEXT: Návrh): vznik, odpověď, stažení a potvrzení zrušení, každé jako příkaz přes
 * `Actions::run` s klíčem idempotence. Po rozhodnutí návrh vyřídí exekutor
 * (`Execution\ProposalExecutor`) z logu událostí, ne volající.
 *
 * @phpstan-import-type View from AgreementChoice
 */
final readonly class Proposals
{
    public function __construct(private Actions $actions, private ProposalTypes $types, private ProposalSubjects $subjects, private ProposalAppointments $appointments, private CustomerMessages $customerMessages, private StoredProposals $stored, private TurnCardCap $cards, private VisibleProposals $visible) {}

    /**
     * Klíč příkazu je klíč návrhu: opakování vrátí uložený výsledek, druhý návrh nevznikne. Karta nad denním stropem
     * z myšlení se nezaloží a věc dostane večerní porada ({@see TurnCardCap::overflow()}, #248).
     */
    public function raise(Actor $actor, RaiseProposal $proposal): Result
    {
        $result = $this->actions->run($actor, $proposal, $proposal->idempotencyKey);
        if ($proposal->turnId !== null && $result->rejectionCode('') === TurnCardCap::CODE) {
            $this->cards->overflow($actor, $proposal->turnId);
        }

        return $result;
    }

    public function supersede(Actor $actor, string $predecessorId, RaiseProposal $replacement): Result
    {
        return $this->actions->run($actor, new SupersedeProposal($predecessorId, $replacement), $replacement->idempotencyKey);
    }

    /**
     * Odpověď řemeslníka; klíč idempotence nese požadavek z telefonu (ADR 0043). Souhlas
     * s návrhem, který vyžaduje podpis, musí nést podpis zařízení.
     *
     * @param  array<string, mixed>  $answer
     */
    public function answer(Actor $actor, string $proposalId, array $answer, string $idempotencyKey, ?DeviceSignature $signed = null): Result
    {
        return $signed === null
            ? $this->actions->run($actor, new AnswerProposal($proposalId, $answer), $idempotencyKey)
            : $this->actions->run($actor, new AnswerSignedProposal($proposalId, $answer, $signed->payloadHash), $idempotencyKey, $signed->signature);
    }

    /** Parťák stáhne čekající návrh. */
    public function withdraw(Actor $actor, string $proposalId, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, new WithdrawProposal($proposalId), $idempotencyKey);
    }

    /** Řemeslník potvrdí nabídnuté zrušení schválení; klíč nese požadavek z telefonu. */
    public function confirmCancel(Actor $actor, string $proposalId, string $idempotencyKey): Result
    {
        return $this->actions->run($actor, new ConfirmCancel($proposalId), $idempotencyKey);
    }

    /**
     * Otevřené návrhy firmy z kontextu, na kterých něco visí: čekají na rozhodnutí řemeslníka, bez oznámení, která jen
     * informují ({@see VisibleProposals::open()}). Počty „čeká na tebe“, čekající karty v kontextu Báry i připomínky
     * vycházejí z tohoto výběru; stejný výběr (bez oznámení) má výpis návrhů v API (#170).
     *
     * @return Builder<Proposal>
     */
    public function open(): Builder
    {
        return $this->visible->open();
    }

    /**
     * Karta dohod otevřeného návrhu po výběru a odpovědích, které řemeslník ještě neodeslal ({@see ShowsAgreements}). Ve firmě z kontextu.
     *
     * @param  list<int>|null  $chosen
     * @param  list<CrossingDecision>  $decisions
     * @return View
     *
     * @throws Rejection `rule_crossing_changed` kartu dnes složit nejde, nebo žádné dohody nenese
     * @throws ModelNotFoundException návrh nečeká
     */
    public function agreements(string $proposalId, ?array $chosen, array $decisions): array
    {
        $proposal = $this->open()->findOrFail($proposalId);
        $type = $this->types->get($proposal->type);
        if (! $type instanceof ShowsAgreements) {
            throw (new ModelNotFoundException)->setModel(Proposal::class, [$proposalId]);
        }

        return $type->agreements($proposal, $chosen, $decisions) ?? throw app(AgreementsChanged::class)->rejection('neuložila', 'neuložil');
    }

    /** @return Builder<Proposal> čekající věci i čerstvá oznámení ({@see Listing}, #1822) */
    public function pending(): Builder
    {
        return $this->visible->pending();
    }

    /** @return Builder<Proposal> čerstvá oznámení, která jen informují ({@see Listing::freshSince()}) */
    public function notices(): Builder
    {
        return $this->visible->informing();
    }

    /**
     * Otázky, které ve dni `$date` firmy z kontextu nahradily jinou (CONTEXT: Nahrazení otázky), od nejstarší, z výběru
     * {@see open()} bez ohledu na stav: stopa zůstane i po odpovědi na nástupce. Nástupce má subjekt předchůdce
     * ({@see SupersedeProposal}), kdo ho vidí, viděl i nahrazenou otázku; den nahrazení je den vzniku nástupce. TODO(#596): role.
     *
     * @return list<Proposal>
     */
    public function replacementsOn(LocalDate $date): array
    {
        $day = Company::current()->timezone->days($date, $date);

        return array_values($this->visible->visible()->whereNotNull('supersedes_id')
            ->where('created_at', '>=', $day->start)->where('created_at', '<', $day->end)
            ->orderBy('created_at')->orderBy('id')->get()->all());
    }

    /** @return list<Proposal> karty, které ve dni `$date` vyřídil člen `$userId` ({@see VisibleProposals::decidedOn()}) */
    public function decidedOn(LocalDate $date, string $userId): array
    {
        return $this->visible->decidedOn($date, $userId);
    }

    /**
     * Otevřený nástupce, který staženou otázku `$id` nahradil (CONTEXT: Nahrazení otázky, #221), ve firmě
     * z kontextu a jen ze stejného výběru jako {@see open()}; `null`, když nahrazená není nebo nástupce už
     * nečeká.
     */
    public function openReplacement(string $id): ?string
    {
        $latest = $this->visible->visible()->whereKey($id)->where('status', ProposalStatus::Withdrawn)->first()?->latestSuccessorId();

        return $latest !== null && $this->open()->whereKey($latest)->exists() ? $latest : null;
    }

    /**
     * Je ve firmě z kontextu návrh typu `$type`, jehož obsah obsahuje `$payload` (třeba otázka
     * `{"kind": "weekend_reminders"}`), a není vyřízený: je otevřený, nebo na něj řemeslník odpověděl a odpověď se ještě
     * neprovedla (`settled_at`)? Pro moduly, které se na totéž ptají jednou na firmu (review #186, kolo 6); jestli už
     * odpověď platí, ví to, co z ní vzniklo (dohoda), ne návrh.
     *
     * @param  array<string, mixed>  $payload
     */
    public function unsettled(string $type, array $payload): bool
    {
        return $this->withPayload($type, $payload)
            ->where(fn (Builder $query) => $query->whereIn('status', ProposalStatus::open())
                ->orWhere(fn (Builder $query) => $query->where('status', ProposalStatus::Answered)->whereNull('settled_at')))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return Builder<Proposal>
     */
    private function withPayload(string $type, array $payload): Builder
    {
        return Proposal::query()->where('type', $type)->whereRaw('payload @> ?::jsonb', [json_encode($payload, JSON_THROW_ON_ERROR)]);
    }

    /** Kdy řemeslník na návrh `$proposalId` odpověděl; `null`, když návrh není nebo odpověď nemá. */
    public function answeredAt(string $proposalId): ?CarbonImmutable
    {
        return Str::isUuid($proposalId) ? Proposal::query()->whereKey($proposalId)->first()?->answered_at : null;
    }

    /**
     * Vstup odloženého příkazu `$command` ze schváleného návrhu `$proposalId` typu `$proposalType`
     * k subjektu, nebo `null` (návrh není, není schválený, je jiného typu nebo žádá jiný příkaz či subjekt). Pro obranu do hloubky
     * v akcích jiných modulů, které smí běžet jen po souhlasu; tvar návrhu zná jen jeho typ.
     *
     * @return array<string, mixed>|null
     *
     * @throws Rejection
     */
    public function approvedInput(string $proposalId, string $subjectType, string $subjectId, string $command, string $proposalType): ?array
    {
        $proposal = Str::isUuid($proposalId) ? Proposal::query()->whereKey($proposalId)->first() : null;

        if ($proposal === null || $proposal->status !== ProposalStatus::Answered || $proposal->type !== $proposalType || $proposal->subject_type !== $subjectType || $proposal->subject_id !== $subjectId) {
            return null;
        }
        // Vyřízení zná tvar návrhu svého typu: příkaz vrátí jen u souhlasu.
        $call = $this->types->get($proposal->type)->settle($proposal)->command;

        return $call?->name === $command ? $call->input : null;
    }

    /**
     * Otevřené návrhy firmy z kontextu ({@see open()}) pro výpis v aplikaci (#170), od nejstaršího,
     * každý s odpověďmi, které nabízí jeho druh, s termíny, na které odkazuje (#614), a s tím, kdo a
     * co chtěl (#645), s místností zákazníka a jejím člověkem (#547). Termíny, zprávy, místnosti i lidé se
     * čtou najednou pro celý výpis; termín, který ve firmě není, v seznamu návrhu chybí. S `$latest` jen tolik nejnovějších, pořád od nejstaršího (kontext tahu, #644). S `$kinds` jen návrhy těch druhů ({@see ProposalTypes::kindOf()}), ostatní se ani nedočítají (oddíl Dohody, #295); druh se vybírá až po `$latest`, takže s oběma je to „z posledních `$latest` ty z `$kinds`“, ne posledních `$latest` toho druhu.
     *
     * TODO(#596): po zavedení rolí omezit výpis návrhů včetně `appointments`, zprávy zákazníka, `customer` a `room_id`; člen vidí jen své zakázky.
     *
     * `$listing` říká, zda i oznámení, která jen informují ({@see Types\InformsOnly}, #1822): výchozí `Waiting` je nebere
     * (kontext tahu, počty), `Everything` je bere (výpis v aplikaci jako zprávu bez tlačítka, push, soudce evalů).
     *
     * @param  list<string>|null  $kinds
     * @return list<OpenProposal>
     */
    public function waiting(?int $latest = null, ?array $kinds = null, Listing $listing = Listing::Waiting): array
    {
        $listed = $listing->query($this->visible);
        $proposals = $latest === null
            ? array_values($listed->orderBy('created_at')->orderBy('id')->get()->all())
            : array_reverse(array_values($listed->orderByDesc('created_at')->orderByDesc('id')->limit($latest)->get()->all()));
        $proposals = $kinds === null ? $proposals : array_values(array_filter($proposals, fn (Proposal $proposal) => in_array($this->types->kindOf($proposal), $kinds, true)));
        $stored = $this->stored->readAll($proposals); // návrh s neplatným obsahem chybí ({@see StoredProposals})
        $proposals = array_values(array_filter($proposals, fn (Proposal $proposal) => isset($stored[$proposal->id])));
        $stored = array_map(fn (Proposal $proposal) => $stored[$proposal->id], $proposals);
        $appointments = $this->appointments->read(array_column($stored, 'appointment_ids'));
        $messages = $this->customerMessagesOf($proposals);
        $rooms = $this->customerRoomsOf($proposals);

        return array_map(fn (Proposal $proposal, array $read, array $listed) => new OpenProposal(
            $proposal,
            $read['options'],
            $listed,
            $messages[$proposal->id] ?? null,
            $rooms[$proposal->id]['room_id'] ?? null,
            $rooms[$proposal->id]['customer'] ?? null,
        ), $proposals, $stored, $appointments);
    }

    /**
     * Místnost zákazníka a její člověk u návrhů `$proposals`: kterou místnost má subjekt, říká
     * jeho modul, jeden dotaz na druh subjektu. Pro výpis karet a výtah historie rozhovoru (#805).
     *
     * @param  list<Proposal>  $proposals
     * @return array<string, array{room_id: string, customer: Person|null}> podle ID návrhu; návrh bez místnosti chybí
     */
    public function customerRoomsOf(array $proposals): array
    {
        $subjectIds = [];
        foreach ($proposals as $proposal) {
            $subjectIds[$proposal->subject_type][$proposal->subject_id] = $proposal->subject_id;
        }
        $ofSubjects = [];
        foreach ($subjectIds as $type => $ids) {
            $ofSubjects[$type] = $this->subjects->get($type)->roomIds(array_values($ids));
        }
        $roomIds = [];
        foreach ($proposals as $proposal) {
            $roomId = $ofSubjects[$proposal->subject_type][$proposal->subject_id] ?? null;
            if ($roomId !== null) {
                $roomIds[$proposal->id] = $roomId;
            }
        }
        $rooms = RoomCustomer::ofRooms(array_values(array_unique($roomIds)));

        return array_filter(array_map(fn (string $roomId) => $rooms[$roomId] ?? null, $roomIds), is_array(...));
    }

    /**
     * Kdo a co chtěl u návrhů `$proposals`, jedním dotazem. Na vstup odkazuje obsah návrhu, ale platí
     * jen zpráva ze subjektu návrhu: smazaná zpráva, zpráva cizí firmy, jiné místnosti i vstup
     * rozhovoru (ten není zpráva zákazníka) ve výsledku chybí.
     *
     * @param  list<Proposal>  $proposals
     * @return array<string, CustomerMessage> podle ID návrhu
     */
    public function customerMessagesOf(array $proposals): array
    {
        $inputs = [];
        foreach ($proposals as $proposal) {
            $input = $this->customerInputOf($proposal);
            if ($input !== null) {
                $inputs[$proposal->id] = $input;
            }
        }
        $messages = $this->customerMessages->ofIds(array_values(array_unique($inputs)));
        $found = [];
        foreach ($proposals as $proposal) {
            $message = $messages[$inputs[$proposal->id] ?? ''] ?? null;
            if ($message?->isIn($proposal->subject_id) === true) {
                $found[$proposal->id] = $message;
            }
        }

        return $found;
    }

    /**
     * Na kterou zprávu zákazníka návrh odkazuje, malými písmeny. Čte i vyřízené karty z historie
     * rozhovoru (#805): druh nebo obsah, který registr už nezná, zprávu prostě nemá, ať jedna stará
     * karta neshodí tah. Čtení pro výpis čekajících karet je {@see StoredProposals}.
     */
    private function customerInputOf(Proposal $proposal): ?string
    {
        try {
            $input = $this->types->find($proposal->type)?->customerInputId($proposal);
        } catch (Rejection) {
            return null;
        }

        return $input === null ? null : strtolower($input);
    }
}
