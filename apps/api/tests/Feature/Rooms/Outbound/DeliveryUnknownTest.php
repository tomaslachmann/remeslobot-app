<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\Dispatch\Dispatcher;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Steps\StepKind;
use Tests\Support\Firmy;
use Tests\Support\Outbound;
use Tests\Support\Outbound\TestTransport;
use Tests\Support\Rooms;

/*
 * Poskytovatel neodpověděl (#36, ADR 0038): stav neznámé, dohledání u poskytovatele, nikdy nové
 * odeslání naslepo; když ani dohledání neukáže výsledek, rozhodne řemeslník (bod 5).
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('poskytovatel neodpověděl (timeout): stav neznámé, dohledání u poskytovatele, žádné nové odeslání naslepo', function () {
    $a = Firmy::vytvor('Hájek podlahy');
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

it('dohledání ukáže, že zpráva odešla: stav odesláno a krok v deníku, bez otázky', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'timeout';
    Outbound::dispatch('2026-11-03 10:01');
    TestTransport::$lookup = 'sent';

    Outbound::dispatch('2026-11-03 10:02');
    $steps = Outbound::steps($a);

    expect(Outbound::message($a, $message->id))->status->toBe(OutboundStatus::Sent)->provider_message_id->toBe("{$message->id}:1")
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(Outbound::proposals($a))->toBe([])
        ->and($steps)->toHaveCount(1)
        ->and($steps[0]->kind)->toBe(StepKind::Did)
        ->and($steps[0]->result)->toEqual(['message_id' => $message->id, 'initiated_by' => 'assistant', 'status' => 'sent']);
});

it('stav neznámé a ani dohledání neukáže výsledek: vznikne otázka „Nevím, jestli … došla. Poslat znovu?“ a nic se znovu nepošle', function () {
    $a = Firmy::vytvor('Hájek podlahy');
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
        ->and($proposals[0]->payload)->toBe([
            'text' => 'Nevím, jestli zpráva pro zákazníka Jan Novák došla. Poslat znovu?',
            'command' => ['type' => 'resend_message', 'input' => ['message_id' => $message->id]],
        ]);
});

it('poskytovatel zprávu odmítl: stav selhalo, nic se neopakuje', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'email');
    TestTransport::$send = 'failed';

    Outbound::dispatch('2026-11-03 10:01');
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Failed)
        ->and(TestTransport::$sent)->toHaveCount(1)
        ->and(TestTransport::$lookedUp)->toBe([]);
});

it('SMS do místnosti bez čísla nemá kam odejít: selhalo s důvodem, bez odeslání', function () {
    $a = Firmy::vytvor('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $call = Rooms::hiddenCall($a, 'call-1');
    $message = Outbound::queued($a, Outbound::send($a, (string) $call->roomId, new HandoffTemplate, InitiatedBy::Reply, $call->messageId));

    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $message->id)->status)->toBe(OutboundStatus::Failed)
        ->and(Outbound::sms())->toBe([]);
});
