<?php

use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Akce\VlozRadek;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Firmy;
use Tests\Support\Kontrakt;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Users\SignIns;

function assignmentUrl(string $company, string $room): string
{
    return "/api/companies/{$company}/rooms/{$room}/assignment";
}

it('přiřadí člověka a vrátí pouze příchozí zprávy po poslední doručené odpovědi', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Firmy::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'první', conversationKey: 'call'));
    $second = Rooms::receive($company, new IncomingMessage('sms', 'test', 'second', 'druhá', conversationKey: 'call'));
    People::run($company, new VlozRadek('room_messages', [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'room_id' => $first->roomId,
        'direction' => 'outbound', 'author_kind' => 'tradesman', 'channel' => 'sms', 'body' => 'odpověď',
        'status' => 'sent', 'initiated_by' => 'reply', 'reply_to_id' => $second->messageId,
        'dispatch_after' => now(), 'local_date' => '2026-11-05', 'send_window' => 'company',
    ]));
    $third = Rooms::receive($company, new IncomingMessage('sms', 'test', 'third', 'třetí', conversationKey: 'call'));
    People::run($company, new VlozRadek('room_messages', [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'room_id' => $first->roomId,
        'direction' => 'outbound', 'author_kind' => 'tradesman', 'channel' => 'sms', 'body' => 'zatím čeká',
        'status' => 'queued', 'initiated_by' => 'reply', 'reply_to_id' => $third->messageId,
        'dispatch_after' => now(), 'local_date' => '2026-11-05', 'send_window' => 'company',
    ]));
    $key = (string) Str::uuid7();
    $url = assignmentUrl($company->id, $first->roomId);
    $send = fn () => $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url, ['person_id' => $person]);
    $response = $send()->assertOk()->assertJsonPath('person_id', $person)->assertJsonPath('moved_count', 5);
    Kontrakt::odpovida($response, 'POST', '/companies/{company}/rooms/{room}/assignment');
    expect(array_column($response->json('unanswered_messages'), 'id'))->toBe([$third->messageId]);
    Rooms::sms($company, '+420731000111', 'nová zpráva po přiřazení');
    $send()->assertOk()->assertJsonPath('moved_count', 5)->assertExactJson($response->json());
    $different = People::create($company, 'Jiný člověk', '+420731000222');
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)
        ->postJson($url, ['person_id' => $different])->assertUnprocessable()->assertJsonPath('code', 'idempotency_key_reused');
    expect(Rooms::message($company, $first->messageId)->room_id)->toBe($response->json('room_id'));
    $events = CompanyContext::run($company->id, fn () => DB::table('domain_events')->where('type', 'room.assigned')->get(['payload'])->toArray());
    expect(json_encode($events))->not->toContain('první')->not->toContain('Jana');
    $log = CompanyContext::run($company->id, fn () => DB::table('action_invocations')->where('command_type', AssignRoom::class)->get(['input', 'result'])->toArray());
    expect(json_encode($log))->not->toContain('první')->not->toContain('druhá')->not->toContain('Jana');
});

it('nabídne lidi a nového člověka založí idempotentně', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Firmy::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'test');
    $existing = People::create($company, 'Jana', '+420731000111');
    $url = assignmentUrl($company->id, $room->roomId);
    $listResponse = $this->withToken($owner['token'])->getJson($url.'/people')->assertOk();
    Kontrakt::odpovida($listResponse, 'GET', '/companies/{company}/rooms/{room}/assignment/people');
    $list = $listResponse->json('people');
    expect(array_column($list, 'id'))->toContain($existing);
    $key = (string) Str::uuid7();
    $create = fn () => $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url.'/people', ['name' => 'Petr Nový']);
    $createdResponse = $create()->assertOk();
    Kontrakt::odpovida($createdResponse, 'POST', '/companies/{company}/rooms/{room}/assignment/people');
    $created = $createdResponse->json('person_id');
    $create()->assertOk()->assertJsonPath('person_id', $created);
    expect(People::load($company, $created)['roles'])->toContain('customer');
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson($url, ['person_id' => $created])->assertOk()->assertJsonPath('person_id', $created);
    $create()->assertOk()->assertJsonPath('person_id', $created);
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson($url.'/people', ['name' => 'Další'])->assertUnprocessable()->assertJsonPath('code', 'room_already_assigned');
});

it('cizí firma ani člen nesmějí lidi číst, vytvořit ani místnost přiřadit', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Firmy::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'test');
    $person = People::create($company, 'Jana', '+420731000111');
    $other = CompanyDetailsApi::owner($this);
    $url = assignmentUrl($company->id, $room->roomId);
    $otherToken = $other['token'];
    $memberToken = SignIns::newUser($this);
    $member = app(AccessTokens::class)->userId($memberToken);
    $user = new User;
    $user->id = $member;
    Firmy::clen($company, $user, 'member');
    foreach ([$otherToken, $memberToken] as $token) {
        $this->withToken($token)->getJson($url.'/people')->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url.'/people', ['name' => 'Nežádoucí'])->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url, ['person_id' => $person])->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url.'/people', [])->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url, [])->assertNotFound();
    }
    expect(Rooms::room($company, $room->roomId)->assigned_room_id)->toBeNull();
});

it('vlastník nesmí přiřadit člověka ani místnost jiné firmy a zápis vyžaduje klíč', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Firmy::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'a');
    $person = People::create($company, 'Jana', '+420731000111');
    $other = CompanyDetailsApi::owner($this);
    $otherCompany = Firmy::find($other['company']);
    $otherRoom = Rooms::hiddenCall($otherCompany, 'b');
    $otherPerson = People::create($otherCompany, 'Petr', '+420731000222');
    $this->withToken($owner['token'])->postJson(assignmentUrl($company->id, $room->roomId), ['person_id' => $person])->assertUnprocessable();
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $room->roomId), ['person_id' => $otherPerson])->assertNotFound();
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $otherRoom->roomId), ['person_id' => $person])->assertNotFound();
    expect(Rooms::room($company, $room->roomId)->assigned_room_id)->toBeNull()
        ->and(Rooms::room($otherCompany, $otherRoom->roomId)->assigned_room_id)->toBeNull();
});

it('seznam lidí vrací stabilní stránky bez vynechání a bez lidí jiné firmy', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Firmy::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'page');
    $ids = [];
    foreach (range(1, 51) as $number) {
        $id = (string) Str::uuid7();
        $ids[] = $id;
        People::run($company, new VlozRadek('persons', [
            'id' => $id, 'company_id' => $company->id, 'kind' => 'individual', 'display_name' => "Člověk {$number}",
        ]));
    }
    $other = Firmy::vytvor('Cizí firma');
    $foreign = People::create($other, 'Cizí člověk', '+420731000222');
    $url = assignmentUrl($company->id, $room->roomId).'/people';
    $first = $this->withToken($owner['token'])->getJson($url)->assertOk();
    $second = $this->withToken($owner['token'])->getJson($url.'?after='.$first->json('next_after'))->assertOk();
    $returned = [...array_column($first->json('people'), 'id'), ...array_column($second->json('people'), 'id')];
    sort($ids);
    expect($first->json('people'))->toHaveCount(50)->and($second->json('people'))->toHaveCount(1)
        ->and($returned)->toBe($ids)->not->toContain($foreign)->and($second->json('next_after'))->toBeNull();
});

it('za odpověď počítá jen odeslané stavy a vrácené zprávy nepočítá do historie', function (string $status, bool $answered) {
    $owner = CompanyDetailsApi::owner($this);
    $company = Firmy::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $incoming = Rooms::receive($company, new IncomingMessage('sms', 'test', 'incoming', 'dotaz', conversationKey: 'status'));
    People::run($company, new VlozRadek('room_messages', [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'room_id' => $incoming->roomId,
        'direction' => 'outbound', 'author_kind' => 'tradesman', 'channel' => 'sms', 'body' => 'odpověď',
        'status' => $status, 'initiated_by' => 'reply', 'reply_to_id' => $incoming->messageId,
        'dispatch_after' => now(), 'local_date' => '2026-11-05', 'send_window' => 'company',
    ]));
    $url = assignmentUrl($company->id, $incoming->roomId);
    $key = (string) Str::uuid7();
    $response = $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url, ['person_id' => $person])->assertOk();
    expect(array_column($response->json('unanswered_messages'), 'id'))->toBe($answered ? [] : [$incoming->messageId])
        ->and($response->json('moved_count'))->toBe($status === 'undone' ? 1 : 2);
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)
        ->postJson(assignmentUrl($company->id, strtoupper($incoming->roomId)), ['person_id' => strtoupper($person)])->assertOk()->assertExactJson($response->json());
    $again = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson($url, ['person_id' => $person])->assertUnprocessable()->assertJsonPath('code', 'room_already_assigned');
    Kontrakt::odpovida($again, 'POST', '/companies/{company}/rooms/{room}/assignment');
    expect(Rooms::message($company, $incoming->messageId)->room_id)->toBe($response->json('room_id'));
})->with([
    ['queued', false], ['undone', false], ['dispatching', false], ['unknown', false],
    ['failed', false], ['withdrawn', false], ['sent', true], ['delivered', true], ['read', true],
]);
