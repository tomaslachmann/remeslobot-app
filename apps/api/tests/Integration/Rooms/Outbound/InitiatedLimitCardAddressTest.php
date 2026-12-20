<?php

use App\Domain\Events\EventConsumers;
use App\Domain\Rooms\Channels\Email\EmailTransport;
use App\Domain\Rooms\Channels\Recipient;
use App\Domain\Rooms\Channels\Sms\SmsTransport;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\ReachableChannels;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Outbound\ReminderTemplate;
use Tests\Support\Outbound\TestTransport;

/*
 * Adresa příjemce na kartě stropu (#788): `withdrawal.address` je číslo nebo e-mail, na který zpráva půjde, z téhož
 * místa jako při odeslání (`Transport::address()`). Kanál bez adresy (výloha) ji na kartě nemá.
 */

uses(CleanDatabase::class);

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Pět zahajovaných zpráv v kanálu `$channel`: šestá ve stropu stáhne kartu; vrací obsah její stažené zprávy. */
function limitCardWithdrawal(string $channel): array
{
    $company = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, $channel);
    foreach (range(1, 5) as $ignored) {
        expect(Outbound::send($company, $customer['room'], new ReminderTemplate, InitiatedBy::Assistant)->ok())->toBeTrue();
    }
    Outbound::dispatch('2026-11-03 10:01');
    app(EventConsumers::class)->run();
    app(EventConsumers::class)->run();
    [$question] = Outbound::proposals($company);

    return [$question->payload['withdrawal'], $company, $customer];
}

it('karta stropu u SMS nese číslo, na které zpráva půjde', function () {
    [$withdrawal] = limitCardWithdrawal('sms');

    expect($withdrawal['channel'])->toBe('sms')->and($withdrawal['address'])->toBe('+420731000111');
});

it('karta stropu u e-mailu nese adresu, kterou ukáže odeslání kanálu', function () {
    TestTransport::$address = 'jan.novak@example.test';

    [$withdrawal] = limitCardWithdrawal('email');

    expect($withdrawal['channel'])->toBe('email')->and($withdrawal['address'])->toBe('jan.novak@example.test');
});

it('karta stropu kanálu bez adresy (výloha) adresu nemá', function () {
    [$withdrawal] = limitCardWithdrawal('storefront');

    expect($withdrawal)->not->toHaveKey('address')->and($withdrawal['channel'])->toBe('storefront');
});

it('adresa kanálu je ta, kterou odeslání vybere: SMS číslo člověka, e-mail jen u kanálu s adresou, člověk bez kontaktu nic', function () {
    [, $company, $customer] = limitCardWithdrawal('sms');
    $recipient = new Recipient($company->id, $customer['room'], $customer['person']);
    $nobody = new Recipient($company->id, $customer['room'], null);

    expect(app(SmsTransport::class)->address($recipient))->toBe('+420731000111')
        ->and(app(SmsTransport::class)->address($nobody))->toBeNull()
        ->and(app(EmailTransport::class)->address($nobody))->toBeNull()
        ->and(app(ReachableChannels::class)->addressIn('sms', $recipient))->toBe('+420731000111')
        ->and(app(ReachableChannels::class)->addressIn('neznamy', $recipient))->toBeNull();
});
