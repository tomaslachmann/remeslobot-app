<?php

use App\Domain\Actions\Actor;
use App\Domain\Actions\Result;
use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use Illuminate\Support\Str;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;

/*
 * Kanál odpovědi (#36, rozhodnutí zakladatele 3. 11. 2026: „když zákazník píše sms odpovídáme
 * sms, pokud neřekne zavolejte mi a naopak“): odpovídá se kanálem, kterým zákazník přišel; na
 * hovor v hovoru (šev `spoken_in_call` pro #45). O jiný kanál si zákazník řekne, pozná to model
 * a tah nebo návrh ho předá výslovně (šev pro #104).
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

function sendVia(object $company, string $roomId, string $input, ?string $via): Result
{
    return app(CustomerOutbox::class)->send(Actor::assistant($company->id), $roomId, Outbound::rendered(HandoffTemplate::NAME), InitiatedBy::Reply, null, 'test:'.Str::uuid7(), $input, $via);
}

it('hovor ve 20:00: Bára odpoví v hovoru, ne SMS, a tiché hodiny ji nedrží (šev pro #45)', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 20:00');
    $call = Outbound::customer($a, 'phone');

    $result = Outbound::send($a, $call['room'], new HandoffTemplate, InitiatedBy::Reply, $call['input']);

    expect($result->data['code'] ?? null)->toBe('spoken_in_call')
        ->and(Outbound::outgoing($a, $call['room']))->toBe([])
        ->and(Outbound::sms())->toBe([]);
});

it('po hovoru jde zahajovaná zpráva i zpráva na pokyn řemeslníka psaně (SMS), spoken_in_call se jich netýká', function (InitiatedBy $initiatedBy) {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $call = Outbound::customer($a, 'phone');

    $message = Outbound::queued($a, Outbound::send($a, $call['room'], new ReminderTemplate, $initiatedBy));
    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $message->id))->channel->toBe('sms')->status->toBe(OutboundStatus::Sent);
})->with([InitiatedBy::Assistant, InitiatedBy::Tradesman]);

it('zákazník ve výloze si řekl o SMS: odpověď jde SMS', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a);

    $message = Outbound::queued($a, sendVia($a, $customer['room'], $customer['input'], 'sms'));
    Outbound::dispatch('2026-11-03 10:01');

    expect(Outbound::message($a, $message->id))->channel->toBe('sms')->status->toBe(OutboundStatus::Sent)
        ->and(Outbound::sms())->toHaveCount(1);
});

it('zákazník píše SMS „zavolejte mi“: odpověď je hovor (spoken_in_call pro #45), neznámý kanál odmítne', function () {
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($a, 'sms');

    expect(sendVia($a, $customer['room'], $customer['input'], 'phone')->data['code'] ?? null)->toBe('spoken_in_call')
        ->and(sendVia($a, $customer['room'], $customer['input'], 'fax')->data['code'] ?? null)->toBe('unknown_channel')
        ->and(Outbound::outgoing($a, $customer['room']))->toBe([]);
});
