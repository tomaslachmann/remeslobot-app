<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\ChooseAssistantPair;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Conversations;

/*
 * Co se z rozhovoru přečte nahlas a jakým hlasem (#2446): rozhoduje API, služba `voice` se jen ptá pod tokenem
 * řemeslníka. Bez poskytovatele hlasu, zvuk tu nevzniká.
 */

beforeEach(function () {
    config(['speech.language' => 'cs-CZ', 'speech.voices' => ['bara' => 'HlasBary', 'eva' => null]]);
    ['token' => $this->token, 'company' => $this->company, 'user' => $user] = CompanyDetailsApi::owner($this);
    $this->userId = $user->id;
});

function spokenReply(mixed $test, string $entry, ?string $token = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson("/api/companies/{$test->company}/conversation/entries/{$entry}/speech");
}

function storedReply(mixed $test, string $text = '**Zítra** v 9:00 u Nováka.'): string
{
    return (string) Conversations::assistantText(Companies::find($test->company), $test->userId, $text)->data['entry_id'];
}

it('uložená odpověď se přečte hlasem dvojice firmy', function () {
    $reply = spokenReply($this, storedReply($this));

    $reply->assertOk()->assertExactJson(['user_id' => $this->userId, 'text' => '**Zítra** v 9:00 u Nováka.', 'voice' => 'HlasBary', 'language' => 'cs-CZ']);
    ApiContract::matches($reply, 'GET', '/companies/{company}/conversation/entries/{entry}/speech');
});

it('dvojice bez vybraného hlasu se nečte, s hlasem z konfigurace ano', function () {
    $entry = storedReply($this);
    app(Actions::class)->run(Actor::tradesman($this->company, $this->userId), new ChooseAssistantPair('eva'));

    $missing = spokenReply($this, $entry);
    $missing->assertNotFound();
    ApiContract::matches($missing, 'GET', '/companies/{company}/conversation/entries/{entry}/speech');

    config(['speech.voices.eva' => 'HlasEvy']);
    spokenReply($this, $entry)->assertOk()->assertJsonPath('voice', 'HlasEvy');
});

it('text řemeslníka ani blok se nečte', function () {
    $company = Companies::find($this->company);
    $mine = Conversations::append(Actor::tradesman($company->id, $this->userId), $this->userId, 'text_user', ['text' => 'Co zítra?']);
    $block = Conversations::append(Actor::assistantFor($company->id, $this->userId), $this->userId, 'block', Conversations::block());

    spokenReply($this, (string) $mine->data['entry_id'])->assertNotFound();
    spokenReply($this, (string) $block->data['entry_id'])->assertNotFound();
});

it('kolega z firmy ani cizí firma odpověď z mého rozhovoru nepřečte', function () {
    $entry = storedReply($this);
    ['token' => $colleagueToken, 'user' => $colleague] = CompanyDetailsApi::owner($this);
    ['token' => $strangerToken] = CompanyDetailsApi::owner($this);
    Companies::addMember(Companies::find($this->company), $colleague, 'member');

    spokenReply($this, $entry, $colleagueToken)->assertNotFound();
    spokenReply($this, $entry, $strangerToken)->assertNotFound();
});

it('aplikace u odpovědi dostane, že jde přečíst; u textu řemeslníka a bez hlasu pole není', function () {
    $company = Companies::find($this->company);
    storedReply($this);
    storedReply($this, 'Hotovo.');
    Conversations::append(Actor::tradesman($company->id, $this->userId), $this->userId, 'text_user', ['text' => 'Díky.']);
    $read = fn () => $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day")->assertOk();

    $day = $read();
    expect(array_map(fn (array $entry) => $entry['read_aloud'] ?? 'chybí', $day->json('entries')))->toBe([true, true, 'chybí']);
    ApiContract::matches($day, 'GET', '/companies/{company}/conversation/day');

    config(['speech.voices.bara' => null]);
    expect(array_map(fn (array $entry) => $entry['read_aloud'] ?? 'chybí', $read()->json('entries')))->toBe(['chybí', 'chybí', 'chybí']);
});

it('hlas parťáka i strop útraty zjistí stránka jednou, ne u každé odpovědi', function () {
    $queries = 0;
    DB::listen(function () use (&$queries) {
        $queries++;
    });
    $cost = function () use (&$queries): int {
        $queries = 0;
        $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day")->assertOk();

        return $queries;
    };
    storedReply($this);
    $cost();
    $one = $cost();
    foreach (['Hotovo.', 'Posláno.', 'Zapsáno.'] as $text) {
        storedReply($this, $text);
    }

    expect($cost())->toBe($one);
});
