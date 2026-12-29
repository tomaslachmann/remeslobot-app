<?php

use App\Domain\Drawer\Records\Jobs\JobsRecordKind;
use App\Domain\Drawer\Records\People\PeopleRecordKind;
use App\Domain\Rules\Actions\AgreeRule;
use App\Domain\Rules\ScopeCustomer;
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
        ->and($scope('role', 'shop'))->toBe(['obchody a dodavatelé', null])
        ->and($scope('role', 'colleague'))->toBe(['kolegové', null])
        ->and($scope('role', 'accountant'))->toBe(['účetní', null])
        ->and($scope('role', 'helper'))->toBe(['pomocníci', null])
        ->and($scope('group', 'regular'))->toBe(['stálí zákazníci', null])
        ->and($scope('group', 'new'))->toBe(['noví zákazníci', null])
        // Jméno s identifikátorem: dva stejní jmenovci se na kartě rozeznají (review #1265 L1).
        ->and($scope('person', $novak))->toBe(['Jan Novák, +420 777 123 456', $novak])
        ->and($scope('job', $job))->toBe(['zakázka „Koupelna Novák“ (Jan Novák)', $novak]);
});

it('člověk bez jména má na kartě identifikátor', function () {
    $a = Companies::create('Hájek podlahy');
    $unnamed = People::create($a, null, '777123456');

    expect(CompanyContext::run($a->id, fn () => app(ScopeTypes::class)->get('person')->label($unnamed)))->toBe('+420 777 123 456');
});

// Zákazník dohody je z databáze, nikdy ze vstupu (review #1265 L5): cizí člověk ani zakázka zákazníkem nejsou, vlastní ano.
it('zákazník rozsahu je z databáze firmy, ne ID ze vstupu', function (string $type) {
    $a = Companies::create('Hájek podlahy');
    $other = Companies::create('Svoboda stavby');
    $svoboda = People::create($other, 'Petr Svoboda', '602111222');
    $id = $type === 'person' ? $svoboda : Jobs::create($other, $svoboda);

    expect(CompanyContext::run($a->id, fn () => app(ScopeCustomer::class)->of($type, $id)))->toBeNull()
        ->and(CompanyContext::run($other->id, fn () => app(ScopeCustomer::class)->of($type, $id)))->toBe($svoboda);
})->with(['person', 'job']);

it('členy počítá každý rozsah, skupinu od #260 b2; adresu záznamu má jen člověk a zakázka', function () {
    $scopes = app(ScopeTypes::class);

    expect(array_map(fn (string $name) => [$scopes->get($name)->countsMembers(), $scopes->get($name)->recordKind()], $scopes->names()))->toBe([
        // Literál v modulu rozsahu musí sedět na jméno druhu záznamu v Šuplíku.
        [true, null], [true, null], [true, null], [true, PeopleRecordKind::NAME], [true, JobsRecordKind::NAME],
    ]);
});

it('neznámý rozsah žádného zákazníka nemá; odmítne ho až zápis', function () {
    expect((new AgreeRule('free', 'everyone', null, 'Věta.', 'sentence'))->customerId())->toBeNull();
});
