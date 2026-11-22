<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\People\Merge\UnmergedPerson;
use App\Domain\Proposals\Commands\AssignRoom\AssignRoomCommand;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\RecordDemoRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rules\Actions\AgreeRule;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;
use Tests\Support\Rules;

/*
 * Šev 1 (#1113, D3b): místnost, dohoda s rozsahem člověka ani karta přiřazení se na sloučeného člověka
 * nově nezapíšou. Odmítnutí `person_merged` nese výsledného člověka a nic nevznikne ani se nepřesune.
 *
 * | Zápis přes ID sloučeného | Výsledek |
 * |---|---|
 * | přiřazení anonymní místnosti, ukázková místnost, dohoda s rozsahem člověka | `person_merged`, nic nevznikne |
 * | vrácení místnosti sloučeného (má člověka i přesměrování) | `person_merged`, zprávy zůstanou u výsledného |
 * | karta přiřazení místnosti | nevznikne (`person_merged`) |
 * | zákazník přiřazení a dohody | výsledný člověk |
 */

/** @return array{0: Company, 1: string, 2: string, 3: string} firma, sloučený, výsledný a anonymní místnost */
function roomWritesMerged(): array
{
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $hidden = (string) Rooms::hiddenCall($company, 'call-1')->roomId;
    People::merge($company, $from, $into);

    return [$company, $from, $into, $hidden];
}

/** Místnosti, zprávy, přesměrování a dohody firmy: odmítnutý zápis nic nepřidá ani nepřesune. */
function roomWritesState(Company $company): array
{
    return [
        ...array_map(fn (string $table) => CompanyActions::count($company, $table), ['rooms', 'room_messages', 'rule_versions']),
        CompanyContext::run($company->id, fn () => DB::table('rooms')->orderBy('id')->pluck('assigned_room_id', 'id')->all()),
    ];
}

it('zápis místnosti nebo dohody přes ID sloučeného se odmítne jako sloučený a nic nevznikne', function (Closure $action, Closure $actor) {
    [$company, $from, $into, $hidden] = roomWritesMerged();
    $before = roomWritesState($company);

    $result = CompanyActions::run($company, $action(strtoupper($from), $hidden), actor: $actor($company));

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($result->data['person_id'])->toBe($into)
        ->and(roomWritesState($company))->toBe($before);
})->with([
    'přiřazení místnosti' => [fn (string $person, string $hidden) => new AssignRoom($hidden, $person), fn (Company $company) => Actor::tradesman($company->id, Proposals::tradesman($company))],
    'ukázková místnost' => [fn (string $person) => new RecordDemoRoom($person, 'demo:seed:room:1', 'Dobrý den.', 'sms'), fn (Company $company) => Actor::system($company->id)],
    'dohoda s rozsahem člověka' => [fn (string $person) => new AgreeRule('tone', 'person', $person, 'Janě vykám.', 'proposal'), fn (Company $company) => Rules::tradesman($company)],
]);

it('místnost sloučeného nejde vrátit: zprávy zůstanou v místnosti výsledného', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $target = Rooms::sms($company, '+420777000111', 'Dobrý den.');
    $old = Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.');
    People::merge($company, $from, $into);
    $before = roomWritesState($company);

    $result = CompanyActions::run($company, new UnassignRoom((string) $old->roomId), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and($result->data['person_id'])->toBe($into)
        ->and(roomWritesState($company))->toBe($before)
        ->and(CompanyContext::run($company->id, fn () => DB::table('room_messages')->where('room_id', $target->roomId)->count()))->toBe(2);
});

it('kartu přiřazení místnosti sloučenému člověku nejde založit', function () {
    [$company, $from, , $hidden] = roomWritesMerged();

    $result = Proposals::raise($company, 'approval', ['text' => 'Přiřadit?', 'command' => ['type' => AssignRoomCommand::NAME, 'input' => ['person_id' => $from]]], $hidden);

    expect($result->rejectionCode(''))->toBe(UnmergedPerson::MERGED)
        ->and(CompanyActions::count($company, 'proposals'))->toBe(0);
});

it('výsledný člověk místnost i dohodu přijme a sloučený vede jako zákazník na něj', function () {
    [$company, $from, $into, $hidden] = roomWritesMerged();

    expect(CompanyContext::run($company->id, fn () => [(new AssignRoom($hidden, $from))->customerId(), (new AgreeRule('tone', 'person', $from, 'Janě vykám.', 'proposal'))->customerId()]))->toBe([$into, $into])
        ->and(CompanyActions::run($company, new AgreeRule('tone', 'person', $into, 'Janě vykám.', 'proposal'), actor: Rules::tradesman($company))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new AssignRoom($hidden, $into), actor: Actor::tradesman($company->id, Proposals::tradesman($company)))->ok())->toBeTrue();
});
