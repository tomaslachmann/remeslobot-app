<?php

namespace App\Domain\Proposals\Commands\AssignRoom;

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Actions\AggregateLookup;
use App\Domain\Actions\PayloadFields;
use App\Domain\Actions\Rejection;
use App\Domain\Actions\Result;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\People\Person;
use App\Domain\Proposals\Commands\ApprovedCommand;
use App\Domain\Proposals\Commands\InternalCommand;
use App\Domain\Proposals\Commands\LabelsKind;
use App\Domain\Proposals\Commands\Outcome\SpokenMessageTimes;
use App\Domain\Proposals\Commands\ReportsOutcome;
use App\Domain\Proposals\Subjects\Room\RoomSubject;
use App\Domain\Proposals\Subjects\SubjectRef;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Room;

/**
 * Řemeslník schválil, že místnost bez člověka patří člověku `{person_id}` (#478, zakladatel: „Zeptá se,
 * pak navrhne“; návrh zakládá nástroj parťáka `propose_room_assignment`). Místnost je subjekt návrhu, nikdy vstup:
 * přiřadí se jen ta, ve které Bára návrh položila. Přiřazení dělá stejná akce jako ruční přiřazení
 * v aplikaci ({@see AssignRoom}) a běží za řemeslníka, který souhlasil: parťák v rozhovoru se zákazníkem
 * ji provést nesmí (`CustomerNever`), takže Bára sama nikdy nepřiřadí.
 *
 * Místnost, kterou mezitím přiřadil někdo jiný, akce odmítne (`room_already_assigned`) a návrh skončí
 * „neprovedeno“; při vzniku návrhu ji odmítne už {@see validate()} (`invalid_subject`). Stejně dopadne člověk,
 * kterého mezitím sloučili do jiného (`person_merged`, #1113).
 *
 * Po přiřazení řekne věta souhlasu ({@see ReportsOutcome}), kolik zpráv přibylo, u koho jsou a kdy přišly ty bez
 * odpovědi (zakladatel 5. 11. 2026: „Bára to řekne hned (Recommended)“, #477). Skládá ji kód z výsledku akce při
 * každém čtení (karta vzniká v tahu se zákazníkem, do rozhovoru jde jen odkaz `proposal_outcome`). Člověka nebo
 * zprávy, které tu už nejsou (budoucí výmaz, #296), věta neřekne a nic nespadne.
 */
final readonly class AssignRoomCommand implements InternalCommand, LabelsKind, ReportsOutcome
{
    public const string NAME = 'assign_room';

    /** Doplněk věty souhlasu: kolik zpráv přibylo a u koho jsou. */
    private const string MOVED = 'Zprávy z místnosti (%d) jsou teď u %s.';

    private const string MOVED_ONE = 'Zpráva z místnosti je teď u %s.';

    private const string UNANSWERED = ' Bez odpovědi zůstaly zprávy (%s).';

    private const string UNANSWERED_ONE = ' Bez odpovědi zůstala zpráva (%s).';

    private const string ALL_ANSWERED = ' Bez odpovědi nezůstala žádná.';

    public function __construct(private Actions $actions) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function kindLabel(): string
    {
        return 'přiřazení zprávy k člověku';
    }

    public function validate(array $input, SubjectRef $subject): void
    {
        PayloadFields::only($input, ['person_id'], [], 'invalid_payload');
        $personId = (string) PayloadFields::id($input, 'person_id', 'invalid_payload');
        if ($subject->type !== RoomSubject::NAME) {
            throw new Rejection('invalid_subject', 'Přiřazení patří do místnosti bez člověka.');
        }
        $room = AggregateLookup::find(Room::class, $subject->id);
        if ($room->person_id !== null || $room->assigned_room_id !== null) {
            throw new Rejection('invalid_subject', 'Tato místnost už má přiřazeného člověka.');
        }
        // Člověk jiné firmy pod RLS neexistuje.
        if (! AggregateLookup::exists(Person::class, $personId)) {
            throw new Rejection('invalid_payload', 'Člověk, kterému má místnost patřit, ve firmě není.');
        }
        // Sloučený člověk místnost nedostane, karta by se po schválení stejně odmítla (`person_merged`, #1113).
        UnmergedPerson::share($personId);
    }

    public function requiresSignature(): bool
    {
        return false;
    }

    public function actor(ApprovedCommand $command): Actor
    {
        return Actor::tradesman($command->companyId, $command->approvedBy);
    }

    public function execute(Actor $actor, ApprovedCommand $command): Result
    {
        /** @var array{person_id: string} $input */
        $input = $command->input;

        return $this->actions->run($actor, new AssignRoom($command->subject->id, $input['person_id']), $command->idempotencyKey);
    }

    public function outcomeNote(Result $result): ?string
    {
        $moved = $result->data['moved_count'] ?? null;
        $personId = $result->data['person_id'] ?? null;
        $ids = $result->data['unanswered_ids'] ?? [];
        if (! is_int($moved) || $moved < 1 || ! is_string($personId) || ! is_array($ids)) {
            return null;
        }
        $person = Person::query()->with('identifiers')->find($personId);
        $times = SpokenMessageTimes::of($ids);
        // Zprávy, které se už nenajdou, nejsou „bez odpovědi žádná“: doplněk se pak vynechá celý, jako u sloučení.
        if ($person === null || count($times) !== count($ids)) {
            return null;
        }
        $where = $moved === 1 ? sprintf(self::MOVED_ONE, $person->cardLabel()) : sprintf(self::MOVED, $moved, $person->cardLabel());

        return $where.match (count($times)) {
            0 => self::ALL_ANSWERED,
            1 => sprintf(self::UNANSWERED_ONE, $times[0]),
            default => sprintf(self::UNANSWERED, implode('; ', $times)),
        };
    }
}
