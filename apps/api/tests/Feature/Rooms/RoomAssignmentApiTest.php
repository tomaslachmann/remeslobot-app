<?php

use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\AuthorKind;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Users\AccessTokens;
use App\Models\User;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Actions\InsertRow;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rooms;
use Tests\Support\Users\SignIns;

function assignmentUrl(string $company, string $room): string
{
    return "/api/companies/{$company}/rooms/{$room}/assignment";
}

function assignmentOutbound(Company $company, string $room, string $replyTo, string $status = 'sent', string $author = 'tradesman', string $origin = 'reply'): void
{
    People::run($company, new InsertRow('room_messages', [
        'id' => (string) Str::uuid7(), 'company_id' => $company->id, 'room_id' => $room,
        'direction' => 'outbound', 'author_kind' => $author, 'channel' => 'sms', 'body' => 'odchozí',
        'status' => $status, 'initiated_by' => $origin, 'reply_to_id' => $replyTo,
        'dispatch_after' => now(), 'local_date' => '2026-11-05', 'send_window' => 'company',
    ]));
}

it('přiřadí člověka a vrátí pouze příchozí zprávy po poslední doručené odpovědi', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'první', conversationKey: 'call'));
    $second = Rooms::receive($company, new IncomingMessage('sms', 'test', 'second', 'druhá', conversationKey: 'call'));
    assignmentOutbound($company, $first->roomId, $second->messageId);
    $third = Rooms::receive($company, new IncomingMessage('sms', 'test', 'third', 'třetí', conversationKey: 'call'));
    assignmentOutbound($company, $first->roomId, $third->messageId, 'queued');
    $key = (string) Str::uuid7();
    $url = assignmentUrl($company->id, $first->roomId);
    $send = fn () => $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url, ['person_id' => $person]);
    $response = $send()->assertOk()->assertJsonPath('person_id', $person)->assertJsonPath('moved_count', 5);
    ApiContract::matches($response, 'POST', '/companies/{company}/rooms/{room}/assignment');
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
    $company = Companies::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'test');
    $existing = People::create($company, 'Jana', '+420731000111');
    $url = assignmentUrl($company->id, $room->roomId);
    $listResponse = $this->withToken($owner['token'])->getJson($url.'/people')->assertOk();
    ApiContract::matches($listResponse, 'GET', '/companies/{company}/rooms/{room}/assignment/people');
    $list = $listResponse->json('people');
    expect(array_column($list, 'id'))->toContain($existing);
    $key = (string) Str::uuid7();
    $create = fn () => $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url.'/people', ['name' => 'Petr Nový']);
    $createdResponse = $create()->assertOk();
    ApiContract::matches($createdResponse, 'POST', '/companies/{company}/rooms/{room}/assignment/people');
    $created = $createdResponse->json('person_id');
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)
        ->postJson($url.'/people', ['name' => "Petr\0Nový"])->assertUnprocessable()->assertJsonPath('code', 'invalid_input');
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
    $company = Companies::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'test');
    $person = People::create($company, 'Jana', '+420731000111');
    $other = CompanyDetailsApi::owner($this);
    $url = assignmentUrl($company->id, $room->roomId);
    $otherToken = $other['token'];
    $memberToken = SignIns::newUser($this);
    $member = app(AccessTokens::class)->userId($memberToken);
    $user = new User;
    $user->id = $member;
    Companies::addMember($company, $user, 'member');
    foreach ([$otherToken, $memberToken] as $token) {
        $this->withToken($token)->getJson($url.'/people')->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url.'/people', ['name' => 'Nežádoucí'])->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url, ['person_id' => $person])->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url.'/people', [])->assertNotFound();
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())->postJson($url, [])->assertNotFound();
    }
    // Firmu ověří `ActForCompany` před `idempotent`, roli až kontrola po klíči.
    $this->flushHeaders();
    $this->withToken($memberToken)->postJson($url.'/people', ['name' => 'Nežádoucí'])->assertUnprocessable();
    $this->withToken($otherToken)->postJson($url.'/people', ['name' => 'Nežádoucí'])->assertNotFound();
    expect(Rooms::room($company, $room->roomId)->assigned_room_id)->toBeNull();
});

it('vlastník nesmí přiřadit člověka ani místnost jiné firmy a zápis vyžaduje klíč', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'a');
    $person = People::create($company, 'Jana', '+420731000111');
    $other = CompanyDetailsApi::owner($this);
    $otherCompany = Companies::find($other['company']);
    $otherRoom = Rooms::hiddenCall($otherCompany, 'b');
    $otherPerson = People::create($otherCompany, 'Petr', '+420731000222');
    $this->withToken($owner['token'])->postJson(assignmentUrl($company->id, $room->roomId), ['person_id' => $person])->assertUnprocessable();
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $room->roomId), ['person_id' => $otherPerson])->assertNotFound();
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $otherRoom->roomId), ['person_id' => $person])->assertNotFound();
    $foreignPeople = assignmentUrl($company->id, $otherRoom->roomId).'/people';
    $this->withToken($owner['token'])->getJson($foreignPeople)->assertNotFound();
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson($foreignPeople, ['name' => 'Nežádoucí'])->assertNotFound();
    expect(People::count($company))->toBe(1)->and(People::count($otherCompany))->toBe(1);
    expect(Rooms::room($company, $room->roomId)->assigned_room_id)->toBeNull()
        ->and(Rooms::room($otherCompany, $otherRoom->roomId)->assigned_room_id)->toBeNull();
});

it('seznam lidí vrací stabilní stránky bez vynechání a bez lidí jiné firmy', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $room = Rooms::hiddenCall($company, 'page');
    $ids = [];
    foreach (range(1, 51) as $number) {
        $id = (string) Str::uuid7();
        $ids[] = $id;
        People::run($company, new InsertRow('persons', [
            'id' => $id, 'company_id' => $company->id, 'kind' => 'individual', 'display_name' => "Člověk {$number}",
        ]));
    }
    $other = Companies::create('Cizí firma');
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
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $incoming = Rooms::receive($company, new IncomingMessage('sms', 'test', 'incoming', 'dotaz', conversationKey: 'status'));
    assignmentOutbound($company, $incoming->roomId, $incoming->messageId, $status);
    $url = assignmentUrl($company->id, $incoming->roomId);
    $key = (string) Str::uuid7();
    $response = $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)->postJson($url, ['person_id' => $person])->assertOk();
    expect(array_column($response->json('unanswered_messages'), 'id'))->toBe($answered ? [] : [$incoming->messageId])
        ->and($response->json('moved_count'))->toBe($status === 'undone' ? 1 : 2);
    $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)
        ->postJson(assignmentUrl($company->id, strtoupper($incoming->roomId)), ['person_id' => strtoupper($person)])->assertOk()->assertExactJson($response->json());
    $again = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson($url, ['person_id' => $person])->assertUnprocessable()->assertJsonPath('code', 'room_already_assigned');
    ApiContract::matches($again, 'POST', '/companies/{company}/rooms/{room}/assignment');
    expect(Rooms::message($company, $incoming->messageId)->room_id)->toBe($response->json('room_id'));
})->with([
    ['queued', false], ['undone', false], ['dispatching', false], ['unknown', false],
    ['failed', false], ['withdrawn', false], ['sent', true], ['delivered', true], ['read', true],
]);

it('za odpověď počítá původ reply a tradesman bez ohledu na autora, připomínku parťáka ani šablonu předání ne', function (string $author, string $origin, bool $answered) {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $incoming = Rooms::receive($company, new IncomingMessage('sms', 'test', 'incoming', 'dotaz', conversationKey: 'origin'));
    assignmentOutbound($company, $incoming->roomId, $incoming->messageId, 'sent', $author, $origin);
    $response = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $incoming->roomId), ['person_id' => $person])->assertOk();
    expect(array_column($response->json('unanswered_messages'), 'id'))->toBe($answered ? [] : [$incoming->messageId]);
})->with([
    'řemeslník píše sám' => ['tradesman', 'tradesman', true],
    'řemeslník odpovídá' => ['tradesman', 'reply', true],
    'parťák odpovídá' => ['assistant', 'reply', true],
    'diktát řemeslníka' => ['assistant', 'tradesman', true],
    'připomínka parťáka' => ['assistant', 'assistant', false],
    'řemeslník s původem parťáka' => ['tradesman', 'assistant', false],
    'šablona předání (#529)' => ['assistant', 'handoff', false],
    'šablona „ověřím a ozvu se“ (#529)' => ['assistant', 'reply_pending', false],
]);

it('šablona místo odpovědi nekryje novější zprávu, starší odpověď Báry i řemeslníka kryje dál (#529)', function (string $author, string $answer, string $template) {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'první', conversationKey: 'handoff'));
    assignmentOutbound($company, $first->roomId, $first->messageId, 'delivered', $author, $answer);
    $second = Rooms::receive($company, new IncomingMessage('sms', 'test', 'second', 'druhá', conversationKey: 'handoff'));
    assignmentOutbound($company, $first->roomId, $second->messageId, 'delivered', 'assistant', $template);
    $response = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $first->roomId), ['person_id' => $person])->assertOk();
    expect(array_column($response->json('unanswered_messages'), 'id'))->toBe([$second->messageId]);
})->with([
    'odpověď Báry, pak předání' => ['assistant', 'reply', 'handoff'],
    'zpráva řemeslníka, pak předání' => ['tradesman', 'tradesman', 'handoff'],
    'odpověď Báry, pak „ověřím a ozvu se“' => ['assistant', 'reply', 'reply_pending'],
    'zpráva řemeslníka, pak „ověřím a ozvu se“' => ['tradesman', 'tradesman', 'reply_pending'],
]);

it('doručená odpověď kryje všechny starší zprávy, ne jen tu z reply_to_id', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'první', conversationKey: 'covers'));
    Rooms::receive($company, new IncomingMessage('sms', 'test', 'second', 'druhá', conversationKey: 'covers'));
    Rooms::receive($company, new IncomingMessage('sms', 'test', 'third', 'třetí', conversationKey: 'covers'));
    assignmentOutbound($company, $first->roomId, $first->messageId, 'delivered');
    $response = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $first->roomId), ['person_id' => $person])->assertOk()->assertJsonPath('moved_count', 4);
    expect($response->json('unanswered_messages'))->toBe([]);
});

it('rozhoduje poslední doručená odpověď, ne první', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $first = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'první', conversationKey: 'latest'));
    assignmentOutbound($company, $first->roomId, $first->messageId, 'delivered');
    $second = Rooms::receive($company, new IncomingMessage('sms', 'test', 'second', 'druhá', conversationKey: 'latest'));
    assignmentOutbound($company, $first->roomId, $second->messageId, 'delivered');
    $response = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $first->roomId), ['person_id' => $person])->assertOk();
    expect($response->json('unanswered_messages'))->toBe([]);
});

it('jako bez odpovědi vykáže jen zprávu zákazníka, ne příchozí zprávu vloženou řemeslníkem', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $customer = Rooms::receive($company, new IncomingMessage('sms', 'test', 'customer', 'od zákazníka', conversationKey: 'shared'));
    Rooms::receive($company, new IncomingMessage('sms', 'test', 'shared', 'sdíleno řemeslníkem', conversationKey: 'shared', authorKind: AuthorKind::Tradesman));
    $response = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $customer->roomId), ['person_id' => $person])->assertOk()->assertJsonPath('moved_count', 2);
    expect(array_column($response->json('unanswered_messages'), 'id'))->toBe([$customer->messageId]);
});

it('založení člověka odmítne místnost, která už svého člověka má', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $known = Rooms::sms($company, '+420731000111');
    $room = Rooms::room($company, $known->roomId);
    expect($room->person_id)->toBe($person)->and($room->assigned_room_id)->toBeNull();
    $rejected = $this->withToken($owner['token'])->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->postJson(assignmentUrl($company->id, $known->roomId).'/people', ['name' => 'Nežádoucí'])
        ->assertUnprocessable()->assertJsonPath('code', 'room_already_assigned');
    ApiContract::matches($rejected, 'POST', '/companies/{company}/rooms/{room}/assignment/people');
    expect(People::count($company))->toBe(1);
});
