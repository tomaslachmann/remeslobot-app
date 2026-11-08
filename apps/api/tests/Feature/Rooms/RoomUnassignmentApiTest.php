<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Company;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\Actions\UnassignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Users\AccessTokens;
use Illuminate\Support\Str;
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

function unassignmentOutbound(Company $company, string $room, string $replyTo, string $status): string
{
    $id = (string) Str::uuid7();
    People::run($company, new InsertRow('room_messages', [
        'id' => $id, 'company_id' => $company->id, 'room_id' => $room,
        'direction' => 'outbound', 'author_kind' => 'tradesman', 'channel' => 'sms',
        'body' => "Text zprávy {$status}.", 'status' => $status, 'initiated_by' => 'reply',
        'reply_to_id' => $replyTo, 'dispatch_after' => now(), 'local_date' => '2026-11-05', 'send_window' => 'company',
    ]));

    return $id;
}

it('vrátí zprávy původní místnosti a ukáže odeslané i možná odeslané zprávy', function () {
    $owner = CompanyDetailsApi::owner($this);
    $company = Companies::find($owner['company']);
    $person = People::create($company, 'Jana', '+420731000111');
    $original = new IncomingMessage('sms', 'test', 'first', 'Zpráva anonymního rozhovoru.', conversationKey: 'call');
    $source = Rooms::receive($company, $original);
    $own = Rooms::sms($company, '+420731000111', 'Zpráva Jany.');
    $queued = unassignmentOutbound($company, $source->roomId, $source->messageId, 'queued');
    $sent = unassignmentOutbound($company, $source->roomId, $source->messageId, 'sent');
    $possiblySent = unassignmentOutbound($company, $source->roomId, $source->messageId, 'dispatching');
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
        ->assertJsonPath('sent_messages.0.body', 'Text zprávy sent.');
    ApiContract::matches($response, 'DELETE', '/companies/{company}/rooms/{room}/assignment');
    expect(array_column($response->json('sent_messages'), 'id'))->toBe([$sent, $sentWithoutOrigin])
        ->and(array_column($response->json('possibly_sent_messages'), 'id'))->toBe([$possiblySent]);
    $request()->assertExactJson($response->json());

    foreach ([$source->messageId, $queued, $during->messageId] as $id) {
        $message = Rooms::message($company, $id);
        expect($message->room_id)->toBe($source->roomId)->and($message->origin_room_id)->toBeNull();
    }
    foreach ([$own->messageId, $sent, $possiblySent, $sentWithoutOrigin, $unrelated] as $id) {
        expect(Rooms::message($company, $id)->room_id)->toBe($own->roomId);
    }
    expect(Rooms::receive($company, $original)->duplicate)->toBeTrue()
        ->and(Rooms::receive($company, new IncomingMessage('sms', 'test', 'after', 'Po vrácení.', conversationKey: 'call'))->roomId)->toBe($source->roomId);
    $this->withHeader('Idempotency-Key', (string) Str::uuid7())->deleteJson(unassignmentUrl($company->id, $source->roomId))
        ->assertUnprocessable()->assertJsonPath('code', 'room_not_assigned');
    $events = CompanyActions::events($company, 'room.unassigned');
    expect(array_column($events, 'payload'))->toBe([['target_room_id' => $own->roomId]])
        ->and($events)->toContainNoPersonalData(['Text zprávy', 'Jana', '+420731000111']);
});

it('cizí firma nemůže vrátit přiřazení a parťák ho sám neprovede', function () {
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
    $ownerId = app(AccessTokens::class)->userId($owner['token']);
    $result = CompanyActions::run($company, new UnassignRoom($source->roomId), actor: Actor::assistantFor($company->id, $ownerId));
    expect($result->rejectionCode('none'))->toBe('tradesman_required')
        ->and(Rooms::room($company, $source->roomId)->assigned_room_id)->toBe($assigned->data['room_id']);
});
