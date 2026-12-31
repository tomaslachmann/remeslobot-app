<?php

use App\Domain\Actions\Actor;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Events\EventConsumers;
use App\Domain\Proposals\SettlementOutcome;
use App\Domain\Rooms\Actions\AssignRoom;
use App\Domain\Rooms\IncomingMessage;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Rooms\Outbound\Rechecks\CustomerWrote\CustomerWroteRecheck;
use App\Domain\Rooms\RoomCustomer;
use App\Support\Tenancy\CompanyContext;
use App\Support\Tenancy\Connections;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\People;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

uses(CleanDatabase::class);
beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('schválené opakované odeslání původní místnosti projde i po přesunu', function () {
    [$company] = Companies::two();
    Outbound::at('2026-11-03 10:00');
    $person = People::create($company, 'Jana', '+420731000111');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'h', 'H', conversationKey: 'h'));
    $message = Outbound::queued($company, Outbound::send($company, $hidden->roomId, new HandoffTemplate, InitiatedBy::Reply, $hidden->messageId));
    DB::connection(Connections::OWNER)->table('room_messages')->where('id', $message->id)->update(['status' => 'unknown']);
    $proposal = Proposals::approval($company, $hidden->roomId, ['type' => 'resend_message', 'input' => ['message_id' => $message->id, 'person_id' => null]]);
    CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));
    expect(CompanyContext::run($company->id, fn () => app(CustomerOutbox::class)->resendable($hidden->roomId, $message->id, null)))->toBeTrue();
    Proposals::answer($company, Proposals::tradesman($company), $proposal, ['decision' => 'approve']);
    app(EventConsumers::class)->run();
    expect(Proposals::load($company, $proposal)->outcome)->toBe(SettlementOutcome::Approved)
        ->and(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Queued)
        ->and(Outbound::message($company, $message->id)->attempt)->toBe(2);
});

it('přeověření urgence vidí i přesunutou příchozí zprávu zákazníka', function () {
    [$company] = Companies::two();
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($company, 'sms');
    $person = Outbound::roomPerson($company, $message->room_id);
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'h', 'H', conversationKey: 'h'));
    CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));
    expect(CompanyContext::run($company->id, fn () => app(CustomerWroteRecheck::class)->stillValid($message)))->toBeFalse();
    Outbound::dispatch('2026-11-03 10:02');
    expect(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Withdrawn)
        ->and(Outbound::sms())->toBe([]);
});

it('zmizelá místnost neblokuje hranici odchozích zpráv', function () {
    [$company] = Companies::two();
    $gone = (string) Str::uuid7();
    $input = (string) Str::uuid7();
    $outbox = app(CustomerOutbox::class);
    CompanyContext::run($company->id, function () use ($outbox, $gone, $input) {
        expect($outbox->canReplyTo($gone, $input))->toBeFalse()
            ->and($outbox->resendable($gone, $input, null))->toBeFalse()
            ->and($outbox->offer($gone)->channels)->toBe([]);
    });
    $result = $outbox->send(Actor::assistant($company->id), $gone, Outbound::rendered(HandoffTemplate::NAME), InitiatedBy::Reply, null, 'gone-room', $input);
    expect($result->data['code'] ?? null)->toBe('input_gone');
    $good = Rooms::sms($company, '+420731000111', 'další zákazník');
    $next = $outbox->send(Actor::assistant($company->id), $good->roomId, Outbound::rendered(HandoffTemplate::NAME), InitiatedBy::Reply, null, 'good-room', $good->messageId);
    expect($next->ok())->toBeTrue();
});

it('po přiřazení jde čekající odpověď na číslo Jany a staré ID poskytuje její údaje', function () {
    [$company] = Companies::two();
    Outbound::at('2026-11-03 10:00');
    $person = People::create($company, 'Jana', '+420731000111');
    $hidden = Rooms::receive($company, new IncomingMessage('sms', 'test', 'h', 'H', conversationKey: 'h'));
    $message = Outbound::queued($company, Outbound::send($company, $hidden->roomId, new HandoffTemplate, InitiatedBy::Reply, $hidden->messageId));
    $assigned = CompanyActions::run($company, new AssignRoom($hidden->roomId, $person));
    CompanyContext::run($company->id, function () use ($hidden, $person, $message) {
        $outbox = app(CustomerOutbox::class);
        expect(RoomCustomer::of($hidden->roomId))->toBe($person)
            ->and($outbox->canReplyTo($hidden->roomId, $hidden->messageId))->toBeTrue()
            ->and($outbox->offer($hidden->roomId)->channels)->toContain('sms')
            ->and($outbox->resendable($hidden->roomId, $message->id, null))->toBeFalse();
    });
    Outbound::dispatch('2026-11-03 10:02');
    expect(Outbound::message($company, $message->id)->room_id)->toBe($assigned->data['room_id'])
        ->and(Outbound::message($company, $message->id)->status)->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms()[0]['phone'])->toBe('+420731000111');
});
