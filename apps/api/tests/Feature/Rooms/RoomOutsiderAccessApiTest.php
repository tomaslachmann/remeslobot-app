<?php

use App\Domain\Actions\Actions;
use App\Domain\Actions\Actor;
use App\Domain\Company\Actions\AddMember;
use App\Domain\Company\Company;
use App\Domain\Rooms\Outbound\OutboundStatus;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\Http\IdempotencyKey;
use Tests\Support\Outbound;
use Tests\Support\Risk\RemoveMembership;
use Tests\TestCase;

/*
 * Místnost přes API (#456) je jen pro aktivní členy firmy: pozvaný, odebraný i člen jiné firmy
 * s platným ID místnosti a zprávy dostanou na čtení, psaní i vrácení 404 a nic se nestane.
 */

afterEach(fn () => Outbound::resetClock());

it('kdo není aktivní člen firmy, dostane 404 a čekající zpráva zůstane jediná a čeká', function (Closure $outsider, Closure $call) {
    Outbound::at('2026-11-03 10:00');
    ['token' => $ownerToken, 'company' => $companyId] = CompanyDetailsApi::owner($this);
    $company = Companies::find($companyId);
    $room = Outbound::customer($company, 'sms')['room'];
    $url = "/api/companies/{$companyId}/rooms/{$room}";
    $queued = $this->withToken($ownerToken)->postJson($url.'/messages', ['text' => 'Od vlastníka.'], IdempotencyKey::header())->assertCreated()->json('id');
    ['token' => $token, 'user' => $user] = CompanyDetailsApi::owner($this);
    $outsider($company, $user);

    $call($this, $token, $url, $queued)->assertNotFound();

    expect(Outbound::message($company, $queued)->status)->toBe(OutboundStatus::Queued)
        ->and(array_column(Outbound::outgoing($company, $room), 'id'))->toBe([$queued]);
})->with([
    'pozvaný, ještě nepřijal' => [function (Company $company, User $user) {
        app(Actions::class)->run(Actor::system($company->id), new AddMember($user->id, 'member'));
    }],
    'odebraný člen' => [function (Company $company, User $user) {
        Companies::addMember($company, $user, 'member');
        app(Actions::class)->run(Actor::system($company->id), new RemoveMembership($user->id));
    }],
    'člen jiné firmy' => [function (Company $company, User $user) {
        Companies::addMember(Companies::create('Novák instalace'), $user, 'member');
    }],
])->with([
    'místnost' => [fn (TestCase $test, string $token, string $url): TestResponse => $test->withToken($token)->getJson($url)],
    'historie' => [fn (TestCase $test, string $token, string $url): TestResponse => $test->withToken($token)->getJson($url.'/messages')],
    'Píšu sám' => [fn (TestCase $test, string $token, string $url): TestResponse => $test->withToken($token)->postJson($url.'/messages', ['text' => 'Cizí.'], IdempotencyKey::header())],
    'Vrátit' => [fn (TestCase $test, string $token, string $url, string $message): TestResponse => $test->withToken($token)->postJson("{$url}/messages/{$message}/undo", [], IdempotencyKey::header())],
]);
