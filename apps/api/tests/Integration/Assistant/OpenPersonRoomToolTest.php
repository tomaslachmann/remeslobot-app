<?php

use App\Domain\Ai\FakeModel;
use App\Domain\Ai\Reply;
use App\Domain\Assistant\Tools\OpenPersonRoom\OpenPersonRoomTool;
use App\Domain\Assistant\Tools\TurnTools;
use App\Domain\Assistant\TurnFailed;
use App\Domain\People\Actions\CreatePerson;
use App\Domain\People\Roles\PersonRole;
use App\Domain\Proposals\Listing;
use App\Domain\Proposals\Proposal;
use App\Domain\Proposals\Proposals as DomainProposals;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Appointments;
use Tests\Support\Assistant\BlindFake\BlindFake;
use Tests\Support\Assistant\ReplyTurns;
use Tests\Support\Assistant\ToolClasses;
use Tests\Support\Assistant\TradesmanTurns;
use Tests\Support\Assistant\Turns;
use Tests\Support\CleanDatabase;
use Tests\Support\People;

/*
 * Nástroj `open_person_room` (#1992, zakladatel 13. 12. 2026: „Tlačítko i přes Báru“): řemeslník řekne „otevři mi
 * místnost s Lucií“ a dostane odkaz do místnosti, ve které jí napíše sám. Místnost se založí jen člověku, kterému jde
 * napsat na zapsaný kontakt; nic se nikomu neposílá.
 */

uses(CleanDatabase::class);

beforeEach(fn () => TradesmanTurns::install());

/**
 * Tah, ve kterém model zavolá `open_person_room`; vrátí, co dostal model jako výsledek (bez poznámky tahu o voláních).
 *
 * @param  array<string, mixed>  $input
 * @return array{text: string, error: bool}
 */
function openRoomCall(Appointments $scene, array $input): array
{
    $model = TradesmanTurns::ask($scene, 'Otevři mi místnost s Lucií.', [Reply::withToolCall(OpenPersonRoomTool::NAME, $input, id: 'call_open'), Reply::withText('Hotovo.')]);
    $result = ReplyTurns::toolResult($model, 'call_open');
    $cut = strpos($result->content, "\n\nV tomto tahu");

    return ['text' => $cut === false ? $result->content : substr($result->content, 0, $cut), 'error' => $result->isError];
}

/**
 * Oznámení nad místnostmi firmy tahu: [text, místnost].
 *
 * @return list<array{string, string}>
 */
function roomNotices(Appointments $scene): array
{
    return CompanyContext::run($scene->company->id, fn (): array => Proposal::query()->where('type', 'notice')->where('subject_type', 'room')->orderBy('created_at')->get()
        ->map(fn (Proposal $notice): array => [(string) $notice->payload['text'], $notice->subject_id])->all());
}

it('člověku s telefonem, který nepsal, založí místnost a ukáže odkaz do ní', function () {
    $scene = Appointments::scene();
    $lucie = People::create($scene->company, 'Lucie Černá', '+420777111222');

    $result = openRoomCall($scene, ['name' => 'Černá']);
    $room = CompanyContext::run($scene->company->id, fn (): ?string => RoomCustomer::roomIdOfPerson($lucie));

    expect($result['error'])->toBeFalse()
        ->and($room)->not->toBeNull()
        ->and(roomNotices($scene))->toBe([['Místnost, kde můžeš psát sám: Lucie Černá.', $room]])
        ->and($result['text'])->toBe('Odkaz do místnosti s Lucie Černá je u řemeslníka. Řekni mu jednou větou, že místnost je otevřená a může v ní psát; nic dalšího k tomu nepřidávej.');
});

it('člověk bez telefonu i e-mailu místnost nedostane, Bára nabídne zápis kontaktu', function () {
    $scene = Appointments::scene();
    $karel = (string) People::run($scene->company, new CreatePerson('Karel Dvořák', roles: [PersonRole::Customer]))->data['person_id'];

    $result = openRoomCall($scene, ['name' => 'Karel Dvořák']);

    expect($result['text'])->toBe(OpenPersonRoomTool::NO_CONTACT)
        ->and(CompanyContext::run($scene->company->id, fn (): ?string => RoomCustomer::roomIdOfPerson($karel)))->toBeNull()
        ->and(roomNotices($scene))->toBe([]);
});

it('člověk jen s e-mailem při nedoručujícím ovladači místnost nedostane a Bára nenabízí zápis kontaktu', function () {
    $scene = Appointments::scene();
    $jana = (string) People::run($scene->company, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer], identifiers: [['type' => 'email', 'value' => 'jana@example.cz']]))->data['person_id'];
    app()->instance('env', 'production'); // falešný ovladač e-mailu doručuje jen v local a testing

    try {
        $result = openRoomCall($scene, ['name' => 'Nováková']);
    } finally {
        app()->instance('env', 'testing');
    }

    expect($result['text'])->toBe(OpenPersonRoomTool::UNREACHABLE)
        ->and($result['text'])->not->toContain('nemá zapsaný')
        ->and(CompanyContext::run($scene->company->id, fn (): ?string => RoomCustomer::roomIdOfPerson($jana)))->toBeNull()
        ->and(roomNotices($scene))->toBe([]);
});

it('člověk jen s e-mailem a doručujícím ovladačem místnost dostane', function () {
    $scene = Appointments::scene();
    $jana = (string) People::run($scene->company, new CreatePerson('Jana Nováková', roles: [PersonRole::Customer], identifiers: [['type' => 'email', 'value' => 'jana@example.cz']]))->data['person_id'];

    openRoomCall($scene, ['name' => 'Nováková']);

    expect(CompanyContext::run($scene->company->id, fn (): ?string => RoomCustomer::roomIdOfPerson($jana)))->not->toBeNull();
});

it('člověk bez jména se ukáže telefonem, věta nemá díru', function () {
    $scene = Appointments::scene();
    $nameless = (string) People::run($scene->company, new CreatePerson(null, roles: [PersonRole::Customer], identifiers: [['type' => 'phone', 'value' => '+420777333444']]))->data['person_id'];

    BlindFake::knows($nameless, 'člověk bez jména z přípravy testu; v rozhovoru ho Bára má z hledání');
    $result = openRoomCall($scene, ['person_id' => $nameless]);

    expect(roomNotices($scene)[0][0])->toBe('Místnost, kde můžeš psát sám: +420 777 333 444.')
        ->and($result['text'])->toStartWith('Odkaz do místnosti s +420 777 333 444 je u řemeslníka.');
});

it('oznámení s odkazem se v otevřených návrzích vrátí do aplikace s room_id místnosti', function () {
    $scene = Appointments::scene();
    $lucie = People::create($scene->company, 'Lucie Černá', '+420777111222');
    openRoomCall($scene, ['name' => 'Černá']);
    $room = CompanyContext::run($scene->company->id, fn (): ?string => RoomCustomer::roomIdOfPerson($lucie));

    $open = CompanyContext::run($scene->company->id, fn () => app(DomainProposals::class)->waiting(listing: Listing::Everything));

    expect(array_map(fn ($proposal) => $proposal->roomId, $open))->toBe([$room]);
});

it('obnovený tah (stejný klíč) po pádu před výsledkem nezaloží druhou místnost ani druhé oznámení', function () {
    $scene = Appointments::scene();
    $lucie = People::create($scene->company, 'Lucie Černá', '+420777111222');
    Turns::breakInserts('assistant_turn_steps', 'tool_result');

    expect(fn () => openRoomCall($scene, ['name' => 'Černá']))->toThrow(TurnFailed::class);
    Turns::repairInserts();
    FakeModel::swap([Reply::withText('Hotovo.')]);
    TradesmanTurns::run($scene);
    $room = CompanyContext::run($scene->company->id, fn (): ?string => RoomCustomer::roomIdOfPerson($lucie));

    expect($room)->not->toBeNull()
        ->and(roomNotices($scene))->toBe([['Místnost, kde můžeš psát sám: Lucie Černá.', $room]]);
});

it('člověk, který už místnost má, dostane odkaz do té samé', function () {
    $scene = Appointments::scene();
    $lucie = People::create($scene->company, 'Lucie Černá', '+420777111222');
    $first = openRoomCall($scene, ['name' => 'Černá']);
    $room = CompanyContext::run($scene->company->id, fn (): ?string => RoomCustomer::roomIdOfPerson($lucie));

    openRoomCall($scene, ['name' => 'Černá']);

    expect($first['error'])->toBeFalse()
        ->and(array_column(roomNotices($scene), 1))->toBe([$room, $room]);
});

it('jméno, které nikdo nemá, se řemeslníka zeptá, koho myslí', function () {
    $scene = Appointments::scene();

    $result = openRoomCall($scene, ['name' => 'Nikdo']);

    expect($result['text'])->toContain('Nikoho takového mezi lidmi firmy nemáš.')
        ->and(roomNotices($scene))->toBe([]);
});

it('víc shod dá kandidáty k doptání a místnost nezaloží', function () {
    $scene = Appointments::scene();
    People::create($scene->company, 'Jana Nováková', '+420777555444');
    People::create($scene->company, 'Eva Nováková', '+420777555333');

    $result = openRoomCall($scene, ['name' => 'Nováková']);

    expect($result['text'])->toContain('candidates')
        ->and(roomNotices($scene))->toBe([]);
});

it('je jen v režimu řemeslník a jeho třída rizika je založení prázdné místnosti', function () {
    $tool = app(TurnTools::class)->get(OpenPersonRoomTool::NAME);

    expect(array_map(fn ($mode) => $mode->value, $tool->modes()))->toBe(['tradesman'])
        ->and(ToolClasses::of($tool))->toBe('forbidden_for_customer');
});
