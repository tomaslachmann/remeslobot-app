<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Actions\RequeueMessage;
use App\Domain\Rooms\Outbound\ApprovedReply;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Outbound;
use Tests\Support\Outbound\RefusingResendQuestion;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Proposals;
use Tests\Support\Rooms;

/*
 * Poskytovatel neodpověděl (#36, ADR 0038): stav neznámé, dohledání u poskytovatele, nikdy nové
 * odeslání naslepo; když ani dohledání neukáže výsledek, rozhodne řemeslník (bod 5).
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('poskytovatel neodpověděl (timeout): stav neznámé, dohledání u poskytovatele, žádné nové odeslání naslepo', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';

    Outbound::dispatch('2026-11-03 10:01');
    $unknown = Outbound::message($a, $message->id);
    Outbound::dispatch('2026-11-03 10:02');

    expect($unknown->status)->toBe(OutboundStatus::Unknown)
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(TestTransport::$lookedUp)->toHaveCount(1)
        ->and(TestTransport::$lookedUp[0]->reference)->toBe("{$message->id}:1")
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Unknown);
});

it('dohledání ukáže, že zpráva odešla: stav odesláno, bez otázky (krok v deníku: MessageStepsTest)', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');
    TestTransport::$lookup = 'sent';

    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->provider_message_id->toBe("{$message->id}:1")
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(Outbound::proposals($a))->toBe([]);
});

it('stav neznámé a ani dohledání neukáže výsledek: vznikne otázka „Nevím, jestli … došla. Poslat znovu?“ a nic se znovu nepošle', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');

    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 1));
    }
    $proposals = Outbound::proposals($a);

    expect(TestTransport::$lookedUp)->toHaveCount(Dispatcher::LOOKUPS)
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Unknown)->lookups->toBe(Dispatcher::LOOKUPS)
        ->and($proposals)->toHaveCount(1)
        ->and($proposals[0])->type->toBe('approval')->subject_id->toBe($message->room_id)
        // Jen odkazy, větu složí aplikace; jméno zákazníka se do návrhu nekopíruje (rozhodnutí zakladatele 3. 11. 2026).
        ->and($proposals[0]->payload)->toEqual([
            'command' => ['type' => 'resend_message', 'input' => ['message_id' => $message->id, 'person_id' => Outbound::roomPerson($a, $message->room_id)]],
        ]);
});

it('otázka „Poslat znovu?“ se nezaloží (odmítnutí výsledkem): poslední dohledání se nezapočte a další běh se zeptá znovu', function () {
    $a = Companies::create('Hájek podlahy');
    RefusingResendQuestion::bind();
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');

    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 1));
    }
    $refused = Outbound::message($a, $message->id)->lookups;
    RefusingResendQuestion::$refuse = false;
    Outbound::dispatch('2026-11-03 10:10');

    expect($refused)->toBe(Dispatcher::LOOKUPS - 1)
        ->and(Outbound::message($a, $message->id)->lookups)->toBe(Dispatcher::LOOKUPS)
        ->and(Outbound::proposals($a))->toHaveCount(1);
});

it('poskytovatel zprávu odmítl: stav selhalo, nic se neopakuje', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'failed';

    Outbound::dispatch('2026-11-03 10:01');
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Failed)
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(TestTransport::$lookedUp)->toBe([]);
});

it('odeslání selže s důvodem od transportu: důvod je ve zprávě i v události změny stavu (#396)', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'failed';
    TestTransport::$failure = 'no_address';

    Outbound::dispatch('2026-11-03 10:01');
    $changes = array_values(array_filter(
        CompanyActions::events($a, 'room.message_status_changed'),
        fn (array $event) => $event['aggregate_id'] === $message->id,
    ));

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('no_address')
        ->and(array_map(fn (array $event) => [$event['payload']['status'], $event['payload']['reason']], $changes))
        ->toBe([['dispatching', null], ['failed', 'no_address']]);
});

it('SMS do místnosti bez čísla nemá kam odejít: selhalo s důvodem, bez odeslání', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $call = Rooms::hiddenCall($a, 'call-1');
    // Schválená psaná odpověď na vzkaz jde SMS (ADR 0036); šablonu tahu by řekla Bára v hovoru (#45).
    $proposal = Proposals::approval($a, (string) $call->roomId, ['type' => 'customer_reply', 'input' => [
        'initiated_by' => 'reply', 'reply' => ['text' => 'Ozvu se.'], 'reply_to_input_id' => $call->messageId,
    ]]);
    $reply = new ApprovedReply($proposal, ['text' => 'Ozvu se.'], Proposals::tradesman($a));
    $message = Outbound::queued($a, Outbound::send($a, (string) $call->roomId, $reply, InitiatedBy::Reply, $call->messageId));

    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Failed)->status_reason->toBe('no_address')
        ->and(Outbound::sms())->toBe([]);
});

it('znovu zařadit zprávu jde jen se schváleným návrhem k ní: jinak not_approved', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');

    $result = CompanyActions::run($a, new RequeueMessage($message->id, (string) Str::uuid7()));

    expect($result->data['code'] ?? null)->toBe('not_approved')
        ->and(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Unknown);
});

it('zpráva v neznámém stavu po souhlasu odejde znovu: představení je v textu jednou', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 1));
    }
    $asked = Outbound::proposals($a)[0];
    Proposals::answer($a, Proposals::tradesman($a), $asked->id, ['decision' => 'approve']);
    expect(CompanyActions::run($a, new RequeueMessage($message->id, $asked->id))->ok())->toBeTrue();
    TestTransport::$send = 'sent';

    Outbound::dispatch('2026-11-03 10:30');
    $resent = Outbound::message($a, $message->id);

    expect($resent)->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)->ai_disclosure->toBeTrue()
        ->and(substr_count((string) $resent->body, 'AI asistentka řemeslníka.'))->toBe(1);
});

it('zahájená zpráva bez představení po souhlasu odejde znovu: pozdrav je v textu jednou', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'email');
    Outbound::queued($a, Outbound::send($a, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:01');
    $message = Outbound::queued($a, Outbound::send($a, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant));
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:02');
    foreach (range(1, Dispatcher::LOOKUPS + 2) as $minute) {
        Outbound::dispatch(sprintf('2026-11-03 10:%02d', $minute + 2));
    }
    $asked = Outbound::proposals($a)[0];
    Proposals::answer($a, Proposals::tradesman($a), $asked->id, ['decision' => 'approve']);
    expect(CompanyActions::run($a, new RequeueMessage($message->id, $asked->id))->ok())->toBeTrue();
    TestTransport::$send = 'sent';

    Outbound::dispatch('2026-11-03 10:30');

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->attempt->toBe(2)
        ->body->toBe('Dobrý den. Připomínám nabídku na podlahu.');
});
