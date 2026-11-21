<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Company\Company;
use App\Domain\People\Actions\MergePersons;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Room;
use App\Domain\Rooms\RoomMessage;
use App\Domain\Rooms\RoomRedirect;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Šev 1 (#1112): krok sloučení lidí pro místnosti a zprávy přes `MergePersons`.
 *
 * | Situace | Výsledek |
 * |---|---|
 * | oba mají místnost se zprávami | výsledný má jednu místnost se všemi zprávami v pořadí `(created_at, id)` |
 * | sloučený je autorem zpráv, i v cizí místnosti | autorem je výsledný, zpráva v cizí místnosti zůstane |
 * | výsledný místnost ještě nemá | vznikne a zprávy přejdou do ní |
 * | další zpráva přes číslo, starou místnost i anonymní rozhovor přiřazený sloučenému | skončí v místnosti výsledného |
 * | opakované doručení zprávy po sloučení (SMS, výloha s ID sloučeného) | táž zpráva, ne `provider_message_conflict` |
 * | návrh „Poslat znovu?“ z prostřední místnosti po přesunu A→B→C | jde schválit |
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function mergeRooms(Company $company, string $from, string $into): Result
{
    return CompanyActions::run($company, new MergePersons($from, $into), actor: Actor::tradesman($company->id, Proposals::tradesman($company)));
}

/** @return list<string> ID zpráv místnosti v pořadí `(created_at, id)` */
function mergedRoomMessages(Company $company, string $roomId): array
{
    return CompanyContext::run($company->id, fn () => RoomMessage::query()->where('room_id', $roomId)->orderBy('created_at')->orderBy('id')->pluck('id')->all());
}

it('po sloučení má výsledný člověk jednu místnost se všemi zprávami v pořadí (created_at, id) a je jejich autorem', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $neighbour = People::create($company, 'Petr Novák', '+420777000333');
    Outbound::at('2026-11-03 10:00');
    $first = Rooms::sms($company, '+420777000111', 'Dobrý den.');
    // Sloučený napsal i do cizí místnosti (soused): ta zůstane, jen autor bude výsledný.
    $elsewhere = Rooms::sms($company, '+420777000222', 'Za souseda.', roomPersonId: $neighbour);
    Outbound::at('2026-11-03 10:05');
    $second = Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.');
    Outbound::at('2026-11-03 10:10');
    $third = Rooms::sms($company, '+420777000111', 'A ještě jedna věc.');

    expect(mergeRooms($company, $from, $into)->ok())->toBeTrue();

    $old = Rooms::room($company, (string) $second->roomId);
    expect(mergedRoomMessages($company, (string) $first->roomId))->toBe([$first->messageId, $second->messageId, $third->messageId])
        ->and(mergedRoomMessages($company, (string) $second->roomId))->toBe([])
        ->and($old->assigned_room_id)->toBe($first->roomId)
        ->and(Rooms::message($company, (string) $second->messageId))->author_person_id->toBe($into)->origin_room_id->toBe($second->roomId)
        ->and(Rooms::message($company, (string) $elsewhere->messageId))->author_person_id->toBe($into)->room_id->toBe($elsewhere->roomId)
        ->and(CompanyContext::run($company->id, fn () => RoomMessage::query()->where('author_person_id', $from)->count()))->toBe(0);
});

it('výsledný člověk ještě místnost nemá: vznikne a zprávy sloučeného přejdou do ní', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $only = Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.');

    expect(mergeRooms($company, $from, $into)->ok())->toBeTrue();

    $target = CompanyContext::run($company->id, fn () => Room::query()->where('person_id', $into)->firstOrFail());
    expect(mergedRoomMessages($company, $target->id))->toBe([$only->messageId])
        ->and(Rooms::room($company, (string) $only->roomId)->assigned_room_id)->toBe($target->id);
});

it('další zpráva přes číslo sloučeného, jeho starou místnost i anonymní rozhovor přiřazený jemu skončí v místnosti výsledného', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    $target = Rooms::sms($company, '+420777000111', 'Dobrý den.');
    $own = Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.');
    $hidden = Rooms::hiddenCall($company, 'call-1');
    expect(CompanyActions::run($company, new AssignRoom((string) $hidden->roomId, $from))->ok())->toBeTrue();

    expect(mergeRooms($company, $from, $into)->ok())->toBeTrue();
    $bySms = Rooms::sms($company, '+420777000222', 'Zase já.');
    $byRoom = Rooms::sms($company, null, 'Přes starou místnost.', roomPersonId: $from);
    $byCall = Rooms::hiddenCall($company, 'call-1', 'Zase z hovoru.');

    expect([$bySms->roomId, $byRoom->roomId, $byCall->roomId])->toBe([$target->roomId, $target->roomId, $target->roomId])
        ->and(CompanyContext::run($company->id, fn () => RoomRedirect::merged((string) $target->roomId)))->toEqualCanonicalizing([$target->roomId, $own->roomId, $hidden->roomId]);
});

it('opakované doručení zprávy po sloučení vrátí tutéž zprávu, ne konflikt', function () {
    $company = Companies::create('Hájek podlahy');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $from = People::create($company, 'Jana H.', '+420777000222');
    Rooms::sms($company, '+420777000111', 'Dobrý den.');
    $sms = Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.', id: 'sms-1');
    $storefront = new IncomingMessage('storefront', 'storefront', 'web-1', 'Dotaz z výlohy.', senderPersonId: $from);
    $web = Rooms::receive($company, $storefront);

    expect(mergeRooms($company, $from, $into)->ok())->toBeTrue();
    $smsAgain = Rooms::sms($company, '+420777000222', 'Píšu z druhého čísla.', id: 'sms-1');
    $webAgain = Rooms::receive($company, $storefront);

    expect($smsAgain)->rejected->toBeNull()->duplicate->toBeTrue()->messageId->toBe($sms->messageId)
        ->and($webAgain)->rejected->toBeNull()->duplicate->toBeTrue()->messageId->toBe($web->messageId);
});

it('návrh „Poslat znovu?“ založený v prostřední místnosti po přesunu A→B→C jde schválit', function () {
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $into = People::create($company, 'Jana Horáková', '+420777000111');
    $customer = Outbound::customer($company, 'email', '+420777000222');
    $thread = Rooms::receive($company, new IncomingMessage('email', 'postmark', (string) Str::uuid7(), 'Dotaz bez adresy.', conversationKey: 'thread-1'));
    $message = Outbound::queued($company, Outbound::send($company, (string) $thread->roomId, new ReminderTemplate, InitiatedBy::Assistant));
    expect(CompanyActions::run($company, new AssignRoom((string) $thread->roomId, $customer['person']))->ok())->toBeTrue();
    TestTransport::$send = 'timeout';
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute));
    }
    [$asked] = Outbound::proposals($company);
    expect($asked->subject_id)->toBe($customer['room']);

    expect(mergeRooms($company, $customer['person'], $into)->ok())->toBeTrue();
    Proposals::answer($company, Proposals::tradesman($company), $asked->id, ['decision' => 'approve']);
    $moved = Outbound::message($company, $message->id);
    $result = CompanyActions::run($company, new RequeueMessage($message->id, $asked->id));

    expect($moved->origin_room_id)->toBe($thread->roomId)
        ->and($moved->room_id)->not->toBe($customer['room'])
        ->and($result->ok())->toBeTrue()
        ->and(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Queued);
});
