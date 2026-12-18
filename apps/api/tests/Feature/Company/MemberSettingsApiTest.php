<?php

use App\Domain\Actions\Actor;
use App\Domain\Calendar\Actions\SetCalendarSettings;
use App\Domain\Calendar\Actions\SetMemberWorkingHours;
use App\Domain\Company\Actions\SetHomeBase;
use App\Domain\Company\Actions\SetTradeAndRegion;
use App\Domain\Company\Actions\SetTradesmanAddress;
use App\Domain\Company\Actions\SetTradesmanSalutation;
use App\Domain\Company\HomeBase\HomeBase;
use App\Domain\Company\Persona\TradesmanAddress;
use Illuminate\Testing\TestResponse;
use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Companies;
use Tests\Support\CompanyActions;

/*
 * Nastavení firmy a člena pro aplikaci (#1648): jedna čtecí trasa, nic nezapisuje. Vrací obor a region firmy,
 * pracovní dobu firmy i člena a výchozí místo jen přihlášeného člena.
 */

const SETTINGS_PATH = '/companies/{company}/settings';

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->companyId, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->company = Companies::find($this->companyId);
});

function settingsOf(object $test, ?string $token = null, ?string $company = null): TestResponse
{
    return $test->withToken($token ?? $test->token)->getJson('/api/companies/'.($company ?? $test->companyId).'/settings');
}

/** Pracovní doba firmy Po–Pá 8–16 a pátek jen do 12. */
function weekOf(): array
{
    return [1 => [['08:00', '16:00']], 2 => [['08:00', '16:00']], 5 => [['08:00', '12:00']]];
}

it('čerstvá firma bez pracovní doby a místa: prázdný týden a null, ne chyba', function () {
    $response = settingsOf($this)->assertOk();

    expect($response->json())->toBe([
        'trade' => null,
        'region' => null,
        'timezone' => 'Europe/Prague',
        'working_hours' => ['company' => [], 'member' => null, 'effective' => []],
        'home_base' => null,
        'address' => 'informal',
        'salutation' => null,
    ]);
    ApiContract::matches($response, 'GET', SETTINGS_PATH);
});

it('obor a region firmy, její pracovní doba a výchozí místo člena', function () {
    CompanyActions::run($this->company, new SetTradeAndRegion('podlahář', 'Olomoucký kraj', $this->company->version), null, Actor::tradesman($this->companyId, $this->user->id));
    CompanyActions::run($this->company, new SetCalendarSettings(weekOf(), 60, null));
    CompanyActions::run($this->company, new SetHomeBase(new HomeBase('Dílna, Polní 3, Olomouc'), 1), null, Actor::tradesman($this->companyId, $this->user->id));
    CompanyActions::run($this->company, new SetTradesmanAddress(TradesmanAddress::Formal), null, Actor::tradesman($this->companyId, $this->user->id));
    CompanyActions::run($this->company, new SetTradesmanSalutation('Pepa'), null, Actor::tradesman($this->companyId, $this->user->id));

    $response = settingsOf($this)->assertOk();

    $company = [
        ['day' => 1, 'ranges' => [['from' => '08:00', 'to' => '16:00']]],
        ['day' => 2, 'ranges' => [['from' => '08:00', 'to' => '16:00']]],
        ['day' => 5, 'ranges' => [['from' => '08:00', 'to' => '12:00']]],
    ];
    expect($response->json())->toBe([
        'trade' => 'podlahář',
        'region' => 'Olomoucký kraj',
        'timezone' => 'Europe/Prague',
        'working_hours' => ['company' => $company, 'member' => null, 'effective' => $company],
        'home_base' => ['address' => 'Dílna, Polní 3, Olomouc'],
        'address' => 'formal',
        'salutation' => 'Pepa',
    ]);
    ApiContract::matches($response, 'GET', SETTINGS_PATH);
});

it('vlastní pracovní doba člena nahrazuje firemní v `effective`, firemní zůstává vidět', function () {
    CompanyActions::run($this->company, new SetCalendarSettings(weekOf(), 60, null));
    CompanyActions::run($this->company, new SetMemberWorkingHours($this->user->id, [3 => [['09:00', '11:00'], ['13:00', '15:00']]], null), null, Actor::tradesman($this->companyId, $this->user->id));

    $response = settingsOf($this)->assertOk();

    $own = [['day' => 3, 'ranges' => [['from' => '09:00', 'to' => '11:00'], ['from' => '13:00', 'to' => '15:00']]]];
    expect($response->json('working_hours.member'))->toBe($own)
        ->and($response->json('working_hours.effective'))->toBe($own)
        ->and($response->json('working_hours.company'))->toHaveCount(3);
    ApiContract::matches($response, 'GET', SETTINGS_PATH);
});

it('člen s vlastní dobou bez firemní: `company` prázdné, `member` a `effective` vyplněné', function () {
    CompanyActions::run($this->company, new SetCalendarSettings([], 60, null));
    CompanyActions::run($this->company, new SetMemberWorkingHours($this->user->id, [3 => [['09:00', '11:00']]], null), null, Actor::tradesman($this->companyId, $this->user->id));

    $json = settingsOf($this)->assertOk()->json('working_hours');

    $own = [['day' => 3, 'ranges' => [['from' => '09:00', 'to' => '11:00']]]];
    expect($json)->toBe(['company' => [], 'member' => $own, 'effective' => $own]);
});

it('vlastní týden člena bez dnů je `[]`, ne `null`: člen nepracuje', function () {
    CompanyActions::run($this->company, new SetCalendarSettings(weekOf(), 60, null));
    CompanyActions::run($this->company, new SetMemberWorkingHours($this->user->id, [], null), null, Actor::tradesman($this->companyId, $this->user->id));

    $json = settingsOf($this)->assertOk()->json('working_hours');

    expect($json['member'])->toBe([])->and($json['effective'])->toBe([])->and($json['company'])->toHaveCount(3);
});

it('cizí výchozí místo ani pracovní doba jiného člena se nevrátí', function () {
    $colleague = Companies::user(['name' => 'Karel Kolega']);
    Companies::addMember($this->company, $colleague);
    CompanyActions::run($this->company, new SetCalendarSettings(weekOf(), 60, null));
    CompanyActions::run($this->company, new SetHomeBase(new HomeBase('Soukromá 9, Prostějov'), 1), null, Actor::tradesman($this->companyId, $colleague->id));
    CompanyActions::run($this->company, new SetMemberWorkingHours($colleague->id, [4 => [['10:00', '12:00']]], null), null, Actor::tradesman($this->companyId, $colleague->id));

    $response = settingsOf($this)->assertOk();

    expect($response->json('home_base'))->toBeNull()
        ->and($response->json('working_hours.member'))->toBeNull()
        ->and($response->getContent())->not->toContain('Soukromá');
});

it('cizí firma je 404 a bez přihlášení 401', function () {
    ['token' => $foreignToken] = CompanyDetailsApi::owner($this);

    settingsOf($this, $foreignToken)->assertNotFound();
    $this->flushHeaders()->getJson("/api/companies/{$this->companyId}/settings")->assertUnauthorized();
});

it('trasa nezapisuje: ostatní metody neexistují', function () {
    $this->withToken($this->token)->putJson("/api/companies/{$this->companyId}/settings", [])->assertStatus(405);
});
