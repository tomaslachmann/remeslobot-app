<?php

use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Company;
use App\Domain\Rooms\RoomMessage;
use App\Http\Middleware\StartStorefrontSession;
use App\Http\Requests\Rooms\WriteRoomMessageRequest;
use App\Support\Tenancy\CompanyContext;
use Illuminate\Testing\TestResponse;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;
use Tests\Support\Rooms;

beforeEach(function () {
    // Laravel v prostředí "testing" ověření CSRF přeskakuje.
    app()->instance('env', 'local');
});

/** @return array<string, string> Cookies ve tvaru, v jakém je dostal prohlížeč; ty, které teď už prošly, zahodí. */
function storefrontCookies(TestResponse $response): array
{
    $cookies = [];
    foreach ($response->headers->getCookies() as $cookie) {
        if ($cookie->getExpiresTime() === 0 || $cookie->getExpiresTime() > now()->getTimestamp()) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }
    }

    return $cookies;
}

function storefrontToken(TestResponse $response): string
{
    preg_match('/name="_token" value="([^"]+)"/', $response->content(), $matches);

    return $matches[1] ?? throw new LogicException('Formulář nemá CSRF token.');
}

it('stránka bez JavaScriptu ukáže řemeslníka a formulář, zprávy ze stejné cookie patří jednomu člověku', function () {
    $company = Companies::create('Podlahy Hájek');
    $owner = Companies::user();
    Companies::addMember($company, $owner);
    CompanyActions::run($company, new SetTradeAndRegion('Podlahář', 'Praha', $company->version), actor: Actor::tradesman($company->id, $owner->id));

    $url = '/'.$company->slug;
    $form = $this->get($url)->assertOk()
        ->assertSee([$owner->name, 'Podlahář', 'Praha', 'Odpovídá AI.'])
        ->assertSee('name="viewport"', escape: false)
        ->assertSee('<form method="post"', escape: false)
        ->assertDontSee('<script', escape: false);
    $this->withUnencryptedCookies(storefrontCookies($form));
    $first = $this->post($url, ['_token' => storefrontToken($form), 'text' => 'Potřebuji opravit podlahu.'])
        ->assertStatus(303)->assertRedirect($url);

    $this->withUnencryptedCookies(storefrontCookies($first));
    $returned = $this->get($url)->assertOk()
        ->assertSee('Zpráva byla přijata.')
        ->assertDontSee('Potřebuji opravit podlahu.');
    // Stránka s CSRF tokenem a potvrzením se nesmí uložit do žádné cache.
    foreach ([$form, $returned] as $page) {
        expect($page->headers->hasCacheControlDirective('no-store'))->toBeTrue()
            ->and($page->headers->hasCacheControlDirective('private'))->toBeTrue();
    }
    $this->withUnencryptedCookies(storefrontCookies($returned));
    $this->post($url, ['_token' => storefrontToken($returned), 'text' => 'Jde o kuchyň.'])->assertStatus(303);

    $messages = CompanyContext::run($company->id, fn () => RoomMessage::query()->orderBy('id')->get());
    expect($messages->pluck('body')->all())->toBe(['Potřebuji opravit podlahu.', 'Jde o kuchyň.'])
        ->and($messages->pluck('channel')->all())->toBe(['storefront', 'storefront'])
        ->and($messages[0]->room_id)->toBe($messages[1]->room_id)
        ->and($messages[0]->author_person_id)->not->toBeNull()
        ->and($messages[1]->author_person_id)->toBe($messages[0]->author_person_id)
        ->and(Rooms::room($company, $messages[0]->room_id)->person_id)->toBe($messages[0]->author_person_id);
});

it('stejné cookies u jiného slugu oddělí firmy a předaná ID se nepoužijí', function () {
    [$first, $second] = Companies::two();
    $form = $this->get('/'.$first->slug)->assertOk();
    $this->withUnencryptedCookies(storefrontCookies($form));
    $sent = $this->post('/'.$first->slug, ['_token' => storefrontToken($form), 'text' => 'Zpráva firmě A.'])->assertStatus(303);
    $original = CompanyContext::run($first->id, fn () => RoomMessage::query()->sole());

    $this->withUnencryptedCookies(storefrontCookies($sent));
    $otherForm = $this->get('/'.$second->slug)->assertOk()
        ->assertSee($second->name)
        ->assertDontSee($first->name)
        ->assertDontSee('Zpráva byla přijata.');
    $this->withUnencryptedCookies(storefrontCookies($otherForm));
    $this->post('/'.$second->slug, [
        '_token' => storefrontToken($otherForm),
        'text' => 'Zpráva firmě B.',
        'company_id' => $first->id,
        'room_id' => $original->room_id,
        'sender_person_id' => $original->author_person_id,
    ])->assertStatus(303);
    $this->post('/neexistujici-vyloha', ['_token' => storefrontToken($otherForm), 'text' => 'Nikam.'])->assertNotFound();

    $other = CompanyContext::run($second->id, fn () => RoomMessage::query()->sole());
    expect($other->body)->toBe('Zpráva firmě B.')
        ->and($other->room_id)->not->toBe($original->room_id)
        ->and($other->author_person_id)->not->toBe($original->author_person_id)
        ->and(CompanyContext::run($first->id, fn () => RoomMessage::query()->sole()->body))->toBe('Zpráva firmě A.');
});

it('Laravel odmítne formulář bez CSRF tokenu a bez platné podepsané cookie', function () {
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    $form = $this->get($url)->assertOk();
    $cookies = storefrontCookies($form);
    $this->withUnencryptedCookies($cookies)->post($url, ['text' => 'Bez tokenu.'])->assertStatus(419);

    $cookieName = config('session.cookie');
    $this->withUnencryptedCookie($cookieName, $cookies[$cookieName].'x')
        ->post($url, ['_token' => storefrontToken($form), 'text' => 'S podvrženou cookie.'])->assertStatus(419);
    expect(CompanyContext::run($company->id, fn () => RoomMessage::query()->count()))->toBe(0);
});

it('prohlížeč se po dni i po dalších 29 dnech vrátí do stejné místnosti', function () {
    $this->freezeTime();
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    $form = $this->get($url)->assertOk();
    $this->withUnencryptedCookies(storefrontCookies($form));
    $last = $this->post($url, ['_token' => storefrontToken($form), 'text' => 'Večer: potřebuji opravit podlahu.'])->assertStatus(303);
    $sessionCookie = collect($last->headers->getCookies())->firstWhere(fn ($cookie) => $cookie->getName() === config('session.cookie'));
    expect($sessionCookie?->getExpiresTime())->toBe(now()->addMinutes(StartStorefrontSession::LIFETIME_MINUTES)->getTimestamp())
        ->and($sessionCookie?->isSecure())->toBeTrue();

    foreach ([1, 29] as $after) {
        $this->travel($after)->days();
        // Prohlížeč pošle jen cookies z poslední odpovědi, které mu ještě neprošly.
        $this->unencryptedCookies = storefrontCookies($last);
        $page = $this->get($url)->assertOk();
        $this->withUnencryptedCookies(storefrontCookies($page));
        $last = $this->post($url, ['_token' => storefrontToken($page), 'text' => "Po {$after} dnech."])->assertStatus(303);
    }

    $messages = CompanyContext::run($company->id, fn () => RoomMessage::query()->orderBy('id')->get());
    expect($messages)->toHaveCount(3)
        ->and($messages->pluck('room_id')->unique()->all())->toHaveCount(1)
        ->and($messages->pluck('author_person_id')->unique()->all())->toHaveCount(1);
});

it('neplatnou zprávu odmítne s hláškou a nezapíše zprávu ani člověka', function (mixed $text) {
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    $people = CompanyActions::count($company, 'persons');
    $form = $this->get($url)->assertOk();
    $this->withUnencryptedCookies(storefrontCookies($form));

    $this->post($url, ['_token' => storefrontToken($form), 'text' => $text])
        ->assertStatus(422)
        ->assertSee('Napište zprávu o délce nejvýše '.WriteRoomMessageRequest::MAX_TEXT.' znaků.');
    expect(CompanyActions::count($company, 'room_messages'))->toBe(0)
        ->and(CompanyActions::count($company, 'persons'))->toBe($people);
})->with([
    'prázdná' => [''],
    'jen mezery' => ['   '],
    'delší než limit' => [str_repeat('a', WriteRoomMessageRequest::MAX_TEXT + 1)],
    'pole místo textu' => [['Dobrý den.']],
    'znak NUL' => ["Dobrý\0den."],
    'neplatné UTF-8' => ["Dobrý den \xFF"],
]);

it('neexistující výloha vrátí obecnou 404 bez jména jiné firmy', function () {
    Companies::create('Podlahy Hájek');

    $this->get('/neexistujici-vyloha')->assertNotFound()->assertDontSee('Podlahy Hájek');
});

it('dva prohlížeče u stejné výlohy mají každý svou místnost a svého člověka', function () {
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    foreach (['Zpráva z prvního prohlížeče.', 'Zpráva z druhého prohlížeče.'] as $text) {
        // Každý prohlížeč začíná bez cookies.
        $this->unencryptedCookies = [];
        $form = $this->get($url)->assertOk();
        $this->withUnencryptedCookies(storefrontCookies($form));
        $this->post($url, ['_token' => storefrontToken($form), 'text' => $text])->assertStatus(303);
    }

    $messages = CompanyContext::run($company->id, fn () => RoomMessage::query()->orderBy('id')->get());
    expect($messages)->toHaveCount(2)
        ->and($messages[1]->room_id)->not->toBe($messages[0]->room_id)
        ->and($messages[0]->author_person_id)->not->toBeNull()
        ->and($messages[1]->author_person_id)->not->toBeNull()->not->toBe($messages[0]->author_person_id);
});

it('slug se zástupným znakem neotevře výlohu žádné firmy a nic nezapíše', function () {
    [$first, $second] = Companies::two();
    $form = $this->get('/'.$first->slug)->assertOk();
    $this->withUnencryptedCookies(storefrontCookies($form));

    foreach (['/%', '/%25', '/_', '/'.substr($first->slug, 0, 3).'%25', '/_'.substr($first->slug, 1)] as $path) {
        $this->get($path)->assertNotFound()->assertDontSee($first->name)->assertDontSee($second->name);
        $this->post($path, ['_token' => storefrontToken($form), 'text' => 'Přes zástupný znak.'])->assertNotFound();
    }
    expect(CompanyActions::count($first, 'room_messages'))->toBe(0)
        ->and(CompanyActions::count($second, 'room_messages'))->toBe(0);
});

/** Prohlížeč bez historie: nová relace, načtený formulář a jedna zpráva z dané adresy. */
function sendFromNewBrowser(string $url, string $address, string $text, array $headers = []): TestResponse
{
    test()->withUnencryptedCookie(config('session.cookie'), '');
    $form = test()->get($url)->assertOk();
    test()->withUnencryptedCookies(storefrontCookies($form));

    return test()->withServerVariables(['REMOTE_ADDR' => $address])
        ->post($url, ['_token' => storefrontToken($form), 'text' => $text], $headers);
}

/** @return array<string, int> Všechno, co přijatá zpráva založí; domain_events spouští tah Báry. */
function storefrontWrites(Company $company): array
{
    return collect(['persons', 'rooms', 'room_messages', 'domain_events', 'action_invocations'])
        ->mapWithKeys(fn (string $table) => [$table => CompanyActions::count($company, $table)])->all();
}

it('skript s novou cookie na každý požadavek po limitu adresy nic nezaloží a jiný zákazník píše dál', function () {
    $this->freezeTime();
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    foreach (range(1, 20) as $number) {
        sendFromNewBrowser($url, '203.0.113.7', "Zpráva {$number}.")->assertStatus(303);
    }
    $writes = storefrontWrites($company);
    expect($writes['persons'])->toBeGreaterThanOrEqual(20)->and($writes['room_messages'])->toBe(20);

    // Hlavičku si klient napíše sám; aplikace žádné proxy nevěří, takže limit neobejde.
    $rejected = sendFromNewBrowser($url, '203.0.113.7', 'Zpráva navíc.', ['X-Forwarded-For' => '198.51.100.9'])
        ->assertStatus(429)
        ->assertHeader('Content-Type', 'text/html; charset=utf-8')
        ->assertSee('Teď toho přišlo moc najednou. Zkuste to prosím za chvíli znovu.')
        ->assertSee('>Zpráva navíc.</textarea>', escape: false)
        ->assertSee($company->name)
        ->assertDontSee('rate_limited');
    expect((int) $rejected->headers->get('Retry-After'))->toBe(60)
        ->and($rejected->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and(storefrontWrites($company))->toBe($writes);

    // Limit patří adrese, ne výloze: skript ho neobejde přechodem na další firmu.
    $other = Companies::create('Malby Novák');
    sendFromNewBrowser('/'.$other->slug, '203.0.113.7', 'Zpráva jiné firmě.')->assertStatus(429)->assertSee('Malby Novák');
    expect(CompanyActions::count($other, 'room_messages'))->toBe(0);

    sendFromNewBrowser($url, '203.0.113.8', 'Zpráva od jiného zákazníka.')->assertStatus(303);
    expect(CompanyActions::count($company, 'room_messages'))->toBe(21);
});

it('jedna relace po limitu dostane 429 i z jiné adresy, po chvíli a odjinud se píše dál', function () {
    $this->freezeTime();
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    $form = $this->get($url)->assertOk();
    $token = storefrontToken($form);
    $this->withUnencryptedCookies(storefrontCookies($form));
    $send = function (int $address, string $text) use ($url, $token) {
        $response = $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$address}"])
            ->post($url, ['_token' => $token, 'text' => $text]);
        $this->withUnencryptedCookies(storefrontCookies($response));

        return $response;
    };
    foreach (range(1, 10) as $number) {
        $send($number, "Zpráva {$number}.")->assertStatus(303);
    }

    $rejected = $send(11, 'Jedenáctá zpráva.')->assertStatus(429)->assertSee('>Jedenáctá zpráva.</textarea>', escape: false);
    expect(storefrontToken($rejected))->toBe($token)
        ->and(CompanyActions::count($company, 'room_messages'))->toBe(10);

    $this->travel(61)->seconds();
    $send(12, 'Jedenáctá zpráva.')->assertStatus(303);
    expect(CompanyActions::count($company, 'room_messages'))->toBe(11);
});

it('hodinový strop adresy platí i pro skript, který si každou minutu počká', function () {
    $this->freezeTime();
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    foreach (range(1, 3) as $batch) {
        $this->travel(61)->seconds();
        foreach (range(1, 20) as $number) {
            sendFromNewBrowser($url, '203.0.113.7', "Dávka {$batch}, zpráva {$number}.")->assertStatus(303);
        }
    }

    // Vyčerpaný je i minutový limit, zákazník přesto musí dostat delší čekání z hodinového.
    $rejected = sendFromNewBrowser($url, '203.0.113.7', 'Zpráva navíc.')->assertStatus(429);
    expect((int) $rejected->headers->get('Retry-After'))->toBeGreaterThan(60)
        ->and(CompanyActions::count($company, 'room_messages'))->toBe(60);

    // Hodinový strop drží jen tu adresu, ostatní zákazníci píšou dál.
    sendFromNewBrowser($url, '203.0.113.8', 'Zpráva od jiného zákazníka.')->assertStatus(303);
    expect(CompanyActions::count($company, 'room_messages'))->toBe(61);
});

it('zpráva těsně pod limitem relace projde jako dřív a otevře živý kanál', function () {
    $this->freezeTime();
    config(['services.gateway.storefront_url' => 'http://gateway.test']);
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    $form = $this->get($url)->assertOk()->assertDontSee('id="storefront-live"', escape: false);
    $token = storefrontToken($form);
    $last = $form;
    foreach (range(1, 10) as $number) {
        $this->withUnencryptedCookies(storefrontCookies($last));
        $last = $this->post($url, ['_token' => $token, 'text' => "Zpráva {$number}."])->assertStatus(303)->assertRedirect($url);
    }

    $this->withUnencryptedCookies(storefrontCookies($last));
    $page = $this->get($url)->assertOk()->assertSee('Zpráva byla přijata.')->assertSee('id="storefront-live"', escape: false);

    // Kdo narazí na limit, dál vidí odpovědi na to, co už poslal.
    $this->withUnencryptedCookies(storefrontCookies($page));
    $this->post($url, ['_token' => $token, 'text' => 'Zpráva 11.'])->assertStatus(429)->assertSee('id="storefront-live"', escape: false);
});

it('po limitu neexistující výloha zůstane obecná 404 a neplatný text se do formuláře nevrací', function () {
    $this->freezeTime();
    $company = Companies::create('Podlahy Hájek');
    $url = '/'.$company->slug;
    $form = $this->get($url)->assertOk();
    $token = storefrontToken($form);
    $this->withUnencryptedCookies(storefrontCookies($form));
    foreach (range(1, 10) as $number) {
        $this->post($url, ['_token' => $token, 'text' => "Zpráva {$number}."])->assertStatus(303);
    }

    $this->post('/neexistujici-vyloha', ['_token' => $token, 'text' => 'Nikam.'])->assertNotFound()->assertDontSee('Podlahy Hájek');
    $tooLong = str_repeat('a', WriteRoomMessageRequest::MAX_TEXT + 1);
    $this->post($url, ['_token' => $token, 'text' => $tooLong])->assertStatus(429)->assertDontSee($tooLong);

    // Vrácený text je cizí vstup: nesmí zavřít textareu a spustit se na stránce výlohy.
    $this->post($url, ['_token' => $token, 'text' => '</textarea><script>alert(1)</script>'])->assertStatus(429)
        ->assertDontSee('</textarea><script>', escape: false)
        ->assertSee('&lt;/textarea&gt;&lt;script&gt;', escape: false);
});
