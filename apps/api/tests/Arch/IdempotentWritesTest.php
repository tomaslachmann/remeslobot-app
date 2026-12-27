<?php

use App\Http\Middleware\RequireIdempotencyKey;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

uses(TestCase::class);

/*
 * Každý zápisový endpoint API, který volá mobil, nese middleware `idempotent` (#170, #414): bez
 * klíče z telefonu je 422 a opakování se stejným klíčem akci neprovede znovu. Nový zápisový
 * endpoint bez middleware neprojde, dokud ho někdo vědomě nezapíše do výjimek se zdůvodněním.
 * Middleware se pozná, ať je zapsané jakkoli (alias, třída, skupina), stejně jako ho pozná kontrakt.
 */

/** Zápisové routy bez klíče z telefonu a proč (vyjmenované i v PR k #414). */
const KEYLESS_WRITES = [
    'POST api/auth/phone/code' => 'Přihlášení kódem: uživatel ještě není, klíč by v Actions::run neměl vlastníka; další SMS brzdí resend_after a limit sign_in_code.',
    'POST api/auth/email/code' => 'Kód k ověření e-mailu při registraci (#210): uživatel ještě není, stejně jako u kódu z SMS; další e-mail brzdí resend_after a limit email-code.',
    'POST api/auth/email/confirm' => 'Ověření e-mailu před registrací (#210): kód platí jednou a nic za uživatele nezapisuje. Důsledek: opakování po ztracené odpovědi skončí invalid_code a aplikace si vyžádá nový kód.',
    'POST api/auth/nonce' => 'Jednorázový nonce před přihlášením: nic za uživatele nezapisuje, opakování dá jen nový nonce a nepoužitý vyprší.',
    'POST api/auth/{method}' => 'Přihlášení: uživatel ještě není a kód či ID token platí jednou, druhé použití je odmítnutí, takže dvakrát nic nevznikne. Důsledek: opakování po ztracené odpovědi skončí invalid_code a první vydaný token zůstane osiřelý, dokud ho nesmaže retence nečinnosti; klíč by to nespravil, kód se ověřuje před Actions::run.',
    'POST api/me/identities/{method}' => 'Doplnění identity: jednorázový kód či ID token se ověří před zápisem a identitu, která už uživateli patří, nezapíše znovu. Důsledek: opakování po ztracené odpovědi skončí invalid_code, ač je identita doplněná (aplikace ji uvidí v /me).',
    'DELETE api/auth/token' => 'Odhlášení: po prvním úspěchu token neplatí, opakování skončí 401 v middleware user dřív, než by klíč došel na řadu.',
    'POST api/companies/{company}/business-register/search' => 'Hledání v registru nic nezapisuje; POST jen proto, aby IČO a jméno nebyly v adrese a access logu.',
    'POST api/companies/{company}/dictations/{dictation}/windows' => 'Okno diktátu posílá gateway (#108): klíčem je `seq` okna, opakované nebo starší okno se zahodí a vrátí platný stav.',
    'POST api/companies/{company}/dictations/{dictation}/finish' => 'Konec diktátu posílá gateway (#108): opakovaný konec už skončený diktát nezmění a vrátí, jak skončil.',
    'PUT api/companies/{company}/conversation/messages/{entry}' => 'Klíčem idempotence je ID záznamu z telefonu (UUID) v adrese, které jde do Actions::run; druhý klíč v hlavičce by byl druhý zdroj pravdy.',
    'PUT api/companies/{company}/conversation/files/{entry}' => 'Jako zpráva: klíčem je ID záznamu z telefonu v adrese; týž obsah dá týž soubor, takže opakování vrátí uložený záznam.',
    'PUT api/companies/{company}/papers/{paper}/files/{format}' => 'Vyžádání souboru dokumentu (#2287) nic nezapisuje: jen pošle přípravu na pozadí, a to nejvýš jednu na verzi a formát; hotový soubor nepřipravuje znovu.',
    'POST api/webhooks/vonage/messages/inbound' => 'Webhook poskytovatele, ne mobil: klíč z telefonu nemá. Opakované doručení zastaví unikát (`provider`, `provider_message_id`) v Inbox a evidence doručení ho pošle do téže firmy (#241).',
    'POST api/webhooks/email/inbound' => 'Webhook poskytovatele e-mailu, ne mobil: klíč z telefonu nemá. Opakované doručení zastaví unikát (`provider`, `provider_message_id`) v Inbox a evidence doručení ho pošle do téže firmy (#242).',
    'POST api/webhooks/ses/events' => 'Událost SES přes SNS, ne mobil: klíč z telefonu nemá. Doručenku hlídá klíč DeliveryReceipts ze zprávy, pokusu a stavu, stížnost klíč podle identifikátoru; opakování nic nezmění (#1594).',
    'POST api/webhooks/vonage/messages/status' => 'Doručenka poskytovatele, ne mobil: klíč z telefonu nemá. Idempotenční klíč Actions::run skládá DeliveryReceipts ze zprávy, pokusu a stavu; opakovaná doručenka nic nezmění (#1034).',
    'POST api/webhooks/subscription-payments/{gateway}' => 'Webhook poskytovatele plateb, ne mobil: klíč z telefonu nemá. Idempotenční klíč Actions::run skládá kontroler z poskytovatele a ID platby; opakovaná platba nic nezmění (#319).',
    'POST internal/phone/calls' => 'Začátek hovoru ze služby voice, ne mobil: klíčem je `call_id`, opakování vrátí uloženou odpověď (#255).',
    'POST internal/speech-spend' => 'Výkaz služby voice, ne mobil: klíčem je `call_id` výkazu, opakované doručení útratu nepřičte znovu (#2446).',
];

/**
 * Zápisové routy API a interních služeb (`METODA uri`) a jestli nesou middleware `idempotent`.
 *
 * @return array<string, bool>
 */
function apiWriteRoutes(): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RoutingRoute $route */
        if (! Str::startsWith($route->uri(), ['api/', 'internal/'])) {
            continue;
        }
        $keyed = RequireIdempotencyKey::guards($route);
        foreach (array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) as $method) {
            $routes[$method.' '.$route->uri()] = $keyed;
        }
    }
    ksort($routes);

    return $routes;
}

/**
 * Zápisové routy, které pravidlo porušují: bez `idempotent` a mimo výjimky.
 *
 * @return list<string>
 */
function unkeyedWrites(): array
{
    return array_keys(array_filter(apiWriteRoutes(), fn (bool $keyed, string $route) => ! $keyed && ! array_key_exists($route, KEYLESS_WRITES), ARRAY_FILTER_USE_BOTH));
}

test('každý zápisový endpoint z mobilu nese middleware idempotent, kromě vyjmenovaných výjimek', function () {
    $writes = apiWriteRoutes();

    expect(unkeyedWrites())->toBe([])
        ->and($writes)->toMatchArray([
            'POST api/companies/{company}/proposals/{proposal}/answer' => true,
            'PUT api/companies/{company}/details' => true,
            'PUT api/companies/{company}/details/from-register' => true,
            'PUT api/companies/{company}/conversation/seen' => true,
            'PUT api/devices/{device}' => true,
            'POST api/me/document-views' => true,
        ]);
});

test('výjimka platí jen pro existující zápisovou routu bez middleware', function () {
    $writes = apiWriteRoutes();

    foreach (array_keys(KEYLESS_WRITES) as $route) {
        expect($writes)->toHaveKey($route)
            ->and($writes[$route])->toBeFalse("{$route} má middleware idempotent, výjimka je zbytečná.");
    }
});

test('nová zápisová routa bez middleware neprojde, ať je zapsaná jakkoli', function () {
    $ok = fn () => response()->noContent();
    Route::post('/api/test-unkeyed', $ok);
    Route::patch('/api/test-unkeyed-in-group', $ok)->middleware('user');
    Route::put('/api/test-keyed-alias', $ok)->middleware('idempotent');
    Route::put('/api/test-keyed-class', $ok)->middleware(RequireIdempotencyKey::class);
    Route::middlewareGroup('test-idempotent', ['idempotent']);
    Route::delete('/api/test-keyed-group', $ok)->middleware('test-idempotent');
    Route::get('/api/test-read', $ok);

    expect(unkeyedWrites())->toBe(['PATCH api/test-unkeyed-in-group', 'POST api/test-unkeyed']);
});
