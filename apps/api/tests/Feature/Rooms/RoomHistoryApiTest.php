<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Firmy;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\TestCase;

/*
 * Historie místnosti v aplikaci (#183) přes API: u každé zprávy autor a kanál, zúžení na zakázku,
 * stránkování do minulosti a oddělení firem (firma A s ID firmy B dostane 404, ADR 0038).
 */

/**
 * Zpráva v místnosti zapsaná přímo do tabulky (pořadí dá čas databáze při zápisu): příchozí od
 * zákazníka, nebo odchozí od parťáka či řemeslníka ve stavu `$status`.
 *
 * @return string ID zprávy
 */
function roomHistoryMessage(Company $company, string $roomId, string $author, string $channel, string $body, ?string $jobId = null, ?string $personId = null, string $status = 'sent'): string
{
    $id = (string) Str::uuid7();
    $direction = $author === 'customer'
        ? ['direction' => 'inbound', 'provider' => 'test', 'provider_message_id' => $id, 'author_person_id' => $personId]
        : ['direction' => 'outbound', 'status' => $status, 'initiated_by' => 'reply', 'dispatch_after' => now(), 'local_date' => '2026-11-04', 'send_window' => CompanyWindow::NAME];
    People::run($company, new VlozRadek('room_messages', [
        'id' => $id, 'company_id' => $company->id, 'room_id' => $roomId, 'author_kind' => $author, 'channel' => $channel, 'body' => $body, 'job_id' => $jobId, ...$direction,
    ]));

    return $id;
}

/**
 * Vlastník firmy s místností Jany Horákové a dvěma jejími zakázkami.
 *
 * @return array{token: string, company: Company, room: string, person: string, floor: string, bathroom: string}
 */
function roomHistoryOfHorakova(TestCase $test): array
{
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($test);
    $company = Firmy::find($companyId);
    $person = People::create($company, 'Jana Horáková', '+420 731 000 111');
    $bathroom = Jobs::create($company, $person, 'Koupelna 2024');
    $floor = Jobs::create($company, $person, 'Podlaha 2026');
    $room = Rooms::sms($company, '+420 731 000 111', 'Na začátek.')->roomId;

    return ['token' => $token, 'company' => $company, 'room' => $room, 'person' => $person, 'floor' => $floor, 'bathroom' => $bathroom];
}

/**
 * @param  array{token: string, company: Company, room: string}  $room
 * @return TestResponse<Response>
 */
function roomHistory(TestCase $test, array $room, string $query = ''): TestResponse
{
    return $test->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}/messages{$query}");
}

it('u každé zprávy je autor a kanál, od nejstarší', function () {
    $room = roomHistoryOfHorakova($this);
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'storefront', 'Šedý vinyl by šel i do chodby?', personId: $room['person']);
    roomHistoryMessage($room['company'], $room['room'], 'assistant', 'storefront', 'Chodbu pan Hájek doměří.');
    roomHistoryMessage($room['company'], $room['room'], 'tradesman', 'sms', 'V sobotu jsem tam v 8.');
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'email', 'A dlažba v koupelně?', personId: $room['person']);

    $messages = roomHistory($this, $room)->assertOk()->json('messages');

    expect(array_map(fn (array $m) => [$m['author_kind'], $m['author_name'], $m['channel'], $m['body']], $messages))->toBe([
        ['customer', 'Jana Horáková', 'sms', 'Na začátek.'],
        ['customer', 'Jana Horáková', 'storefront', 'Šedý vinyl by šel i do chodby?'],
        ['assistant', null, 'storefront', 'Chodbu pan Hájek doměří.'],
        ['tradesman', null, 'sms', 'V sobotu jsem tam v 8.'],
        ['customer', 'Jana Horáková', 'email', 'A dlažba v koupelně?'],
    ])->and($messages[0]['author_person_id'])->toBe($room['person']);
});

it('zúžení na zakázku vrátí jen zprávy její kapitoly', function () {
    $room = roomHistoryOfHorakova($this);
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', 'Podlaha?', $room['floor'], $room['person']);
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', 'Koupelna?', $room['bathroom'], $room['person']);
    roomHistoryMessage($room['company'], $room['room'], 'tradesman', 'sms', 'Podlahu udělám.', $room['floor']);

    expect(array_column(roomHistory($this, $room, "?job_id={$room['floor']}")->assertOk()->json('messages'), 'body'))->toBe(['Podlaha?', 'Podlahu udělám.'])
        ->and(array_column(roomHistory($this, $room, "?job_id={$room['bathroom']}")->json('messages'), 'job_id'))->toBe([$room['bathroom']]);
});

it('vrácená, stažená a neodeslaná zpráva v historii není, čekající ano', function () {
    $room = roomHistoryOfHorakova($this);
    foreach (['undone', 'withdrawn', 'failed', 'queued'] as $status) {
        roomHistoryMessage($room['company'], $room['room'], 'tradesman', 'sms', $status, status: $status);
    }

    expect(array_column(roomHistory($this, $room)->json('messages'), 'body'))->toBe(['Na začátek.', 'queued']);
});

it('bez kurzoru vrátí nejnovější zprávy, starší dočte s before_id první z nich', function () {
    $room = roomHistoryOfHorakova($this);
    foreach (range(1, 4) as $n) {
        roomHistoryMessage($room['company'], $room['room'], 'tradesman', 'sms', "zpráva {$n}");
    }

    $newest = roomHistory($this, $room, '?limit=2')->assertOk()->json('messages');
    $older = roomHistory($this, $room, "?limit=2&before_id={$newest[0]['id']}")->json('messages');

    expect(array_column($newest, 'body'))->toBe(['zpráva 3', 'zpráva 4'])
        ->and(array_column($older, 'body'))->toBe(['zpráva 1', 'zpráva 2']);
});

it('místnost nese člověka a jeho zakázky od nejnovější', function () {
    $room = roomHistoryOfHorakova($this);

    $this->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}")->assertOk()->assertExactJson([
        'id' => $room['room'],
        'person' => ['id' => $room['person'], 'name' => 'Jana Horáková'],
        'jobs' => [['id' => $room['floor'], 'title' => 'Podlaha 2026'], ['id' => $room['bathroom'], 'title' => 'Koupelna 2024']],
    ]);
});

it('místnost bez člověka nemá člověka ani zakázky a historie zákazníka nemá jméno', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Firmy::find($companyId);
    $room = Rooms::hiddenCall($company, 'hovor-1')->roomId;

    $this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$room}")->assertOk()->assertExactJson(['id' => $room, 'person' => null, 'jobs' => []]);
    expect($this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$room}/messages")->json('messages.0'))
        ->toMatchArray(['author_kind' => 'customer', 'author_person_id' => null, 'author_name' => null, 'channel' => 'phone']);
});

it('zakázka jiného člověka do místnosti nepatří (404)', function () {
    $room = roomHistoryOfHorakova($this);
    $other = Jobs::create($room['company'], People::create($room['company'], 'Jan Novák', '+420 777 123 456'), 'Střecha');

    roomHistory($this, $room, "?job_id={$other}")->assertNotFound();
});

it('firma A s ID místnosti nebo zakázky firmy B dostane 404', function () {
    $mine = roomHistoryOfHorakova($this);
    $foreign = roomHistoryOfHorakova($this);
    $company = $mine['company']->id;

    $this->withToken($mine['token'])->getJson("/api/companies/{$company}/rooms/{$foreign['room']}")->assertNotFound();
    $this->withToken($mine['token'])->getJson("/api/companies/{$company}/rooms/{$foreign['room']}/messages")->assertNotFound();
    roomHistory($this, $mine, "?job_id={$foreign['floor']}")->assertNotFound();
    $this->withToken($mine['token'])->getJson("/api/companies/{$foreign['company']->id}/rooms/{$foreign['room']}/messages")->assertNotFound();
});

it('nesmyslný filtr nebo kurzor je chyba ověření', function (string $query) {
    roomHistory($this, roomHistoryOfHorakova($this), $query)->assertUnprocessable();
})->with(['?job_id=neni-uuid', '?before_id=1', '?limit=0', '?limit=101']);
