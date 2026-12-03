<?php

use App\Domain\Company\Numbers\AssistantNumbers;
use App\Domain\Company\Numbers\Fake\FakeAssistantNumbers;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Domain\Sms\SmsSender;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Support\Facades\Log;
use Tests\Support\Companies;
use Tests\Support\Outbound;

/*
 * Svět falešného ovladače SMS (#243, review kola 1): bez jakékoli konfigurace Vonage má každá firma smyšlené
 * číslo parťáka, takže SMS místnosti lokálně fungují (ukázková data, simulátor, „Píšu sám“). Odpověď simulátoru
 * kanálem `sms` ve stejném výchozím světě ověřuje `tests/Integration/Dev/CustomerSimulatorTest.php` (--follow).
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

it('fake bez konfigurace Vonage: SMS v místnosti se nabídne, odejde ze smyšleného čísla a je v logu falešných SMS', function () {
    app()->instance('env', 'local');
    Log::spy();
    $a = Companies::create('Hájek podlahy');
    Outbound::at('2026-11-03 10:00');
    $message = Outbound::initiated($a, 'sms');
    $offer = CompanyContext::run($a->id, fn () => app(CustomerOutbox::class)->offer($message->room_id));

    Outbound::dispatch('2026-11-03 10:01');

    $sent = Outbound::message($a, $message->id);
    expect(config('vonage.assistant_number.number'))->toBeEmpty()
        ->and(config('vonage.application_id'))->toBeEmpty()
        ->and($offer->channels)->toContain('sms')
        ->and($sent)->status->toBe(OutboundStatus::Sent)->provider->toBe('fake')
        ->and(Outbound::sms())->toHaveCount(1)
        ->and(Outbound::sms()[0])->from->toBe(FakeAssistantNumbers::NUMBER)->phone->toBe('+420731000111')
        ->reference->toBe("{$message->id}:1");
    // README hledá kód z SMS přes `grep "Fake SMS pro"`.
    Log::shouldHaveReceived('info')->withArgs(fn (string $line) => str_starts_with($line, 'Fake SMS pro +420731000111 (z '.FakeAssistantNumbers::NUMBER.'): '))->once();
});

it('smyšlené číslo nepatří žádné firmě a nastavené číslo má přednost u své firmy', function () {
    $a = Companies::create('Hájek podlahy');
    $numbers = app(AssistantNumbers::class);
    $before = $numbers->numberOf($a->id);
    config(['vonage.assistant_number' => ['number' => '+420601000001', 'company_id' => $a->id]]);

    expect($before)->toBe(FakeAssistantNumbers::NUMBER)
        ->and($numbers->companyFor(FakeAssistantNumbers::NUMBER))->toBeNull()
        ->and($numbers->numberOf($a->id))->toBe('+420601000001')
        ->and($numbers->companyFor('+420601000001'))->toBe($a->id);
});

it('fake mimo místní vývoj a testy nedoručuje, takže SMS v místnosti nenabídne', function () {
    $a = Companies::create('Hájek podlahy');
    $customer = Outbound::customer($a, 'sms');
    app()->instance('env', 'staging');

    $offer = CompanyContext::run($a->id, fn () => app(CustomerOutbox::class)->offer($customer['room']));

    expect(app(SmsSender::class)->delivers())->toBeFalse()
        ->and($offer->channels)->not->toContain('sms');
});
