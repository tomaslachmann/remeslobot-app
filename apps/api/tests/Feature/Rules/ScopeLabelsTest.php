<?php

use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\Scopes\ScopeTypes;
use App\Support\Tenancy\CompanyContext;
use Tests\Support\Companies;
use Tests\Support\Jobs;
use Tests\Support\People;

/*
 * Pro koho dohoda platí (#261): popisek rozsahu na kartě je z databáze a dohoda pro člověka nebo
 * zakázku se týká jejího zákazníka (`ConcernsCustomer`); firma, role a skupina žádného jednoho.
 */

it('každý rozsah má popisek pro řemeslníka a zákazníka, kterého se týká', function () {
    $a = Companies::create('Hájek podlahy');
    $novak = People::create($a, 'Jan Novák', '777123456');
    $job = Jobs::create($a, $novak, 'Koupelna Novák');
    $scope = fn (string $type, ?string $id) => CompanyContext::run($a->id, fn () => [
        app(ScopeTypes::class)->get($type)->label((string) app(ScopeTypes::class)->get($type)->scopeId($id, $a->id)),
        (new AgreeRule('free', $type, $id, 'Věta.', 'sentence'))->customerId(),
    ]);

    expect($scope('company', null))->toBe(['celá firma', null])
        ->and($scope('role', 'customer'))->toBe(['všichni zákazníci', null])
        ->and($scope('group', 'regular'))->toBe(['stálí zákazníci', null])
        ->and($scope('person', $novak))->toBe(['Jan Novák', $novak])
        ->and($scope('job', $job))->toBe(['zakázka „Koupelna Novák“ (Jan Novák)', $novak]);
});

it('neznámý rozsah žádného zákazníka nemá; odmítne ho až zápis', function () {
    expect((new AgreeRule('free', 'everyone', null, 'Věta.', 'sentence'))->customerId())->toBeNull();
});
