<?php

use App\Http\Middleware\Internal\VerifyVoiceSignature;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\Contracts;
use Tests\Support\Voice\VoiceRequests;

/*
 * Podpis požadavků telefonu (#255) proti vektorům kontraktu (`signatures/voice-request.json`). Cesty vektorů obslouží
 * zkušební routa se stejným middlewarem: endpointy nástrojů a zápisu přidají další tickety.
 */

beforeEach(function () {
    /** @var array{secret: string, window_seconds: int, vectors: non-empty-list<array{timestamp: string, method: string, path: string, body: string, signature: string}>} $contract */
    $contract = json_decode(Contracts::read('signatures/voice-request.json'), true, flags: JSON_THROW_ON_ERROR);
    $this->window = $contract['window_seconds'];
    $this->vectors = $contract['vectors'];
    config(['services.voice.request_secret' => $contract['secret']]);
    Route::any('/internal/phone/{rest}', fn () => response()->noContent())->where('rest', 'calls/.+')->middleware(VerifyVoiceSignature::class);
    $this->travelTo(DateTimeImmutable::createFromFormat('U', $this->vectors[0]['timestamp']));
    $this->sendVector = fn (array $change = []): TestResponse => VoiceRequests::send($this, ...[
        'method' => 'POST', 'uri' => $this->vectors[0]['path'], 'body' => $this->vectors[0]['body'],
        'timestamp' => $this->vectors[0]['timestamp'], 'signature' => $this->vectors[0]['signature'], ...$change,
    ]);
    $this->refused = function (TestResponse $response, string $reason): void {
        $response->assertUnauthorized();
        expect(Contracts::phoneErrors('error#unauthorized', json_decode((string) $response->getContent())))->toBe([]);
        Log::shouldHaveReceived('warning')->with('Požadavek služby voice odmítnut.', ['reason' => $reason])->once();
    };
    Log::spy();
});

it('pustí každý vektor kontraktu', function () {
    foreach ($this->vectors as $vector) {
        VoiceRequests::send($this, $vector['method'], $vector['path'], $vector['body'], $vector['timestamp'], $vector['signature'])->assertNoContent();
    }
    Log::shouldNotHaveReceived('warning');
});

it('podpis platí jen pro svou metodu, cestu, tělo a čas', function (array $change) {
    ($this->refused)(($this->sendVector)($change), 'unverified');
})->with([
    'jiná metoda' => [['method' => 'PUT']],
    'jiný hovor' => [['uri' => '/internal/phone/calls/hovor-2/tools/create_enquiry']],
    'jinak zapsaná cesta' => [['uri' => '/internal/phone/calls/hovor%2D1/tools/create_enquiry']],
    'jiné tělo' => [['body' => '{}']],
    'přeskládané tělo' => [['body' => '{ "tool_call_id":"volani-1","utterance_seq":2,"input":{"title":"Pokládka podlahy"}}']],
    'jiný čas v okně' => [['timestamp' => '1795093201']],
    'bez času' => [['timestamp' => null]],
    'bez podpisu' => [['signature' => null]],
    'prázdný podpis' => [['signature' => '']],
    'podpis velkými písmeny' => [['signature' => '47723070AD84B39C53B1F15DA4962C125AF39B311F14BB1FAC788A37B4D047E0']],
]);

it('dotaz v adrese odmítne i s platným podpisem cesty', function () {
    ($this->refused)(($this->sendVector)(['uri' => $this->vectors[0]['path'].'?a=1']), 'query');
});

it('dotaz odmítne i podepsaný spolu s cestou', function () {
    $uri = $this->vectors[0]['path'].'?a=1';
    $signature = hash_hmac('sha256', "{$this->vectors[0]['timestamp']}\nPOST\n{$uri}\n{$this->vectors[0]['body']}", config('services.voice.request_secret'));
    ($this->refused)(($this->sendVector)(['uri' => $uri, 'signature' => $signature]), 'query');
});

it('okno platí oběma směry včetně hranice', function (int $direction) {
    $signed = (int) $this->vectors[0]['timestamp'];
    $this->travelTo(DateTimeImmutable::createFromFormat('U', (string) ($signed + $direction * $this->window)));
    ($this->sendVector)()->assertNoContent();
    $this->travelTo(DateTimeImmutable::createFromFormat('U', (string) ($signed + $direction * ($this->window + 1))));
    ($this->refused)(($this->sendVector)(), 'expired');
})->with(['starý požadavek' => 1, 'požadavek z budoucnosti' => -1]);

it('čas, který není v unixových sekundách, odmítne i podepsaný', function (string $timestamp) {
    $signature = hash_hmac('sha256', "{$timestamp}\nPOST\n{$this->vectors[0]['path']}\n{$this->vectors[0]['body']}", config('services.voice.request_secret'));
    ($this->refused)(($this->sendVector)(['timestamp' => $timestamp, 'signature' => $signature]), 'expired');
})->with(['1795093200.5', '1795093200000']);

it('bez tajemství nebo s krátkým neprojde nikdo, ani s podpisem tímtéž tajemstvím', function (?string $secret) {
    config(['services.voice.request_secret' => $secret]);
    $signature = hash_hmac('sha256', "{$this->vectors[0]['timestamp']}\nPOST\n{$this->vectors[0]['path']}\n{$this->vectors[0]['body']}", (string) $secret);
    ($this->refused)(($this->sendVector)(['signature' => $signature]), 'not_configured');
})->with([null, '', str_repeat('a', 31), str_repeat(' ', 40)]);
