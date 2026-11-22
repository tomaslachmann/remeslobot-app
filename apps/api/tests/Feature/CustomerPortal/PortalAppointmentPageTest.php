<?php

use App\Domain\CustomerPortal\PortalLinks;
use Illuminate\Testing\TestResponse;
use Tests\Support\Appointments;
use Tests\Support\Jobs;

/*
 * Stránka termínu v portálu (#35), šev 1: zákazník vidí termíny své zakázky ve stavu, ve kterém jsou,
 * s kroky, které mu automat dovolí, pod jménem řemeslníka a s podpisem parťáka jako AI.
 * „Teď“ je pondělí 9. 11. 2026 10:00, lhůta nového podržení je úterý 10. 11. 12:00.
 */

beforeEach(fn () => $this->travelTo(Appointments::at('2026-11-09 10:00')));

function portalAppointmentToken(Appointments $scene, ?string $jobId = null): string
{
    return app(PortalLinks::class)->issue($scene->tradesman(), $jobId ?? $scene->jobId, $scene->customerId);
}

/** Kolik formulářů kroku `$step` stránka nabízí. */
function portalSteps(TestResponse $response, string $step): int
{
    return substr_count((string) $response->content(), 'name="step" value="'.$step.'"');
}

it('čekající termín říká, dokdy zákazník dostane odpověď, a nabídne stažení žádosti i přesun', function () {
    $scene = Appointments::scene();
    $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));

    $response = $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee(['Čeká na potvrzení', 've středu 11. listopadu od 9:00 do 10:00', 'nejpozději v úterý 10. listopadu ve 12:00', 'Stáhnout žádost'])
        ->assertDontSee('Zrušit termín')
        ->assertSee('AI asistent')
        ->assertDontSee('Potvrdit termín');

    expect(portalSteps($response, 'move'))->toBe(2)->and(portalSteps($response, 'pick'))->toBe(0);
});

it('termín navržený řemeslníkem jde potvrdit nebo přesunout, odmítnutí se nenabízí', function () {
    $scene = Appointments::scene();
    $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));

    $response = $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee(['Navržený termín', 'Potvrdit termín'])
        ->assertDontSee(['Zrušit termín', 'Stáhnout žádost', 'decline']);

    expect(portalSteps($response, 'confirm'))->toBe(1)->and(portalSteps($response, 'move'))->toBe(2);
});

it('domluvený termín ukáže potvrzení a nabídne přesun na jeden ze dvou volných časů a zrušení', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    $response = $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee(['Potvrzeno', 'Zrušit termín'])->assertDontSee('Potvrdit termín');

    expect(portalSteps($response, 'move'))->toBe(2)->and(portalSteps($response, 'cancel'))->toBe(1);
});

it('uvolněný termín nabídne dva volné časy k nové žádosti', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->release($scene->tradesman(), $id));

    $response = $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee(['Termín se uvolnil', 'Omlouváme se', 'Volné časy'])->assertDontSee(['Zrušit termín', 'Potvrdit termín']);

    expect(portalSteps($response, 'pick'))->toBe(2)->and(portalSteps($response, 'move'))->toBe(0);
});

it('žádost, kterou zákazník sám stáhl, stránka neomlouvá a nabídne jiný čas', function () {
    $scene = Appointments::scene();
    $id = $scene->held($scene->assistant(), Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->cancel($scene->customer(), $id));

    $response = $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee(['Žádost stažena', 'jste stáhli'])->assertDontSee(['Termín se uvolnil', 'Omlouváme se', 'nevyšel']);

    expect(portalSteps($response, 'pick'))->toBe(2);
});

it('každý formulář karty nese vlastní klíč idempotence', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-11 09:00'));

    preg_match_all('/name="key" value="([^"]+)"/', (string) $this->get('/p/'.portalAppointmentToken($scene))->content(), $keys);

    expect($keys[1])->toHaveCount(3)->and(array_unique($keys[1]))->toHaveCount(3);
});

it('formuláře kroků jsou bez action a token v HTML stránky není', function (Closure $arrange) {
    $scene = Appointments::scene();
    $arrange($scene);
    $token = portalAppointmentToken($scene);

    $response = $this->get('/p/'.$token)->assertOk()->assertDontSee([$token, 'action='], false);

    expect(substr_count((string) $response->content(), '<form '))->toBe(substr_count((string) $response->content(), '<form method="post">'))
        ->and(substr_count((string) $response->content(), '<form '))->toBeGreaterThan(0);
})->with([
    // Potvrzení a přesun, přesun a zrušení, výběr po uvolnění: každý druh formuláře aspoň jednou.
    'navržený řemeslníkem' => [fn (Appointments $scene) => $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'))],
    'domluvený' => [fn (Appointments $scene) => $scene->agreed(Appointments::slot('2026-11-11 09:00'))],
    'uvolněný' => [fn (Appointments $scene) => Appointments::ok($scene->release($scene->tradesman(), $scene->held($scene->tradesman(), Appointments::slot('2026-11-11 09:00'))))],
]);

it('zrušený termín jen oznámí, že je zrušený', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->cancel($scene->tradesman(), $id));

    $response = $this->get('/p/'.portalAppointmentToken($scene))->assertOk()->assertSee('Zrušeno');

    expect(substr_count($response->content(), '<form'))->toBe(0);
});

it('čekající přesun je vedle domluveného původního, který už přesunout nejde', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 09:00')));

    $response = $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee(['Potvrzeno', 've středu 11. listopadu od 9:00 do 10:00', 'Čeká na potvrzení', 've čtvrtek 12. listopadu od 9:00 do 10:00']);

    // Přesouvat jde jen čekající přesun, ne původní termín (ten má čekající přesun).
    expect(portalSteps($response, 'move'))->toBe(2)->and(portalSteps($response, 'cancel'))->toBe(2);
});

it('potvrzený přesun nahradí původní termín: stránka ukáže jen nový čas', function () {
    $scene = Appointments::scene();
    $id = $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $moved = Appointments::id(Appointments::ok($scene->propose($scene->customer(), $id, Appointments::slot('2026-11-12 09:00'))));
    Appointments::ok($scene->confirm($scene->tradesman(), $moved));

    $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee(['Potvrzeno', 've čtvrtek 12. listopadu od 9:00 do 10:00'])
        ->assertDontSee(['ve středu 11. listopadu', 'Zrušeno']);
});

it('stránka ukáže jen termíny zakázky odkazu', function () {
    $scene = Appointments::scene();
    $scene->agreed(Appointments::slot('2026-11-11 09:00'));
    $other = new Appointments($scene->company, $scene->workerId, $scene->customerId, Jobs::create($scene->company, $scene->customerId, 'Kuchyň Nováková'));
    $other->agreed(Appointments::slot('2026-11-12 09:00'));

    $this->get('/p/'.portalAppointmentToken($scene))->assertOk()
        ->assertSee('ve středu 11. listopadu od 9:00 do 10:00')->assertDontSee('ve čtvrtek 12. listopadu');
});
