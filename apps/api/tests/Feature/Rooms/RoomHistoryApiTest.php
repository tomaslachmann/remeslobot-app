<?php

use App\Domain\Company\Company;
use App\Domain\People\Actions\RecordPersonNameForms;
use App\Domain\Rooms\Outbound\Windows\Company\CompanyWindow;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomTimeline;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Actions\InsertRow;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\TestCase;

/*
 * Historie místnosti v aplikaci (#183) přes API: u každé zprávy autor, kanál a stav odchozí
 * zprávy, zúžení na zakázku, stránkování do minulosti a oddělení firem (firma A s ID firmy B
 * dostane 404, ADR 0038).
 */

/**
 * Zpráva v místnosti zapsaná přímo do tabulky (pořadí dá čas databáze při zápisu): příchozí od
 * zákazníka, nebo odchozí od parťáka či řemeslníka ve stavu `$status`; `$heldAsAssistant` = zahájila ji Bára sama.
 *
 * @return string ID zprávy
 */
function roomHistoryMessage(Company $company, string $roomId, string $author, string $channel, string $body, ?string $jobId = null, ?string $personId = null, string $status = 'sent', bool $heldAsAssistant = false): string
{
    $id = (string) Str::uuid7();
    $direction = $author === 'customer'
        ? ['direction' => 'inbound', 'provider' => 'test', 'provider_message_id' => $id, 'author_person_id' => $personId]
        : ['direction' => 'outbound', 'status' => $status, 'initiated_by' => 'reply', 'dispatch_after' => now(), 'local_date' => '2026-11-04', 'send_window' => CompanyWindow::NAME];
    People::run($company, new InsertRow('room_messages', [
        'id' => $id, 'company_id' => $company->id, 'room_id' => $roomId, 'author_kind' => $author, 'channel' => $channel, 'body' => $body, 'job_id' => $jobId, 'held_as_assistant' => $heldAsAssistant, ...$direction,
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
    $company = Companies::find($companyId);
    $person = People::create($company, 'Jana Horáková', '+420 731 000 111');
    // Podlaha vznikne dřív v ID, ale později v čase: pořadí zakázek je podle data, ne podle ID.
    $test->travelTo('2026-03-02 10:00');
    $floor = Jobs::create($company, $person, 'Podlaha 2026');
    $test->travelTo('2024-05-14 10:00');
    $bathroom = Jobs::create($company, $person, 'Koupelna 2024');
    $test->travelBack();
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

it('odchozí zpráva o zakázce je v celé historii, ale kapitolu zakázky sama nezaloží (#137)', function (bool $heldAsAssistant) {
    $room = roomHistoryOfHorakova($this);
    $roof = Jobs::create($room['company'], People::create($room['company'], 'Jan Novák', '+420 777 123 456'), 'Střecha');
    foreach (['Zítra v 9 platí?' => $room['floor'], 'Střecha?' => $roof] as $body => $job) {
        roomHistoryMessage($room['company'], $room['room'], 'assistant', 'sms', $body, $job, heldAsAssistant: $heldAsAssistant);
    }

    expect(array_column(roomHistory($this, $room)->json('messages'), 'body'))->toBe(['Na začátek.', 'Zítra v 9 platí?', 'Střecha?'])
        ->and(roomHistory($this, $room, "?job_id={$room['floor']}")->assertOk()->json('messages'))->toBe([]);
    roomHistory($this, $room, "?job_id={$roof}")->assertNotFound();
})->with(['drží ji dohody jako Bářinu' => true, 'na pokyn řemeslníka' => false]);

it('nedoručená, stažená i čekající zpráva je v historii se stavem, vrácená ne', function () {
    $room = roomHistoryOfHorakova($this);
    foreach (['undone', 'withdrawn', 'failed', 'queued'] as $status) {
        roomHistoryMessage($room['company'], $room['room'], 'tradesman', 'sms', $status, status: $status);
    }

    expect(array_map(fn (array $m) => [$m['body'], $m['status']], roomHistory($this, $room)->json('messages')))->toBe([
        ['Na začátek.', null],
        ['withdrawn', 'withdrawn'],
        ['failed', 'failed'],
        ['queued', 'queued'],
    ]);
});

it('kontext pro model nedoručenou ani staženou zprávu dál nemá, historie řemeslníka ano', function () {
    $room = roomHistoryOfHorakova($this);
    foreach (['withdrawn', 'failed', 'queued'] as $status) {
        roomHistoryMessage($room['company'], $room['room'], 'tradesman', 'sms', $status, status: $status);
    }
    $last = roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', 'Halo?', personId: $room['person']);

    $forModel = CompanyContext::run($room['company']->id, fn () => app(RoomTimeline::class)->before($room['room'], $last, 10));

    expect(array_map(fn (RoomMessage $message) => $message->body, $forModel))->toBe(['Na začátek.', 'queued']);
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

/**
 * Odpověď místnosti bez `morning_at`. Ten se objeví jen mimo okno zpráv firmy (#465) a počítá se
 * z hodin databáze, takže by test závisel na hodině běhu; jeho tvar hlídají testy #1176.
 *
 * @param  TestResponse<Response>  $response
 * @return array<string, mixed>
 */
function roomWithoutMorning(TestResponse $response): array
{
    $room = $response->assertOk()->json();
    unset($room['morning_at']);

    return $room;
}

it('místnost nese člověka a jeho zakázky od nejnovější', function () {
    $room = roomHistoryOfHorakova($this);

    expect(roomWithoutMorning($this->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}")))->toEqual([
        'id' => $room['room'],
        'person' => ['id' => $room['person'], 'name' => 'Jana Horáková', 'short_name' => null, 'initial' => null, 'name_forms' => null, 'identifier' => '+420 731 000 111'],
        'jobs' => [['id' => $room['floor'], 'title' => 'Podlaha 2026'], ['id' => $room['bathroom'], 'title' => 'Koupelna 2024']],
        'channels' => ['sms'],
        'reply_channel' => 'sms',
        'reply_mode' => 'normal',
    ]);
});

it('místnost bez člověka nemá člověka ani zakázky a historie zákazníka nemá jméno', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $room = Rooms::hiddenCall($company, 'hovor-1')->roomId;

    expect(roomWithoutMorning($this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$room}")))->toEqual(['id' => $room, 'person' => null, 'jobs' => [], 'channels' => [], 'reply_channel' => null, 'reply_mode' => null]);
    expect($this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$room}/messages")->json('messages.0'))
        ->toMatchArray(['author_kind' => 'customer', 'author_person_id' => null, 'author_name' => null, 'author_short_name' => null, 'author_identifier' => null, 'channel' => 'phone']);
});

it('zakázka jiného člověka do místnosti nepatří (404)', function () {
    $room = roomHistoryOfHorakova($this);
    $other = Jobs::create($room['company'], People::create($room['company'], 'Jan Novák', '+420 777 123 456'), 'Střecha');

    roomHistory($this, $room, "?job_id={$other}")->assertNotFound();
});

it('zakázka jiného člověka, o které se v místnosti mluvilo, do místnosti patří', function () {
    $room = roomHistoryOfHorakova($this);
    $roof = Jobs::create($room['company'], People::create($room['company'], 'SVJ Lipová 12', '+420 777 123 456'), 'Střecha');
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', 'Střecha za SVJ?', $roof, $room['person']);

    $this->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}")
        ->assertJsonPath('jobs.0', ['id' => $roof, 'title' => 'Střecha']);
    expect(array_column(roomHistory($this, $room, "?job_id={$roof}")->assertOk()->json('messages'), 'body'))->toBe(['Střecha za SVJ?']);
});

it('kurzor odjinud nebo neexistující je 404, ne prázdná stránka', function () {
    $room = roomHistoryOfHorakova($this);
    $elsewhere = Rooms::sms($room['company'], '+420 777 123 456', 'Jinde.')->roomId;
    $foreignMessage = roomHistoryMessage($room['company'], $elsewhere, 'tradesman', 'sms', 'Jinde odpověď.');

    roomHistory($this, $room, "?before_id={$foreignMessage}")->assertNotFound();
    roomHistory($this, $room, '?before_id='.Str::uuid7())->assertNotFound();
});

it('aktivní člen čte stejnou místnost i celou historii jako vlastník', function () {
    $room = roomHistoryOfHorakova($this);
    $this->travelTo('2026-11-06 10:00');
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', 'Podlaha?', $room['floor'], $room['person']);
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', 'Koupelna?', $room['bathroom'], $room['person']);
    ['token' => $memberToken, 'user' => $member] = CompanyDetailsApi::owner($this);
    Companies::addMember($room['company'], $member, 'member');
    $url = "/api/companies/{$room['company']->id}/rooms/{$room['room']}";

    $details = $this->withToken($room['token'])->getJson($url)->assertOk()->json();
    $history = roomHistory($this, $room)->assertOk()->json();
    expect(array_column($history['messages'], 'body'))->toBe(['Na začátek.', 'Podlaha?', 'Koupelna?']);

    $this->withToken($memberToken)->getJson($url)->assertOk()->assertExactJson($details);
    $this->withToken($memberToken)->getJson($url.'/messages')->assertOk()->assertExactJson($history);
    $this->withToken($memberToken)->getJson($url."/messages?job_id={$room['floor']}")->assertOk()->assertJsonCount(1, 'messages');
});

it('počet dotazů nezávisí na počtu zpráv na stránce', function () {
    $room = roomHistoryOfHorakova($this);
    $queries = function () use ($room): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        roomHistory($this, $room)->assertOk();

        return count(DB::getQueryLog());
    };
    $one = $queries();
    foreach (range(1, 3) as $n) {
        roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', "dotaz {$n}", personId: $room['person']);
    }

    expect($queries())->toBe($one);
});

it('počet dotazů nezávisí ani na počtu různých autorů, i když se ukazují identifikátorem', function () {
    $room = roomHistoryOfHorakova($this);
    $queries = function () use ($room): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        roomHistory($this, $room)->assertOk();

        return count(DB::getQueryLog());
    };
    $unnamed = fn (int $n) => roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', "dotaz {$n}", personId: People::messageFrom($room['company'], "+420 731 000 2{$n}{$n}"));
    $unnamed(1);
    $one = $queries();
    foreach (range(2, 4) as $n) {
        $unnamed($n);
    }

    expect($queries())->toBe($one);
});

it('místnost a zpráva nesou krátké jméno, iniciálu a tvary od modelu (17a: Jana Horáková, H, Horáková)', function () {
    $room = roomHistoryOfHorakova($this);
    People::run($room['company'], new RecordPersonNameForms($room['person'], [
        'short_name' => 'Horáková', 'initial' => 'H', 'genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou',
    ]));
    roomHistoryMessage($room['company'], $room['room'], 'customer', 'sms', 'Dobrý den', personId: $room['person']);

    expect($this->withToken($room['token'])->getJson("/api/companies/{$room['company']->id}/rooms/{$room['room']}")->assertOk()->json('person'))->toEqual([
        'id' => $room['person'],
        'name' => 'Jana Horáková',
        'short_name' => 'Horáková',
        'initial' => 'H',
        'name_forms' => ['genitive' => 'Horákové', 'dative' => 'Horákové', 'accusative' => 'Horákovou', 'instrumental' => 'Horákovou'],
        'identifier' => '+420 731 000 111',
    ])->and(roomHistory($this, $room)->assertOk()->json('messages.0'))->toMatchArray([
        'author_name' => 'Jana Horáková', 'author_short_name' => 'Horáková', 'author_identifier' => '+420 731 000 111',
    ]);
});

it('člověk bez jména nese identifikátor, jméno ani tvary si server nedomýšlí', function () {
    ['token' => $token, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $room = Rooms::sms($company, '+420777123456', 'Kape mi baterie.')->roomId;

    expect($this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$room}")->assertOk()->json('person'))
        ->toMatchArray(['name' => null, 'short_name' => null, 'initial' => null, 'name_forms' => null, 'identifier' => '+420 777 123 456'])
        ->and($this->withToken($token)->getJson("/api/companies/{$companyId}/rooms/{$room}/messages")->json('messages.0'))
        ->toMatchArray(['author_name' => null, 'author_short_name' => null, 'author_identifier' => '+420 777 123 456']);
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

it('příchozí zprávy končí u zadané hranice včetně a novější nevrací', function () {
    $room = roomHistoryOfHorakova($this);
    $middle = Rooms::sms($room['company'], '+420 731 000 111', 'Prostřední.');
    $newer = Rooms::sms($room['company'], '+420 731 000 111', 'Novější.');
    $read = fn ($after, $until) => CompanyContext::run($room['company']->id, fn () => app(RoomTimeline::class)->inbound($room['room'], ['sms'], $after, $until));
    expect(array_map(fn ($message) => $message->id, $read(null, $middle->messageId)))->toContain($middle->messageId)
        ->not->toContain($newer->messageId)
        ->and(array_map(fn ($message) => $message->id, $read($middle->messageId, $newer->messageId)))->toBe([$newer->messageId]);
});
