<?php

use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Facades\Log;
use Tests\Support\Firmy;
use Tests\Support\People;
use Tests\Support\PersonalData;
use Tests\Support\Rooms;

it('zprávy skrytého volajícího v jednom rozhovoru jdou do jedné místnosti bez člověka', function () {
    [$a] = Firmy::dve();

    $uvod = Rooms::hiddenCall($a, 'call-1', 'Úvod hovoru.');
    $vzkaz = Rooms::hiddenCall($a, 'call-1', 'Vzkaz z hovoru.');
    $jinyHovor = Rooms::hiddenCall($a, 'call-2');

    expect($vzkaz->roomId)->toBe($uvod->roomId)
        ->and($jinyHovor->roomId)->not->toBe($uvod->roomId)
        ->and(Rooms::room($a, (string) $uvod->roomId)->conversation_key)->toBe('phone:'.hash('sha256', 'call-1'))
        ->and(Rooms::owners($a))->toBe([null, null])
        ->and(People::count($a))->toBe(0);
});

it('bez klíče rozhovoru má každá zpráva skrytého odesílatele vlastní místnost', function () {
    [$a] = Firmy::dve();

    expect(Rooms::hiddenCall($a, null)->roomId)->not->toBe(Rooms::hiddenCall($a, null)->roomId);
});

it('klíč rozhovoru je v rámci kanálu: stejné ID v mailu je jiný rozhovor', function () {
    [$a] = Firmy::dve();
    $hovor = Rooms::hiddenCall($a, 'abc');

    $mail = Rooms::receive($a, new IncomingMessage('email', 'postmark', 'm-1', 'text', conversationKey: 'abc'));

    expect($mail->roomId)->not->toBe($hovor->roomId);
});

it('známý odesílatel jde do své místnosti, klíč rozhovoru se nepoužije', function () {
    [$a] = Firmy::dve();
    $jan = People::create($a, 'Jan', '+420 731 000 111');

    $zprava = Rooms::receive($a, new IncomingMessage('phone', 'telnyx', 'p-1', 'text', senderAddress: '731000111', conversationKey: 'call-1'));

    expect(Rooms::room($a, (string) $zprava->roomId)->person_id)->toBe($jan)
        ->and(Rooms::room($a, (string) $zprava->roomId)->conversation_key)->toBeNull();
});

it('neplatné číslo zaloguje jen kanál a druh, bez čísla, a zpráva jde do místnosti bez člověka', function () {
    [$a] = Firmy::dve();
    Log::spy();

    $zprava = Rooms::sms($a, '1234');

    expect($zprava->senderPersonId)->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $text, array $kontext) => $kontext === ['channel' => 'sms', 'type' => 'phone'] && PersonalData::found($text, ['1234']) === []);
});

it('když poskytovatel číslo neposlal, nic se neloguje', function () {
    [$a] = Firmy::dve();
    Log::spy();

    Rooms::sms($a, null);

    Log::shouldNotHaveReceived('warning');
});

it('prázdný klíč rozhovoru nebo samé mezery nejsou rozhovor: každá zpráva má vlastní místnost', function (string $klic) {
    [$a] = Firmy::dve();

    $prvni = Rooms::hiddenCall($a, $klic);
    $druha = Rooms::hiddenCall($a, $klic);

    expect($druha->roomId)->not->toBe($prvni->roomId)
        ->and(Rooms::room($a, (string) $prvni->roomId)->conversation_key)->toBeNull();
})->with(['prázdný' => [''], 'mezery' => ['   ']]);

it('dlouhý klíč rozhovoru se uloží jako otisk a další zpráva rozhovoru jde do téže místnosti', function () {
    [$a] = Firmy::dve();
    $klic = str_repeat('vlakno-mailu-', 50);

    $prvni = Rooms::hiddenCall($a, $klic);
    $druha = Rooms::hiddenCall($a, $klic);

    expect($druha->roomId)->toBe($prvni->roomId)
        ->and(Rooms::room($a, (string) $prvni->roomId)->conversation_key)->toBe('phone:'.hash('sha256', $klic));
});
