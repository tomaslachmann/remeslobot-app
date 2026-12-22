<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Ceiling\VerdictCeiling;
use App\Domain\Actions\Risk\Verdict;
use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\Outbound\Actions\ClaimMessage;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Users\AccessTokens;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Actions\InsertRow;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\People;
use Tests\Support\Rooms;

function unassignmentUrl(string $company, string $room): string
{
    return "/api/companies/{$company}/rooms/{$room}/assignment";
}

function unassignmentOutbound(Company $company, string $room, string $replyTo, string $status, ?string $dispatchedFrom = null, string $author = 'tradesman'): string
{
    $id = (string) Str::uuid7();
    People::run($company, new InsertRow('room_messages', [
        'id' => $id, 'company_id' => $company->id, 'room_id' => $room,
        'direction' => 'outbound', 'author_kind' => $author, 'channel' => 'sms',
        'body' => "Text zprávy {$status}.", 'status' => $status, 'initiated_by' => 'reply',
        'reply_to_id' => $replyTo, 'dispatch_after' => now()->subMinute(), 'local_date' => '2026-11-05', 'send_window' => 'company',
        'dispatched_room_id' => $dispatchedFrom,
    ]));

    return $id;
}

function unassignmentDelete(mixed $test, string $token, Company $company, string $room): TestResponse
{
    return $test->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())
        ->deleteJson(unassignmentUrl($company->id, $room));
}

it('vrátí zprávy původní místnosti a další zprávu rozhovoru pošle zase do ní', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $original = new IncomingMessage('sms', 'test', 'first', 'Zpráva anonymního rozhovoru.', conversationKey: 'call');
    $source = Rooms::receive($company, $original);
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $queued = unassignmentOutbound($company, $source->roomId, $source->messageId, 'queued');
    expect(CompanyActions::run($company, new AssignRoom($source->roomId, $person))->ok())->toBeTrue();
    $during = Rooms::receive($company, new IncomingMessage('sms', 'test', 'during', 'Během přiřazení.', conversationKey: 'call'));
    $sentWithoutOrigin = unassignmentOutbound($company, $own->roomId, $during->messageId, 'delivered');
    $unrelated = unassignmentOutbound($company, $own->roomId, $own->messageId, 'sent');

    $key = (string) Str::uuid7();
    $request = fn () => $this->withToken($owner['token'])->withHeader('Idempotency-Key', $key)
        ->deleteJson(unassignmentUrl($company->id, $source->roomId));
    $response = $request()->assertOk()
        ->assertJsonPath('room_id', $source->roomId)
        ->assertJsonPath('target_room_id', $own->roomId)
        ->assertJsonPath('moved_count', 3)
        ->assertJsonPath('sent_messages.0.body', 'Text zprávy delivered.')
        ->assertJsonPath('possibly_sent_messages', [])
        ->assertJsonPath('withdrawn_messages', []);
    ApiContract::matches($response, 'DELETE', '/companies/{company}/rooms/{room}/assignment');
    expect(array_column($response->json('sent_messages'), 'id'))->toBe([$sentWithoutOrigin]);
    $request()->assertExactJson($response->json());

    foreach ([$source->messageId, $queued, $during->messageId] as $id) {
        $message = Rooms::message($company, $id);
        expect($message->room_id)->toBe($source->roomId)->and($message->origin_room_id)->toBeNull();
    }
    foreach ([$own->messageId, $sentWithoutOrigin, $unrelated] as $id) {
        expect(Rooms::message($company, $id)->room_id)->toBe($own->roomId);
    }
    expect(Rooms::receive($company, $original)->duplicate)->toBeTrue()
        ->and(Rooms::receive($company, new IncomingMessage('sms', 'test', 'after', 'Po vrácení.', conversationKey: 'call'))->roomId)->toBe($source->roomId);
    $this->withHeader('Idempotency-Key', (string) Str::uuid7())->deleteJson(unassignmentUrl($company->id, $source->roomId))
        ->assertUnprocessable()->assertJsonPath('code', 'room_not_assigned');
    $events = CompanyActions::events($company, 'room.unassigned');
    expect(array_column($events, 'payload'))->toEqual([[
        'target_room_id' => $own->roomId,
        'person_id' => $person,
        'reopened_input_ids' => [],
        'turn_input_ids' => [$during->messageId],
        'unanswered_input_ids' => [$source->messageId, $during->messageId],
        'unassigned_at_ms' => $events[0]['payload']['unassigned_at_ms'],
        'assigned_at_ms' => $events[0]['payload']['assigned_at_ms'],
        'message_ids' => [$queued, $sentWithoutOrigin],
    ]])
        ->and($events)->toContainNoPersonalData(['Text zprávy', 'Jana', '+420731000111']);
});

it('zpráva, která odešla z původní místnosti před přiřazením, se vrátí a v přehledu není', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'Dotaz.', conversationKey: 'call'));
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $claimed = unassignmentOutbound($company, $source->roomId, $source->messageId, 'queued');
    expect(CompanyActions::run($company, new ClaimMessage($claimed))->data['outcome'])->toBe('dispatching');
    $sent = unassignmentOutbound($company, $source->roomId, $source->messageId, 'sent', dispatchedFrom: $source->roomId);
    expect(CompanyActions::run($company, new AssignRoom($source->roomId, $person))->ok())->toBeTrue();

    unassignmentDelete($this, $owner['token'], $company, $source->roomId)->assertOk()
        ->assertJsonPath('moved_count', 3)
        ->assertJsonPath('sent_messages', [])
        ->assertJsonPath('possibly_sent_messages', []);

    foreach ([$claimed, $sent] as $id) {
        $message = Rooms::message($company, $id);
        expect($message->room_id)->toBe($source->roomId)->and($message->origin_room_id)->toBeNull();
    }
    expect(Rooms::message($company, $own->messageId)->room_id)->toBe($own->roomId);
});

it('zpráva, která odešla až z místnosti přiřazeného člověka, u něj zůstane a je v přehledu', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'Dotaz.', conversationKey: 'call'));
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $claimed = unassignmentOutbound($company, $source->roomId, $source->messageId, 'queued');
    $sent = unassignmentOutbound($company, $source->roomId, $source->messageId, 'sent', dispatchedFrom: $own->roomId);
    expect(CompanyActions::run($company, new AssignRoom($source->roomId, $person))->ok())->toBeTrue()
        ->and(CompanyActions::run($company, new ClaimMessage($claimed))->data['outcome'])->toBe('dispatching');

    $response = unassignmentDelete($this, $owner['token'], $company, $source->roomId)->assertOk()
        ->assertJsonPath('moved_count', 1);

    expect(array_column($response->json('sent_messages'), 'id'))->toBe([$sent])
        ->and(array_column($response->json('possibly_sent_messages'), 'id'))->toBe([$claimed])
        ->and(Rooms::message($company, $sent)->room_id)->toBe($own->roomId)
        ->and(Rooms::message($company, $claimed)->room_id)->toBe($own->roomId)
        ->and(Rooms::message($company, $source->messageId)->room_id)->toBe($source->roomId);
});

it('zařazená odpověď na vrácený vstup se zastaví a neodejde, už odeslaná zůstane', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'Dotaz.', conversationKey: 'call'));
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    expect(CompanyActions::run($company, new AssignRoom($source->roomId, $person))->ok())->toBeTrue();
    $queued = unassignmentOutbound($company, $own->roomId, $source->messageId, 'queued', author: 'assistant');
    $sent = unassignmentOutbound($company, $own->roomId, $source->messageId, 'sent', dispatchedFrom: $own->roomId);
    $janaReply = unassignmentOutbound($company, $own->roomId, $own->messageId, 'queued');

    $response = unassignmentDelete($this, $owner['token'], $company, $source->roomId)->assertOk()
        ->assertJsonPath('moved_count', 1)
        ->assertJsonPath('withdrawn_messages.0.body', 'Text zprávy queued.');
    ApiContract::matches($response, 'DELETE', '/companies/{company}/rooms/{room}/assignment');

    $stopped = Rooms::message($company, $queued);
    expect(array_column($response->json('withdrawn_messages'), 'id'))->toBe([$queued])
        ->and(array_column($response->json('sent_messages'), 'id'))->toBe([$sent])
        ->and($stopped->status)->toBe(OutboundStatus::Withdrawn)
        ->and($stopped->status_reason)->toBe(UnassignRoom::REPLY_WITHDRAWN)
        ->and($stopped->room_id)->toBe($own->roomId)
        ->and(Rooms::message($company, $sent)->status)->toBe(OutboundStatus::Sent)
        ->and(Rooms::message($company, $sent)->room_id)->toBe($own->roomId)
        ->and(Rooms::message($company, $janaReply)->status)->toBe(OutboundStatus::Queued)
        ->and(CompanyActions::run($company, new ClaimMessage($queued))->data['outcome'])->toBe('skipped')
        ->and(Rooms::message($company, $queued)->status)->toBe(OutboundStatus::Withdrawn);
});

it('text, který řemeslník napsal sám, se nezastaví a tah nevyžádá', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'Dotaz.', conversationKey: 'call'));
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    expect(CompanyActions::run($company, new AssignRoom($source->roomId, $person))->ok())->toBeTrue();
    $written = unassignmentOutbound($company, $own->roomId, $source->messageId, 'queued');

    unassignmentDelete($this, $owner['token'], $company, $source->roomId)->assertOk()
        ->assertJsonPath('withdrawn_messages', []);

    $message = Rooms::message($company, $written);
    expect($message->status)->toBe(OutboundStatus::Queued)
        ->and($message->room_id)->toBe($own->roomId)
        ->and(CompanyActions::events($company, 'room.unassigned')[0]['payload']['reopened_input_ids'])->toBe([]);
});

it('zpráva, kterou poskytovatel z místnosti přiřazeného člověka odmítl, se vrátí a v přehledu není', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $source = Rooms::receive($company, new IncomingMessage('sms', 'test', 'first', 'Dotaz.', conversationKey: 'call'));
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $failed = unassignmentOutbound($company, $source->roomId, $source->messageId, 'failed', dispatchedFrom: $own->roomId);
    $failedAtSource = unassignmentOutbound($company, $source->roomId, $source->messageId, 'failed', dispatchedFrom: $source->roomId);
    expect(CompanyActions::run($company, new AssignRoom($source->roomId, $person))->ok())->toBeTrue();

    unassignmentDelete($this, $owner['token'], $company, $source->roomId)->assertOk()
        ->assertJsonPath('moved_count', 3)
        ->assertJsonPath('sent_messages', [])
        ->assertJsonPath('possibly_sent_messages', []);

    foreach ([$failed, $failedAtSource] as $id) {
        $message = Rooms::message($company, $id);
        expect($message->room_id)->toBe($source->roomId)->and($message->origin_room_id)->toBeNull();
    }
});

it('cizí firma nemůže vrátit přiřazení a parťák ho bez potvrzení neprovede', function () {
    $owner = CompanyDetailsApi::owner($this);
    $foreign = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $source = Rooms::hiddenCall($company, 'test');
    $person = People::create($company, 'Jana', '+420731000111');
    $assigned = CompanyActions::run($company, new AssignRoom($source->roomId, $person));

    foreach ([[$foreign['token'], $company->id], [$foreign['token'], $foreign['company']]] as [$token, $companyId]) {
        $this->withToken($token)->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->deleteJson(unassignmentUrl($companyId, $source->roomId))->assertNotFound();
    }
    $assistant = Actor::assistantFor($company->id, app(AccessTokens::class)->userId($owner['token']));
    $result = CompanyActions::run($company, new UnassignRoom($source->roomId), actor: $assistant->under(VerdictCeiling::gate(Verdict::ExecuteAndNotify, $person, true)));
    expect($result->rejectionCode('none'))->toBe(VerdictCeiling::ABOVE_CEILING)
        ->and($result->data['risk_class'])->toBe('always_confirm')
        ->and(Rooms::room($company, $source->roomId)->assigned_room_id)->toBe($assigned->data['room_id']);

    // Schválený příkaz: souhlas řemeslníka parťákovi vrácení dovolí.
    expect(CompanyActions::run($company, new UnassignRoom($source->roomId), actor: $assistant->under(VerdictCeiling::explicit()))->ok())->toBeTrue()
        ->and(Rooms::room($company, $source->roomId)->assigned_room_id)->toBeNull();
});
