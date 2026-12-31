<?php

use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Authorization\Crossings;
use App\Domain\Rules\Preview\AgreementPreview;
use App\Domain\Rules\RulesInEffect;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\CleanDatabase;
use Tests\Support\Companies;
use Tests\Support\People;
use Tests\Support\Rules;

uses(CleanDatabase::class);

// Zbytečný návrh pozná výsledné rozhodnutí, ne druh dohody (`Crossings::changesNothing()`): mění něco až dohoda, která
// platí na stejném nebo širším rozsahu a o téže věci. Že se mlčky nezmění nic, hlídá obecně `AgreementPreviewTest`.
it('dohoda, která sama říká jen výchozí chování, něco mění, jen když jinou opravdu přebije', function (string $kind, array $params, array $inEffect, bool $changes, string $scope = 'person') {
    $company = Companies::create('Hájek podlahy');
    $novak = People::create($company, 'Jan Novák', '+420777123456');
    $dvorak = People::create($company, 'Petr Dvořák', '+420777123457');
    $on = fn (string $type): ?string => ['person' => $novak, 'jiný člověk' => $dvorak, 'role' => 'customer', 'group' => 'new'][$type] ?? null;
    foreach ($inEffect as [$other, $otherScope, $otherParams]) {
        Rules::id(Rules::agree($company, $other, $otherScope === 'jiný člověk' ? 'person' : $otherScope, $on($otherScope), Rules::COMPOSED, $otherParams));
        $this->travel(1)->minutes();
    }

    $nothing = CompanyContext::run($company->id, fn (): bool => app(Crossings::class)->changesNothing(new AgreeRule($kind, $scope, $on($scope), Rules::COMPOSED, 'sentence', $params), app(RulesInEffect::class), null));

    expect($nothing)->toBe(! $changes);
})->with([
    'peníze zeptej se, nabídky sama' => ['autonomy', ['level' => 'ask', 'area' => 'money'], [['autonomy', 'company', ['level' => 'act', 'area' => 'quote_follow_ups']]], true],
    'nabídky zeptej se, peníze sama' => ['autonomy', ['level' => 'ask', 'area' => 'quote_follow_ups'], [['autonomy', 'company', ['level' => 'act', 'area' => 'money']]], true],
    'termíny zeptej se, nabídky sama' => ['autonomy', ['level' => 'ask', 'area' => 'appointments'], [['autonomy', 'company', ['level' => 'act', 'area' => 'quote_follow_ups']]], false],
    'zeptej se, platí jen „nepiš“' => ['autonomy', ['level' => 'ask'], [['never_initiate', 'company', ['forbids' => true]]], true, 'company'],
    'sama, i když zatím nic neplatí' => ['autonomy', ['level' => 'act', 'area' => 'appointments'], [], true],
    'odpovídej rovnou, nic neplatí' => ['customer_replies', ['show_first' => false], [], false],
    'odpovídej rovnou, firma napřed ukázat' => ['customer_replies', ['show_first' => false], [['customer_replies', 'company', ['show_first' => true]]], true],
    'odpovídej rovnou, firma taky' => ['customer_replies', ['show_first' => false], [['customer_replies', 'company', ['show_first' => false]]], false],
    'odpovídej rovnou, napřed ukázat jen u člověka' => ['customer_replies', ['show_first' => false], [['customer_replies', 'person', ['show_first' => true]]], false, 'company'],
    'dávej vědět, nic neztišuje' => ['notify', ['mode' => 'alert', 'about' => 'appointments'], [], false, 'company'],
    'dávej vědět o termínech, ticho o penězích' => ['notify', ['mode' => 'alert', 'about' => 'appointments'], [['notify', 'company', ['mode' => 'log', 'about' => 'money']]], false, 'company'],
    'dávej vědět o nabídkách, ticho o penězích' => ['notify', ['mode' => 'alert', 'about' => 'quote_follow_ups'], [['notify', 'company', ['mode' => 'log', 'about' => 'money']]], true, 'company'],
    'dávej vědět o všem, ticho o penězích' => ['notify', ['mode' => 'alert'], [['notify', 'company', ['mode' => 'log', 'about' => 'money']]], true, 'company'],
    'dávej vědět o penězích, „neruš“ o penězích' => ['notify', ['mode' => 'alert', 'about' => 'money'], [['notify', 'company', ['mode' => 'quiet', 'about' => 'money']]], true, 'company'],
    'nedávej vědět, nic neplatí' => ['notify', ['mode' => 'log', 'about' => 'appointments'], [], true, 'company'],
    'nabídky piš, zákaz peněz' => ['never_initiate', ['forbids' => false, 'topic' => 'quote_follow_ups'], [['autonomy', 'company', ['level' => 'act']], ['never_initiate', 'company', ['forbids' => true, 'topic' => 'money']]], true],
    'nabídky piš, zákaz nabídek' => ['never_initiate', ['forbids' => false, 'topic' => 'quote_follow_ups'], [['never_initiate', 'company', ['forbids' => true, 'topic' => 'quote_follow_ups']]], true],
    'nabídky piš, zákaz termínů' => ['never_initiate', ['forbids' => false, 'topic' => 'quote_follow_ups'], [['never_initiate', 'company', ['forbids' => true, 'topic' => 'appointments']]], false],
    'peníze piš, zákaz nabídek' => ['never_initiate', ['forbids' => false, 'topic' => 'money'], [['never_initiate', 'company', ['forbids' => true, 'topic' => 'quote_follow_ups']]], true],
    'novým zákazníkům piš, zákaz pro roli zákazník' => ['never_initiate', ['forbids' => false], [['never_initiate', 'role', ['forbids' => true]]], true, 'group'],
    'zákaz jen pro člověka, firma ho už má' => ['never_initiate', ['forbids' => true], [['never_initiate', 'company', ['forbids' => true]]], true],
    // Upomínka faktury jde z oblasti zpráv a je o penězích (druhé review #2594 S1).
    'zprávy zeptej se u člověka, firma zákaz peněz' => ['autonomy', ['level' => 'ask', 'area' => 'messages'], [['never_initiate', 'company', ['forbids' => true, 'topic' => 'money']]], true],
    'dávej vědět o zprávách, u jiného člověka sama a ticho o penězích' => ['notify', ['mode' => 'alert', 'about' => 'messages'], [['autonomy', 'jiný člověk', ['level' => 'act']], ['notify', 'jiný člověk', ['mode' => 'log', 'about' => 'money']]], true, 'company'],
    'volná věta' => ['free', [], [], true],
]);

// Druhé review #2594 L1: zopakovaná dohoda, která se s jinou kříží, má dát kartu, na které řemeslník střet rozhodne.
it('stejná dohoda „už platí“, jen když se s žádnou nekříží, nebo řemeslník střet rozhodl', function (bool $crosses, bool $settled, bool $nothing) {
    $company = Companies::create('Hájek podlahy');
    $novak = People::create($company, 'Jan Novák', '+420777123456');
    $params = ['level' => 'act', 'area' => 'money'];
    $first = $crosses ? Rules::id(Rules::agree($company, 'autonomy', 'company', null, Rules::COMPOSED, ['level' => 'ask', 'area' => 'quote_follow_ups'])) : null;
    Rules::id(Rules::agree($company, 'autonomy', 'person', $novak, Rules::COMPOSED, $params, settles: $settled ? [(string) $first] : []));

    $said = CompanyContext::run($company->id, function () use ($novak, $params): bool {
        $agreement = AgreementPreview::of([new AgreeRule('autonomy', 'person', $novak, Rules::COMPOSED, 'sentence', $params)])->agreements[0];

        return $agreement->same !== null && app(Crossings::class)->changesNothing($agreement->rule, app(RulesInEffect::class), $agreement->same);
    });

    expect($said)->toBe($nothing);
})->with([
    'bez střetu' => [false, false, true],
    'nerozhodnutý střet' => [true, false, false],
    'rozhodnutý střet' => [true, true, true],
]);
