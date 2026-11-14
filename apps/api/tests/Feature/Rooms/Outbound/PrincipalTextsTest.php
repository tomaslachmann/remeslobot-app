<?php

use App\Domain\Assistant\Replies\HandoffTemplate;
use App\Domain\Company\Company;
use App\Domain\Company\Persona\AssistantGender;
use App\Domain\Company\Persona\AssistantPersona;
use App\Domain\Company\Persona\TradesmanAddress;
use App\Domain\Rooms\InitiatedBy;
use App\Domain\Rooms\Outbound\CustomerOutbox;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\Outbound;
use Tests\Support\Persona\FixedPersonas;
use Tests\Support\Users\NamedMembers;

/*
 * Bára mluví za zastupovaného člena (#1061, zakladatel 14. 11. 2026: „dobrý den, tady asistentka pana
 * hájka“): oznámení AI a šablona předání přes skutečnou hranici a dispečera. Jméno s oslovením je
 * z rodu a tvarů účtu (#1060), kód nic neskloňuje. Bez rodu nebo tvarů zůstává dosavadní text.
 */

beforeEach(fn () => Outbound::registerTestModules());
afterEach(fn () => Outbound::resetClock());

/** Předání zákazníkovi a jeho text po převzetí dispečerem (první zpráva kanálu nese oznámení AI). */
function dispatchedHandoff(Company $company): string
{
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, 'sms');
    $message = Outbound::queued($company, Outbound::send($company, $customer['room'], new HandoffTemplate, InitiatedBy::Reply, $customer['input']));
    Outbound::dispatch('2026-11-03 10:02');

    return Outbound::message($company, $message->id)->body;
}

it('vlastník muž: představení i předání mluví za pana Hájka', function () {
    $company = Companies::create('Hájek podlahy');
    NamedMembers::add($company, 'Petr Hájek', 'male', NamedMembers::HAJEK);

    expect(dispatchedHandoff($company))->toBe('Dobrý den, jsem Bára, AI asistentka pana Hájka. Tohle vám řekne pan Hájek sám, napíšu mu to.');
});

it('vlastnice žena: představení i předání mluví za paní Hájkovou', function () {
    $company = Companies::create('Hájková malby');
    NamedMembers::add($company, 'Jana Hájková', 'female', NamedMembers::HAJKOVA);

    expect(dispatchedHandoff($company))->toBe('Dobrý den, jsem Bára, AI asistentka paní Hájkové. Tohle vám řekne paní Hájková sama, napíšu jí to.');
});

it('parťák muž: „AI asistent“ v rodě persony, zastupovaný v rodě účtu', function () {
    FixedPersonas::use(new AssistantPersona('Karel', AssistantGender::Male, TradesmanAddress::Informal));
    $company = Companies::create('Hájková malby');
    NamedMembers::add($company, 'Jana Hájková', 'female', NamedMembers::HAJKOVA);

    expect(dispatchedHandoff($company))->toBe('Dobrý den, jsem Karel, AI asistent paní Hájkové. Tohle vám řekne paní Hájková sama, napíšu jí to.');
});

it('firma s kolegou: Bára mluví za vlastníka, ne za člena, i když kolega vstoupil dřív (přiřazení zatím není, #596)', function () {
    $company = Companies::create('Hájek podlahy');
    NamedMembers::add($company, 'Jana Nováková', 'female', ['short_name' => 'Nováková', 'initial' => 'N', 'genitive' => 'Novákové', 'dative' => 'Novákové', 'accusative' => 'Novákovou', 'instrumental' => 'Novákovou'], 'member');
    NamedMembers::add($company, 'Petr Hájek', 'male', NamedMembers::HAJEK);

    expect(dispatchedHandoff($company))->toBe('Dobrý den, jsem Bára, AI asistentka pana Hájka. Tohle vám řekne pan Hájek sám, napíšu mu to.');
});

it('bez tvarů jména, bez rodu nebo bez vlastníka: jméno se nevymýšlí, text zůstává dosavadní', function (Closure $owner) {
    $company = Companies::create('Hájek podlahy');
    $owner($company);

    expect(dispatchedHandoff($company))->toBe('Dobrý den, jsem Bára, AI asistentka řemeslníka. Tohle vám řekne řemeslník sám, napíšu mu to.');
})->with([
    'tvary ještě nejsou (job nedoběhl, model selhal, stávající člen)' => fn () => fn (Company $company) => NamedMembers::add($company, 'Petr Hájek', 'male', null),
    'rod chybí (#1062)' => fn () => fn (Company $company) => NamedMembers::add($company, 'Petr Hájek', null, NamedMembers::HAJEK),
    'firma bez vlastníka' => fn () => fn (Company $company) => null,
]);

it('připomínka termínu začne představením za pana Hájka', function () {
    $company = Companies::create('Hájek podlahy');
    NamedMembers::add($company, 'Petr Hájek', 'male', NamedMembers::HAJEK);
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, 'sms');

    $reminder = Outbound::queued($company, Outbound::send($company, $customer['room'], Outbound::appointmentReminder('2026-11-05 12:00'), InitiatedBy::Assistant));
    Outbound::dispatch('2026-11-03 10:02');

    expect(Outbound::message($company, $reminder->id)->body)->toStartWith('Dobrý den, jsem Bára, AI asistentka pana Hájka. Připomínám nabídnutý termín ');
});

it('věta o představení, kterou Bára dostane před odpovědí, je táž jako při převzetí', function () {
    $company = Companies::create('Hájek podlahy');
    NamedMembers::add($company, 'Petr Hájek', 'male', NamedMembers::HAJEK);
    Outbound::at('2026-11-03 10:00');
    $customer = Outbound::customer($company, 'sms');

    $sentence = CompanyContext::run($company->id, fn () => app(CustomerOutbox::class)->openingDisclosure($customer['room'], $customer['input']));

    expect($sentence)->toBe('Dobrý den, jsem Bára, AI asistentka pana Hájka.');
});

it('oprava tvarů v Nastavení se projeví v další zprávě', function () {
    $company = Companies::create('Hájek podlahy');
    $owner = NamedMembers::add($company, 'Petr Hájek', 'male', ['short_name' => 'Hajek', 'initial' => 'H', 'genitive' => 'Hajeka', 'dative' => 'Hajekovi', 'accusative' => 'Hajeka', 'instrumental' => 'Hajekem']);
    NamedMembers::correct($owner, NamedMembers::HAJEK);

    expect(dispatchedHandoff($company))->toBe('Dobrý den, jsem Bára, AI asistentka pana Hájka. Tohle vám řekne pan Hájek sám, napíšu mu to.');
});
