<?php

use Tests\Support\ApiContract;
use Tests\Support\BusinessRegister\CompanyDetailsApi;
use Tests\Support\Calendar\MemberCalendarRows;
use Tests\Support\Companies;

/*
 * #1607: den rozhovoru nese `absence`, dnes trvající nepřítomnost člena, který čte (pro hlavičku). Čte se přes
 * AbsenceEntries; cizí, ukončená a zítřejší je `null`.
 */

beforeEach(function () {
    ['token' => $this->token, 'company' => $this->company, 'user' => $this->user] = CompanyDetailsApi::owner($this);
    $this->travelTo('2026-11-16 09:00:00');
    $this->absenceFor = fn (object $user, string $during, string $state = 'active') => MemberCalendarRows::insert(
        Companies::find($this->company), Companies::membershipId(Companies::find($this->company), $user), 'absences',
        ['state' => $state, 'version' => 1, 'during' => $during],
    );
    $this->absence = fn () => $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day")->assertOk()->json('absence');
});

it('bez nepřítomnosti je null', function () {
    expect(($this->absence)())->toBeNull();
});

it('dnes pryč vrátí první den, den návratu a ID', function () {
    ($this->absenceFor)($this->user, '[2026-11-14,2026-11-18)');

    $response = $this->withToken($this->token)->getJson("/api/companies/{$this->company}/conversation/day")->assertOk();

    expect($response->json('absence'))->toMatchArray(['first_day' => '2026-11-14', 'return_date' => '2026-11-18'])
        ->and($response->json('absence.id'))->toBeString()
        ->and(array_keys($response->json('absence')))->toEqualCanonicalizing(['id', 'first_day', 'return_date']);
    ApiContract::matches($response, 'GET', '/companies/{company}/conversation/day');
});

it('nepřítomnost, která začíná zítra, je null', function () {
    ($this->absenceFor)($this->user, '[2026-11-17,2026-11-19)');

    expect(($this->absence)())->toBeNull();
});

it('ukončená nepřítomnost je null', function () {
    ($this->absenceFor)($this->user, '[2026-11-14,2026-11-18)', 'ended');

    expect(($this->absence)())->toBeNull();
});

it('nepřítomnost, jejíž návrat je dnes, už netrvá', function () {
    ($this->absenceFor)($this->user, '[2026-11-14,2026-11-16)');

    expect(($this->absence)())->toBeNull();
});

it('nepřítomnost jiného člena je null', function () {
    $colleague = Companies::user();
    Companies::addMember(Companies::find($this->company), $colleague, 'member');
    ($this->absenceFor)($colleague, '[2026-11-14,2026-11-18)');

    expect(($this->absence)())->toBeNull();
});
