<?php

use App\Domain\Company\Company;
use App\Domain\CustomerPortal\PortalLinks;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;
use Tests\Support\Rules;

/*
 * Stránka portálu z osobního odkazu (#34, ADR 0047): zákazník vidí jen svou zakázku, neplatný odkaz
 * dá stránku s výzvou napsat řemeslníkovi a URL s tokenem se nedostane do cache ani dál.
 */

/** @return array{company: Company, customer: string, job: string, token: string} */
function portalPageScene(string $title = 'Koupelna Horáková'): array
{
    $company = Companies::create('Podlahy Hájek');
    Companies::addMember($company, Companies::user(['name' => 'Karel Hájek']));
    $customer = People::create($company, 'Jana Horáková', '+420777000111');
    $job = Jobs::create($company, $customer, $title);

    return ['company' => $company, 'customer' => $customer, 'job' => $job, 'token' => app(PortalLinks::class)->issue(Rules::tradesman($company), $job, $customer)];
}

/** Stránka neplatného odkazu: stejná pro každý důvod, bez údajů firmy a zakázky. */
function assertInvalidPortalPage(TestResponse $response): string
{
    $response->assertNotFound()
        ->assertSee(['Tento odkaz už neplatí', 'Napište prosím řemeslníkovi'])
        ->assertDontSee(['Karel Hájek', 'Podlahy Hájek', 'Koupelna'])
        ->assertHeader('Referrer-Policy', 'no-referrer');

    return $response->content();
}

it('odkaz ukáže zákazníkovi jeho zakázku pod jménem řemeslníka a nic cizího', function () {
    $scene = portalPageScene();
    $other = People::create($scene['company'], 'Petr Malý', '+420777000333');
    Jobs::create($scene['company'], $other, 'Kuchyň Malý');

    // Odkaz na výlohu tu není: výloha by zákazníka neznala a založila nový rozhovor (review #1361).
    $this->get('/p/'.$scene['token'])->assertOk()
        ->assertSee(['Karel Hájek', 'Zakázka: Koupelna Horáková'])
        ->assertDontSee(['Kuchyň Malý', 'Petr Malý', $scene['token'], 'Napsat řemeslníkovi'])
        ->assertDontSee('<script', escape: false)->assertDontSee('<a ', escape: false);
});

it('odkaz ukáže svou zakázku, ne jinou zakázku téhož zákazníka', function () {
    $scene = portalPageScene();
    $terrace = Jobs::create($scene['company'], $scene['customer'], 'Terasa Horáková');
    $terraceToken = app(PortalLinks::class)->issue(Rules::tradesman($scene['company']), $terrace, $scene['customer']);

    $this->get('/p/'.$scene['token'])->assertOk()->assertSee('Zakázka: Koupelna Horáková')->assertDontSee('Terasa');
    $this->get('/p/'.$terraceToken)->assertOk()->assertSee('Zakázka: Terasa Horáková')->assertDontSee('Koupelna');
});

it('odpověď portálu nejde do cache, nepředává adresu dál, není k indexování a nenastavuje cookie', function (bool $valid) {
    $scene = portalPageScene();

    $response = $this->get('/p/'.($valid ? $scene['token'] : 'neplatny-token'));

    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->getCookies())->toBe([])
        ->and($response->content())->toContain('<meta name="referrer" content="no-referrer">')
        // Nic se nenačítá odjinud: žádný skript, styl ani obrázek.
        ->not->toContain('<script')->not->toContain('<link')->not->toContain(' src=');
})->with(['platný odkaz' => [true], 'neplatný odkaz' => [false]]);

it('odvolaný, neznámý i zkrácený odkaz dají stejnou stránku s výzvou napsat řemeslníkovi', function () {
    $scene = portalPageScene();
    $links = app(PortalLinks::class);
    $unknown = assertInvalidPortalPage($this->get('/p/'.strrev($scene['token'])));
    $truncated = assertInvalidPortalPage($this->get('/p/'.substr($scene['token'], 0, 20)));

    $links->revoke(Rules::tradesman($scene['company']), (string) $links->open($scene['token'])?->id);

    expect(assertInvalidPortalPage($this->get('/p/'.$scene['token'])))->toBe($unknown)->toBe($truncated);
});

it('token se při otevření nezapíše do logu', function (bool $valid) {
    $scene = portalPageScene();
    $token = $valid ? $scene['token'] : strrev($scene['token']);
    $logged = [];
    Log::listen(function ($message) use (&$logged) {
        $logged[] = json_encode([$message->message, $message->context]);
    });

    $this->get('/p/'.$token);

    expect(implode("\n", $logged))->not->toContain($token);
})->with(['platný odkaz' => [true], 'neplatný odkaz' => [false]]);

it('otevírání portálu z jedné adresy má limit', function () {
    $scene = portalPageScene();
    foreach (range(1, 60) as $attempt) {
        $this->get('/p/neplatny-'.$attempt)->assertNotFound();
    }

    $response = $this->get('/p/'.$scene['token'])->assertStatus(429)->assertDontSee(['Karel Hájek', 'Koupelna']);

    // Hlavičky proti úniku URL dává trasa před `throttle`, takže je má i odpověď 429.
    expect($response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and($response->headers->get('Referrer-Policy'))->toBe('no-referrer')
        ->and($response->headers->get('X-Robots-Tag'))->toBe('noindex, nofollow')
        ->and($response->headers->getCookies())->toBe([]);
});
