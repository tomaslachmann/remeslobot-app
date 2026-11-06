<?php

use App\Domain\Rooms\IncomingMessage;
use Illuminate\Support\Facades\Log;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\PersonalData;
use Tests\Support\Rooms;

it('zprávy skrytého volajícího v jednom rozhovoru jdou do jedné místnosti bez člověka', function () {
    [$a] = Companies::two();

    $intro = Rooms::hiddenCall($a, 'call-1', 'Úvod hovoru.');
    $message = Rooms::hiddenCall($a, 'call-1', 'Vzkaz z hovoru.');
    $otherCall = Rooms::hiddenCall($a, 'call-2');

    expect($message->roomId)->toBe($intro->roomId)
        ->and($otherCall->roomId)->not->toBe($intro->roomId)
        ->and(Rooms::room($a, (string) $intro->roomId)->conversation_key)->toBe('phone:'.hash('sha256', 'call-1'))
        ->and(Rooms::owners($a))->toBe([null, null])
        ->and(People::count($a))->toBe(0);
});

it('bez klíče rozhovoru má každá zpráva skrytého odesílatele vlastní místnost', function () {
    [$a] = Companies::two();

    expect(Rooms::hiddenCall($a, null)->roomId)->not->toBe(Rooms::hiddenCall($a, null)->roomId);
});

it('klíč rozhovoru je v rámci kanálu: stejné ID v mailu je jiný rozhovor', function () {
    [$a] = Companies::two();
    $call = Rooms::hiddenCall($a, 'abc');

    $mail = Rooms::receive($a, new IncomingMessage('email', 'postmark', 'm-1', 'text', conversationKey: 'abc'));

    expect($mail->roomId)->not->toBe($call->roomId);
});

it('známý odesílatel jde do své místnosti, klíč rozhovoru se nepoužije', function () {
    [$a] = Companies::two();
    $jan = People::create($a, 'Jan', '+420 731 000 111');

    $message = Rooms::receive($a, new IncomingMessage('phone', 'telnyx', 'p-1', 'text', senderAddress: '731000111', conversationKey: 'call-1'));

    expect(Rooms::room($a, (string) $message->roomId)->person_id)->toBe($jan)
        ->and(Rooms::room($a, (string) $message->roomId)->conversation_key)->toBeNull();
});

it('neplatné číslo zaloguje jen kanál a druh, bez čísla, a zpráva jde do místnosti bez člověka', function () {
    [$a] = Companies::two();
    Log::spy();

    $message = Rooms::sms($a, '1234');

    expect($message->senderPersonId)->toBeNull();
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $text, array $context) => $context === ['channel' => 'sms', 'type' => 'phone'] && PersonalData::found($text, ['1234']) === []);
});

it('když poskytovatel číslo neposlal, nic se neloguje', function () {
    [$a] = Companies::two();
    Log::spy();

    Rooms::sms($a, null);

    Log::shouldNotHaveReceived('warning');
});

it('prázdný klíč rozhovoru nebo samé mezery nejsou rozhovor: každá zpráva má vlastní místnost', function (string $key) {
    [$a] = Companies::two();

    $first = Rooms::hiddenCall($a, $key);
    $second = Rooms::hiddenCall($a, $key);

    expect($second->roomId)->not->toBe($first->roomId)
        ->and(Rooms::room($a, (string) $first->roomId)->conversation_key)->toBeNull();
})->with(['prázdný' => [''], 'mezery' => ['   ']]);

it('dlouhý klíč rozhovoru se uloží jako otisk a další zpráva rozhovoru jde do téže místnosti', function () {
    [$a] = Companies::two();
    $key = str_repeat('vlakno-mailu-', 50);

    $first = Rooms::hiddenCall($a, $key);
    $second = Rooms::hiddenCall($a, $key);

    expect($second->roomId)->toBe($first->roomId)
        ->and(Rooms::room($a, (string) $first->roomId)->conversation_key)->toBe('phone:'.hash('sha256', $key));
});
